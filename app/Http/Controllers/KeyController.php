<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KeyController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $keys = DB::table('member_keys')
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->get();

        $sigCounts = DB::table('ledger_signatures')
            ->whereIn('member_key_id', $keys->pluck('id'))
            ->select('member_key_id', DB::raw('COUNT(*) as total'))
            ->groupBy('member_key_id')
            ->pluck('total', 'member_key_id');

        $formatted = $keys->map(function ($k) use ($sigCounts) {
            $fp = strtoupper(substr(hash('sha256', $k->public_key), 0, 16));
            return [
                'id' => (int) $k->id,
                'public_key' => $k->public_key,
                'fingerprint' => implode(':', str_split($fp, 4)),
                'status' => $k->status,
                'signatures_count' => (int) ($sigCounts[$k->id] ?? 0),
                'created_at' => $k->created_at,
                'revoked_at' => $k->revoked_at,
            ];
        })->values();

        return response()->json([
            'active_key' => $formatted->firstWhere('status', 'active'),
            'keys' => $formatted,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'public_key' => 'required|string',
        ]);

        $raw = base64_decode($request->public_key, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return response()->json(['message' => 'Invalid public key.'], 422);
        }

        $b64 = base64_encode($raw);
        $userId = $request->user()->id;

        $existing = DB::table('member_keys')->where('public_key', $b64)->first();
        if ($existing && (int) $existing->user_id !== (int) $userId) {
            return response()->json(['message' => 'This key belongs to another account.'], 409);
        }

        $revokedCount = 0;
        $keyId = DB::transaction(function () use ($existing, $userId, $b64, &$revokedCount) {
            // Revoke every other active key of this user (history is kept for verifying earlier signatures)
            $revokedCount = DB::table('member_keys')
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->where('public_key', '!=', $b64)
                ->update(['status' => 'revoked', 'revoked_at' => now(), 'updated_at' => now()]);

            if ($existing) {
                if ($existing->status !== 'active') {
                    DB::table('member_keys')->where('id', $existing->id)
                        ->update(['status' => 'active', 'revoked_at' => null, 'updated_at' => now()]);
                }
                return $existing->id;
            }

            return DB::table('member_keys')->insertGetId([
                'user_id' => $userId,
                'public_key' => $b64,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $fp = strtoupper(substr(hash('sha256', $b64), 0, 16));

        return response()->json([
            'key_id' => $keyId,
            'public_key' => $b64,
            'fingerprint' => implode(':', str_split($fp, 4)),
            'replaced_previous' => $revokedCount > 0,
        ]);
    }
}
