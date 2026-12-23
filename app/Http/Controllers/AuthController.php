<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const PHONE_RULE = 'nullable|string|max:20|regex:/^[0-9+\-\s]{7,20}$/';

    public function register(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'phone' => self::PHONE_RULE,
            'account_type' => 'nullable|string|in:member,organizer',
            'password' => 'required|string|min:8',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'account_type' => $request->input('account_type', 'member'),
            'password' => Hash::make($request->password),
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        // Stop pushes going to a logged-out phone, then revoke this device's token
        $user->forceFill(['fcm_token' => null])->save();
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => self::PHONE_RULE,
            'account_type' => 'nullable|string|in:member,organizer',
        ]);

        $user = $request->user();
        $nextType = $data['account_type'] ?? ($user->account_type ?? 'member');

        // Prevent downgrading to member if the user already organises an active group
        if ($nextType === 'member' && $user->isOrganizerAccount()) {
            $organisesGroup = DB::table('groups')->where('organizer_id', $user->id)->exists();
            if ($organisesGroup) {
                return response()->json([
                    'message' => 'You already organise a Seettu group, so your account must remain an Organiser account.',
                ], 422);
            }
        }

        $user->forceFill([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'account_type' => $nextType,
        ])->save();

        return response()->json($user->fresh());
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8',
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'Your current password is incorrect.'], 422);
        }

        $user->forceFill(['password' => $data['password']])->save();

        // Sign out every other device
        $currentId = $request->user()->currentAccessToken()->id;
        $user->tokens()->where('id', '!=', $currentId)->delete();

        return response()->json(['message' => 'Password changed.']);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $email = strtolower(trim($request->email));
        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        if ($user) {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                ['token' => Hash::make($code), 'created_at' => now()]
            );
            Cache::forget('reset_attempts:' . $user->email);

            try {
                Mail::raw(
                    "Hello {$user->name},\n\n"
                    . "Your SeettuSure password reset code is: {$code}\n\n"
                    . "It expires in 15 minutes. If you did not ask for this, ignore this email.\n\n"
                    . "SeettuSure",
                    function ($message) use ($user) {
                        $message->to($user->email)->subject('Your SeettuSure password reset code');
                    }
                );
            } catch (\Throwable $e) {
                Log::error('Password reset email failed: ' . $e->getMessage());
            }
        }

        // Same answer whether or not the email exists
        return response()->json([
            'message' => 'If that email is registered, a 6-digit code has been sent. It expires in 15 minutes.',
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'code' => 'required|digits:6',
            'password' => 'required|string|min:8',
        ]);

        $email = strtolower(trim($data['email']));
        $invalid = fn () => response()->json(['message' => 'Invalid or expired code.'], 422);

        $user = User::whereRaw('lower(email) = ?', [$email])->first();
        $record = $user ? DB::table('password_reset_tokens')->where('email', $user->email)->first() : null;

        if (! $record) {
            return $invalid();
        }

        if (Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            return $invalid();
        }

        $key = 'reset_attempts:' . $user->email;
        $attempts = (int) Cache::get($key, 0);

        if ($attempts >= 5) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            return $invalid();
        }

        if (! Hash::check($data['code'], $record->token)) {
            Cache::put($key, $attempts + 1, now()->addMinutes(15));
            return $invalid();
        }

        $user->forceFill(['password' => $data['password']])->save();

        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        Cache::forget($key);
        $user->tokens()->delete(); // sign out everywhere

        return response()->json(['message' => 'Password reset. Please log in with your new password.']);
    }
}