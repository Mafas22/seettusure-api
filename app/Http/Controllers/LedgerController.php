<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\Contribution;
use App\Models\LedgerEntry;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LedgerController extends Controller
{
    /**
     * Full server-side verification of the entire append-only hash chain,
     * covering contribution, checkpoint, correction, and attestation entries.
     */
    public function verify(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        $entries = LedgerEntry::where('group_id', $group->id)->orderBy('sequence')->get();

        $signatures = DB::table('ledger_signatures')
            ->join('member_keys', 'member_keys.id', '=', 'ledger_signatures.member_key_id')
            ->join('users', 'users.id', '=', 'member_keys.user_id')
            ->whereIn('ledger_signatures.ledger_entry_id', $entries->pluck('id'))
            ->select(
                'ledger_signatures.ledger_entry_id',
                'ledger_signatures.role as sig_role',
                'ledger_signatures.signature',
                'member_keys.id as key_id',
                'member_keys.public_key',
                'member_keys.status as key_status',
                'member_keys.user_id as key_user_id',
                'users.name as signer_name'
            )
            ->get()
            ->groupBy('ledger_entry_id');

        $contributions = Contribution::whereIn('id', $entries->pluck('contribution_id')->filter())
            ->get()
            ->keyBy('id');

        $results = [];
        $allValid = true;
        $failedCount = 0;
        $expectedPrev = str_repeat('0', 64);
        $expectedSeq = 1;

        foreach ($entries as $entry) {
            $reason = null;
            $entrySigs = $signatures->get($entry->id) ?? collect();
            $expectedRole = in_array($entry->entry_type, ['contribution', 'attestation'], true) ? 'member' : 'organiser';
            $sig = $entrySigs->firstWhere('sig_role', $expectedRole) ?? $entrySigs->first();

            if ((int) $entry->sequence !== $expectedSeq) {
                $reason = 'Sequence gap (possible deletion or insertion)';
            } elseif ($entry->prev_hash !== $expectedPrev) {
                $reason = 'Broken chain link (possible reorder or edit)';
            } elseif ($entry->record_hash !== hash('sha256', $entry->prev_hash . "\n" . $entry->canonical_record)) {
                $reason = 'Hash mismatch (record tampered)';
            } elseif (! $sig) {
                $reason = 'Missing signature';
            } else {
                $pk = base64_decode($sig->public_key, true);
                $sigBytes = base64_decode($sig->signature, true);
                $ok = false;
                if ($pk !== false && $sigBytes !== false
                    && strlen($pk) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                    && strlen($sigBytes) === SODIUM_CRYPTO_SIGN_BYTES) {
                    $ok = sodium_crypto_sign_verify_detached($sigBytes, $entry->canonical_record, $pk);
                }

                if (! $ok) {
                    $reason = 'Invalid signature';
                } else {
                    $rec = json_decode($entry->canonical_record, true);
                    if (! is_array($rec) || (int) ($rec['group_id'] ?? 0) !== (int) $group->id) {
                        $reason = 'Malformed canonical record';
                    } elseif ($entry->entry_type === 'contribution') {
                        $c = $contributions->get($entry->contribution_id);
                        if (! $c
                            || (int) ($rec['user_id'] ?? 0) !== (int) $c->user_id
                            || (int) ($rec['user_id'] ?? 0) !== (int) $sig->key_user_id
                            || (int) ($rec['group_id'] ?? 0) !== (int) $c->group_id
                            || (int) ($rec['period'] ?? 0) !== (int) $c->period_number
                            || (int) ($rec['amount_cents'] ?? 0) !== (int) $c->amount_cents) {
                            $reason = 'Record does not match contribution';
                        }
                    } elseif ($entry->entry_type === 'attestation') {
                        if ((int) ($rec['user_id'] ?? 0) !== (int) $sig->key_user_id) {
                            $reason = 'Signer does not match attestation member';
                        }
                    } elseif (in_array($entry->entry_type, ['checkpoint', 'correction'], true)) {
                        if ((int) ($rec['organizer_id'] ?? 0) !== (int) $sig->key_user_id) {
                            $reason = 'Signer does not match organiser record';
                        }
                    }
                }
            }

            $valid = $reason === null;
            if (! $valid) {
                $allValid = false;
                $failedCount++;
            }

            $keyFp = $sig
                ? implode(':', str_split(strtoupper(substr(hash('sha256', $sig->public_key), 0, 16)), 4))
                : null;

            $results[] = [
                'sequence' => (int) $entry->sequence,
                'entry_type' => $entry->entry_type,
                'valid' => $valid,
                'reason' => $reason,
                'key_id' => $sig ? (int) $sig->key_id : null,
                'key_status' => $sig?->key_status,
                'key_fingerprint' => $keyFp,
                'signer_name' => $sig?->signer_name,
            ];

            $expectedPrev = $entry->record_hash;
            $expectedSeq++;
        }

        // Optionally log this server verification run into verification history
        if ($request->boolean('record')) {
            DB::table('ledger_verifications')->insert([
                'group_id' => $group->id,
                'user_id' => $user->id,
                'source' => 'server',
                'valid' => $allValid,
                'entry_count' => count($results),
                'failed_count' => $failedCount,
                'head_hash' => $expectedPrev,
                'summary_note' => $allValid
                    ? 'Online check verified all ' . count($results) . ' payment record(s) — no changes found.'
                    : "Warning: {$failedCount} record(s) failed the safety check.",
                'verified_at' => now(),
            ]);
        }

        return response()->json([
            'valid' => $allValid,
            'entry_count' => count($results),
            'failed_count' => $failedCount,
            'head_hash' => $expectedPrev,
            'entries' => $results,
        ]);
    }

    /**
     * Raw verifiable bundle for independent on-device cryptographic verification,
     * plus signed checkpoints, append-only corrections, and verification history.
     */
    public function export(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->with('members:id,name')->findOrFail($groupId);

        $entries = LedgerEntry::where('group_id', $group->id)->orderBy('sequence')->get();

        $signatures = DB::table('ledger_signatures')
            ->join('member_keys', 'member_keys.id', '=', 'ledger_signatures.member_key_id')
            ->join('users', 'users.id', '=', 'member_keys.user_id')
            ->whereIn('ledger_signatures.ledger_entry_id', $entries->pluck('id'))
            ->select(
                'ledger_signatures.ledger_entry_id',
                'ledger_signatures.role as sig_role',
                'ledger_signatures.signature',
                'member_keys.id as key_id',
                'member_keys.public_key',
                'member_keys.status as key_status',
                'member_keys.user_id as key_user_id',
                'users.name as signer_name'
            )
            ->get()
            ->groupBy('ledger_entry_id');

        $contributions = Contribution::whereIn('id', $entries->pluck('contribution_id')->filter())
            ->get()
            ->keyBy('id');

        $bundle = $entries->map(function (LedgerEntry $entry) use ($signatures, $contributions) {
            $entrySigs = $signatures->get($entry->id) ?? collect();
            $expectedRole = in_array($entry->entry_type, ['contribution', 'attestation'], true) ? 'member' : 'organiser';
            $sig = $entrySigs->firstWhere('sig_role', $expectedRole) ?? $entrySigs->first();
            $c = $entry->contribution_id ? $contributions->get($entry->contribution_id) : null;

            return [
                'id' => (int) $entry->id,
                'sequence' => (int) $entry->sequence,
                'entry_type' => $entry->entry_type,
                'canonical_record' => $entry->canonical_record,
                'record_hash' => $entry->record_hash,
                'prev_hash' => $entry->prev_hash,
                'created_at' => $entry->created_at?->format('Y-m-d H:i'),
                'signature' => $sig?->signature,
                'public_key' => $sig?->public_key,
                'key_id' => $sig ? (int) $sig->key_id : null,
                'key_status' => $sig?->key_status,
                'key_user_id' => $sig ? (int) $sig->key_user_id : null,
                'key_fingerprint' => $sig
                    ? implode(':', str_split(strtoupper(substr(hash('sha256', $sig->public_key), 0, 16)), 4))
                    : null,
                'signer_name' => $sig?->signer_name,
                'signer_role' => $sig?->sig_role,
                'contribution' => $c ? [
                    'id' => (int) $c->id,
                    'group_id' => (int) $c->group_id,
                    'user_id' => (int) $c->user_id,
                    'period_number' => (int) $c->period_number,
                    'amount_cents' => (int) $c->amount_cents,
                ] : null,
            ];
        })->values();

        $verifications = DB::table('ledger_verifications')
            ->join('users', 'users.id', '=', 'ledger_verifications.user_id')
            ->where('ledger_verifications.group_id', $group->id)
            ->orderByDesc('ledger_verifications.id')
            ->limit(50)
            ->select(
                'ledger_verifications.id',
                'ledger_verifications.source',
                'ledger_verifications.valid',
                'ledger_verifications.entry_count',
                'ledger_verifications.failed_count',
                'ledger_verifications.head_hash',
                'ledger_verifications.summary_note',
                'ledger_verifications.verified_at',
                'users.name as verifier_name'
            )
            ->get();

        $last = $entries->last();
        $totalCollectedCents = (int) Contribution::where('group_id', $group->id)->sum('amount_cents');

        return response()->json([
            'group_id' => (int) $group->id,
            'group_name' => $group->name,
            'is_organizer' => $group->isOrganizedBy($user->id),
            'entry_count' => $entries->count(),
            'head_sequence' => $last ? (int) $last->sequence : 0,
            'head_hash' => $last ? $last->record_hash : str_repeat('0', 64),
            'total_collected_cents' => $totalCollectedCents,
            'entries' => $bundle,
            'checkpoints' => $bundle->where('entry_type', 'checkpoint')->reverse()->values(),
            'corrections' => $bundle->where('entry_type', 'correction')->reverse()->values(),
            'verifications' => $verifications,
        ]);
    }

    /**
     * Organiser appends a cryptographically signed ledger checkpoint and shares it with members.
     */
    public function storeCheckpoint(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->with('members')->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json(['message' => 'Only the group organiser can create signed checkpoints.'], 403);
        }

        $data = $request->validate([
            'signature' => 'required|string',
            'signed_at' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/'],
        ]);

        if (! $this->isFreshTimestamp($data['signed_at'])) {
            return response()->json(['message' => 'Signature timestamp is invalid or too old. Please try again.'], 422);
        }

        $key = $this->activeKey($user->id);
        if (! $key) {
            return response()->json(['message' => 'No active signing key registered for your account.'], 428);
        }

        $lastEntry = LedgerEntry::where('group_id', $group->id)->orderByDesc('sequence')->first();
        $uptoSeq = $lastEntry ? (int) $lastEntry->sequence : 0;
        $uptoHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);
        $entryCount = LedgerEntry::where('group_id', $group->id)->count();
        $totalCollectedCents = (int) Contribution::where('group_id', $group->id)->sum('amount_cents');

        $canonicalRecord = sprintf(
            '{"v":2,"type":"checkpoint","group_id":%d,"organizer_id":%d,"upto_sequence":%d,"upto_hash":"%s","entry_count":%d,"total_collected_cents":%d,"signed_at":"%s"}',
            $group->id,
            $user->id,
            $uptoSeq,
            $uptoHash,
            $entryCount,
            $totalCollectedCents,
            $data['signed_at']
        );

        if (! $this->verifyEd25519($key->public_key, $data['signature'], $canonicalRecord)) {
            return response()->json(['message' => 'Invalid cryptographic signature for checkpoint.'], 403);
        }

        $saved = $this->appendOrganiserEntry($group->id, 'checkpoint', $canonicalRecord, $key->id, $data['signature']);

        $now = now();
        $rows = $group->members
            ->filter(fn ($member) => (int) $member->id !== (int) $user->id)
            ->map(fn ($member) => [
                'user_id' => $member->id,
                'group_id' => $group->id,
                'category' => 'general',
                'title' => "Group Snapshot Saved (Receipt #{$saved['sequence']})",
                'message' => "{$user->name} saved a group snapshot for '{$group->name}' covering {$entryCount} record(s), total collected Rs. "
                    . number_format($totalCollectedCents / 100, 2) . '.',
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();
        if (! empty($rows)) {
            AppNotification::insert($rows);
        }

        return response()->json([
            'message' => "Group snapshot saved and shared with members (Receipt #{$saved['sequence']}).",
            'data' => $saved,
        ], 201);
    }

    /**
     * Organiser appends a cryptographically signed append-only correction record referencing an earlier block.
     */
    public function storeCorrection(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->with('members')->findOrFail($groupId);

        if (! $group->isOrganizedBy($user->id)) {
            return response()->json(['message' => 'Only the group organiser can record append-only corrections.'], 403);
        }

        $data = $request->validate([
            'target_sequence' => 'required|integer|min:1',
            'reason' => 'required|string|min:5|max:400',
            'signature' => 'required|string',
            'signed_at' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/'],
        ]);

        if (! $this->isFreshTimestamp($data['signed_at'])) {
            return response()->json(['message' => 'Signature timestamp is invalid or too old. Please try again.'], 422);
        }

        $target = LedgerEntry::where('group_id', $group->id)
            ->where('sequence', (int) $data['target_sequence'])
            ->first();
        if (! $target) {
            return response()->json(['message' => "Ledger Block #{$data['target_sequence']} does not exist."], 404);
        }

        $key = $this->activeKey($user->id);
        if (! $key) {
            return response()->json(['message' => 'No active signing key registered for your account.'], 428);
        }

        $cleanReason = trim($data['reason']);
        $canonicalRecord = json_encode([
            'v' => 2,
            'type' => 'correction',
            'group_id' => (int) $group->id,
            'organizer_id' => (int) $user->id,
            'target_sequence' => (int) $target->sequence,
            'reason' => $cleanReason,
            'signed_at' => $data['signed_at'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! $this->verifyEd25519($key->public_key, $data['signature'], $canonicalRecord)) {
            return response()->json(['message' => 'Invalid cryptographic signature for correction.'], 403);
        }

        $saved = $this->appendOrganiserEntry($group->id, 'correction', $canonicalRecord, $key->id, $data['signature']);

        $now = now();
        $rows = $group->members
            ->filter(fn ($member) => (int) $member->id !== (int) $user->id)
            ->map(fn ($member) => [
                'user_id' => $member->id,
                'group_id' => $group->id,
                'category' => 'general',
                'title' => "Organiser Note Added (Receipt #{$saved['sequence']})",
                'message' => "{$user->name} added a note referencing Receipt #{$target->sequence} in '{$group->name}': {$cleanReason}",
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();
        if (! empty($rows)) {
            AppNotification::insert($rows);
        }

        return response()->json([
            'message' => "Organiser note saved (Receipt #{$saved['sequence']}).",
            'data' => $saved,
        ], 201);
    }

    /**
     * Save an independent on-device verification result into verification history.
     */
    public function recordVerification(Request $request, $groupId)
    {
        $user = $request->user();
        $group = $user->groups()->findOrFail($groupId);

        $data = $request->validate([
            'source' => 'required|string|in:server,client_independent',
            'valid' => 'required|boolean',
            'entry_count' => 'required|integer|min:0',
            'failed_count' => 'required|integer|min:0',
            'head_hash' => 'required|string|size:64',
            'summary_note' => 'nullable|string|max:500',
        ]);

        DB::table('ledger_verifications')->insert([
            'group_id' => $group->id,
            'user_id' => $user->id,
            'source' => $data['source'],
            'valid' => (bool) $data['valid'],
            'entry_count' => (int) $data['entry_count'],
            'failed_count' => (int) $data['failed_count'],
            'head_hash' => $data['head_hash'],
            'summary_note' => $data['summary_note'] ?? null,
            'verified_at' => now(),
        ]);

        return response()->json(['message' => 'Verification recorded in audit history.'], 201);
    }

    private function isFreshTimestamp(string $iso): bool
    {
        try {
            $ts = Carbon::parse($iso);
            return abs(now()->timestamp - $ts->timestamp) <= 600;
        } catch (Exception $e) {
            return false;
        }
    }

    private function activeKey(int $userId)
    {
        return DB::table('member_keys')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->first();
    }

    private function verifyEd25519(string $publicKeyB64, string $sigB64, string $message): bool
    {
        $pk = base64_decode($publicKeyB64, true);
        $sig = base64_decode($sigB64, true);
        if ($pk === false || $sig === false
            || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        return sodium_crypto_sign_verify_detached($sig, $message, $pk);
    }

    private function appendOrganiserEntry(int $groupId, string $entryType, string $canonicalRecord, int $keyId, string $signatureB64): array
    {
        return DB::transaction(function () use ($groupId, $entryType, $canonicalRecord, $keyId, $signatureB64) {
            $lastEntry = LedgerEntry::where('group_id', $groupId)
                ->orderBy('sequence', 'desc')
                ->lockForUpdate()
                ->first();

            $sequence = $lastEntry ? $lastEntry->sequence + 1 : 1;
            $prevHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);
            $recordHash = hash('sha256', $prevHash . "\n" . $canonicalRecord);

            $ledgerEntry = LedgerEntry::create([
                'group_id' => $groupId,
                'sequence' => $sequence,
                'entry_type' => $entryType,
                'contribution_id' => null,
                'canonical_record' => $canonicalRecord,
                'record_hash' => $recordHash,
                'prev_hash' => $prevHash,
            ]);

            DB::table('ledger_signatures')->insert([
                'ledger_entry_id' => $ledgerEntry->id,
                'member_key_id' => $keyId,
                'role' => 'organiser',
                'signature' => $signatureB64,
                'created_at' => now(),
            ]);

            return [
                'sequence' => $sequence,
                'record_hash' => $recordHash,
                'prev_hash' => $prevHash,
                'entry_type' => $entryType,
            ];
        });
    }
}
