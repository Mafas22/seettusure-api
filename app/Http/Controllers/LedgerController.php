<?php

namespace App\Http\Controllers;

use App\Models\Contribution;
use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LedgerController extends Controller
{
    public function verify(Request $request, $groupId)
    {
        $group = $request->user()->groups()->findOrFail($groupId);

        $entries = LedgerEntry::where('group_id', $group->id)->orderBy('sequence')->get();

        $signatures = DB::table('ledger_signatures')
            ->join('member_keys', 'member_keys.id', '=', 'ledger_signatures.member_key_id')
            ->whereIn('ledger_signatures.ledger_entry_id', $entries->pluck('id'))
            ->where('ledger_signatures.role', 'member')
            ->select(
                'ledger_signatures.ledger_entry_id',
                'ledger_signatures.signature',
                'member_keys.public_key',
                'member_keys.user_id as key_user_id'
            )
            ->get()
            ->keyBy('ledger_entry_id');

        $contributions = Contribution::whereIn('id', $entries->pluck('contribution_id')->filter())
            ->get()
            ->keyBy('id');

        $results = [];
        $allValid = true;
        $expectedPrev = str_repeat('0', 64);
        $expectedSeq = 1;

        foreach ($entries as $entry) {
            $reason = null;

            if ((int) $entry->sequence !== $expectedSeq) {
                $reason = 'Sequence gap';
            } elseif ($entry->prev_hash !== $expectedPrev) {
                $reason = 'Broken chain link';
            } elseif ($entry->record_hash !== hash('sha256', $entry->prev_hash . "\n" . $entry->canonical_record)) {
                $reason = 'Hash mismatch';
            } else {
                $sig = $signatures->get($entry->id);
                if (!$sig) {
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

                    if (!$ok) {
                        $reason = 'Invalid signature';
                    } else {
                        $rec = json_decode($entry->canonical_record, true);
                        $c = $contributions->get($entry->contribution_id);
                        if (!is_array($rec) || !$c
                            || (int) ($rec['user_id'] ?? 0) !== (int) $c->user_id
                            || (int) ($rec['user_id'] ?? 0) !== (int) $sig->key_user_id
                            || (int) ($rec['group_id'] ?? 0) !== (int) $c->group_id
                            || (int) ($rec['period'] ?? 0) !== (int) $c->period_number
                            || (int) ($rec['amount_cents'] ?? 0) !== (int) $c->amount_cents) {
                            $reason = 'Record does not match contribution';
                        }
                    }
                }
            }

            $valid = $reason === null;
            if (!$valid) {
                $allValid = false;
            }

            $results[] = [
                'sequence' => (int) $entry->sequence,
                'valid' => $valid,
                'reason' => $reason,
            ];

            $expectedPrev = $entry->record_hash;
            $expectedSeq++;
        }

        return response()->json([
            'valid' => $allValid,
            'entry_count' => count($results),
            'head_hash' => $expectedPrev,
            'entries' => $results,
        ]);
    }
}