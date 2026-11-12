<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Contribution;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Exception;

class ContributionController extends Controller
{
    public function store(Request $request, $groupId)
    {
        $request->validate([
            'amount_cents' => 'required|integer|min:100',
            'canonical_record' => 'required|string',
            'signature' => 'required|string',
            'public_key' => 'required|string',
        ]);

        $group = $request->user()->groups()->findOrFail($groupId);

        // 1. Verify the Ed25519 Signature
        $publicKey = base64_decode($request->public_key);
        $signature = base64_decode($request->signature);
        
        $isValid = sodium_crypto_sign_verify_detached(
            $signature, 
            $request->canonical_record, 
            $publicKey
        );

        if (!$isValid) {
            return response()->json(['message' => 'Invalid cryptographic signature.'], 403);
        }

        // 2. Save to Database in a Transaction
        try {
            $result = DB::transaction(function () use ($request, $group) {
                
                // Find the last ledger entry for this group to get the prev_hash
                $lastEntry = LedgerEntry::where('group_id', $group->id)
                    ->orderBy('sequence', 'desc')
                    ->lockForUpdate() // Prevent race conditions
                    ->first();

                $sequence = $lastEntry ? $lastEntry->sequence + 1 : 1;
                $prevHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);

                // Calculate the hash of this record
                $recordHash = hash('sha256', $request->canonical_record);

                // NEW: Calculate the period number dynamically
                $existingContributionsCount = Contribution::where('group_id', $group->id)
                    ->where('user_id', $request->user()->id)
                    ->count();
                $periodNumber = $existingContributionsCount + 1;

                // Create the Contribution record
                $contribution = Contribution::create([
                    'group_id' => $group->id,
                    'user_id' => $request->user()->id,
                    'period_number' => $periodNumber, // Using dynamic period
                    'due_date' => now(),
                    'amount_cents' => $request->amount_cents,
                    'status' => 'confirmed',
                    'confirmed_at' => now(),
                ]);

                // Create the Ledger Entry (Research Contribution 1)
                $ledgerEntry = LedgerEntry::create([
                    'group_id' => $group->id,
                    'sequence' => $sequence,
                    'entry_type' => 'contribution',
                    'contribution_id' => $contribution->id,
                    'canonical_record' => $request->canonical_record,
                    'record_hash' => $recordHash,
                    'prev_hash' => $prevHash,
                ]);

                return $ledgerEntry;
            });

            return response()->json([
                'message' => 'Contribution recorded and cryptographically verified.',
                'ledger_entry' => $result
            ], 201);

        } catch (Exception $e) {
            return response()->json(['message' => 'Database error: ' . $e->getMessage()], 500);
        }
    }
}