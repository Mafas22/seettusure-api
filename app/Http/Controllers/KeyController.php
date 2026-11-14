<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KeyController extends Controller
{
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

        $keyId = DB::transaction(function () use ($existing, $userId, $b64) {
            // Revoke every other active key of this user (history is kept)
            DB::table('member_keys')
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

        return response()->json(['key_id' => $keyId, 'public_key' => $b64]);
    }
}