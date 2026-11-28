<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\EmailVerificationOtp;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;


class AuthController extends Controller
{
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:users,username',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            // 'admin' is intentionally excluded — that role can only be granted internally,
            // never chosen by a public registration request.
            'role' => 'nullable|in:buyer,seller',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        try {
            // 'role' from the request is only the registrant's stated intent (used by the
            // frontend to decide whether to redirect into the seller-verification form).
            // The stored role always starts as 'buyer' — becoming a seller still requires
            // going through seller verification and admin approval, same as everyone else.
            $user = User::create([
                'name' => $request->name,
                'username' => $request->username,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'role' => 'buyer',
            ]);

            $this->issueOtp($user);

            return response()->json([
                'status' => 'success',
                'data' => [
                    'user' => $user,
                ]
            ]);
        } catch (\Throwable $e) {
            Log::error('[auth-register] failed', [
                'email' => $request->input('email'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Registration failed',
            ], 500);
        }

    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        Log::info('[auth-login] attempt', [
            'email' => $request->input('email'),
        ]);

        $ok = Auth::attempt($credentials);

        Log::info('[auth-login] attempt_result', [
            'ok' => $ok,
            'auth_check' => Auth::check(),
        ]);

        if (! $ok) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid credentials'
            ], 401);
        }

        if (Auth::user()->status === 'suspended') {
            Auth::logout();

            return response()->json([
                'status' => 'error',
                'message' => 'Akun Anda telah dinonaktifkan. Silakan hubungi admin.'
            ], 403);
        }

        $request->session()->regenerate();

        Log::info('[auth-login] session_regenerated', [
            'session_id' => $request->session()->getId(),
            'user_id' => Auth::id(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => Auth::user(),
        ]);
    }




    public function logout(Request $request)
    {
        Auth::logout();


        $request->session()->invalidate();
        $request->session()->regenerateToken();


        return response()->json([
            'status' => 'success',
            'message' => 'Logged out'
        ]);

    }

    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        // Always respond success regardless of whether the email exists,
        // so this endpoint can't be used to enumerate registered accounts.
        Password::sendResetLink($request->only('email'));

        return response()->json([
            'status' => 'success',
            'message' => 'Jika email terdaftar, tautan reset password telah dikirim.',
        ]);
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'status' => 'error',
                'message' => 'Token reset password tidak valid atau sudah kedaluwarsa.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Password berhasil diubah. Silakan masuk dengan password baru Anda.',
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'name'     => 'sometimes|required|string|max:255',
            'username' => 'sometimes|required|string|max:255|alpha_dash|unique:users,username,' . $user->id,
            'phone'    => 'sometimes|nullable|string|max:20',
            'bio'      => 'sometimes|nullable|string|max:500',
            'avatar'   => 'sometimes|nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $data = $validator->safe()->except('avatar');

        if ($request->hasFile('avatar')) {
            $data['avatar'] = $request->file('avatar')->store('avatars', 'public');
        }

        $user->fill($data)->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Profil berhasil diperbarui.',
            'data' => $user->fresh(),
        ]);
    }

    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', $request->email)->first();
        $generic = [
            'status' => 'success',
            'message' => 'Jika email terdaftar dan belum terverifikasi, kode verifikasi telah dikirim.',
        ];

        // Same non-enumeration principle as forgotPassword(): a missing or
        // already-verified account still gets a generic success reply.
        if (! $user || $user->hasVerifiedEmail()) {
            return response()->json($generic);
        }

        // Cooldown: email_otp_expires_at is set to issue-time + 10 minutes, so
        // "issued less than 60s ago" is the same as "still more than 9 minutes
        // from expiring". Skip resending (but still reply success) inside that window.
        $recentlySent = $user->email_otp_expires_at
            && now()->lt($user->email_otp_expires_at->copy()->subMinutes(9));

        if (! $recentlySent) {
            $this->issueOtp($user);
        }

        return response()->json($generic);
    }

    public function verifyOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'code' => 'required|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode verifikasi tidak valid.',
            ], 422);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Email sudah terverifikasi sebelumnya.',
            ]);
        }

        if (! $user->email_otp_hash || ! $user->email_otp_expires_at || now()->gt($user->email_otp_expires_at)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode verifikasi sudah kedaluwarsa. Silakan minta kode baru.',
            ], 422);
        }

        if ($user->email_otp_attempts >= 5) {
            return response()->json([
                'status' => 'error',
                'message' => 'Terlalu banyak percobaan salah. Silakan minta kode baru.',
            ], 422);
        }

        if (! Hash::check($request->code, $user->email_otp_hash)) {
            $user->increment('email_otp_attempts');

            return response()->json([
                'status' => 'error',
                'message' => 'Kode verifikasi salah.',
            ], 422);
        }

        // markEmailAsVerified() saves the model itself — stage the OTP-clearing
        // fields on the same in-memory instance first so both changes land in
        // one UPDATE query instead of two round-trips.
        $user->forceFill([
            'email_otp_hash' => null,
            'email_otp_expires_at' => null,
            'email_otp_attempts' => 0,
        ]);
        $user->markEmailAsVerified();

        return response()->json([
            'status' => 'success',
            'message' => 'Email berhasil diverifikasi.',
        ]);
    }

    private function issueOtp(User $user): void
    {
        $code = (string) random_int(100000, 999999);

        $user->forceFill([
            'email_otp_hash' => Hash::make($code),
            'email_otp_expires_at' => now()->addMinutes(10),
            'email_otp_attempts' => 0,
        ])->save();

        $user->notify(new EmailVerificationOtp($code));
    }

    public function me(Request $request)
    {
        Log::info('[auth-me] called', [
            'user_id' => $request->user()?->id,
            'guard' => auth()->getDefaultDriver(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $request->user()
        ]);
    }
}
