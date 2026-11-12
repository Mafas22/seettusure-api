<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Contribution;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Exception;
use Carbon\Carbon;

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
                
                $lastEntry = LedgerEntry::where('group_id', $group->id)
                    ->orderBy('sequence', 'desc')
                    ->lockForUpdate()
                    ->first();

                $sequence = $lastEntry ? $lastEntry->sequence + 1 : 1;
                $prevHash = $lastEntry ? $lastEntry->record_hash : str_repeat('0', 64);
                $recordHash = hash('sha256', $request->canonical_record);

                $existingContributionsCount = Contribution::where('group_id', $group->id)
                    ->where('user_id', $request->user()->id)
                    ->count();
                $periodNumber = $existingContributionsCount + 1;

                // --- NEW: LATE FEE CALCULATION ---
                // For demo purposes, we assume the due date is the 15th of the current month.
                // If paid after the 15th, apply a 2% late fee.
                $today = Carbon::now();
                $dueDate = Carbon::now()->startOfMonth()->addDays(14); // 15th of the month
                
                $lateFeeCents = 0;
                $status = 'confirmed';
                
                if ($today->gt($dueDate)) {
                    $lateFeeCents = (int) round($request->amount_cents * 0.02); // 2% fee
                    $status = 'late';
                }

                $contribution = Contribution::create([
                    'group_id' => $group->id,
                    'user_id' => $request->user()->id,
                    'period_number' => $periodNumber,
                    'due_date' => $dueDate,
                    'amount_cents' => $request->amount_cents,
                    'late_fee_cents' => $lateFeeCents, // Save the late fee
                    'status' => $status,
                    'confirmed_at' => now(),
                ]);

                $ledgerEntry = LedgerEntry::create([
                    'group_id' => $group->id,
                    'sequence' => $sequence,
                    'entry_type' => 'contribution',
                    'contribution_id' => $contribution->id,
                    'canonical_record' => $request->canonical_record,
                    'record_hash' => $recordHash,
                    'prev_hash' => $prevHash,
                ]);

                return [
                    'ledger_entry' => $ledgerEntry,
                    'late_fee_cents' => $lateFeeCents,
                    'status' => $status
                ];
            });

            $message = 'Contribution recorded and cryptographically verified.';
            if ($result['late_fee_cents'] > 0) {
                $message .= ' A late fee of Rs. ' . ($result['late_fee_cents'] / 100) . ' was applied.';
            }

            return response()->json([
                'message' => $message,
                'data' => $result
            ], 201);

        } catch (Exception $e) {
            return response()->json(['message' => 'Database error: ' . $e->getMessage()], 500);
        }
    }
}