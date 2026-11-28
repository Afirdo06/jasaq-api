<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\SellerVerification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class SellerVerificationController extends Controller
{
    /**
     * Buyer submits seller verification application.
     */
    public function apply(Request $request)
    {
        $user = $request->user();

        // Only buyers can apply
        if ($user->role !== 'buyer') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya buyer yang dapat mendaftar menjadi seller.',
            ], 403);
        }

        // Check existing pending/approved
        $existing = SellerVerification::where('user_id', $user->id)->first();
        if ($existing && $existing->status === 'approved') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Akun Anda sudah terverifikasi sebagai seller.',
            ], 409);
        }
        if ($existing && $existing->status === 'pending') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Permohonan Anda sedang dalam proses peninjauan.',
            ], 409);
        }

        $validator = Validator::make($request->all(), [
            'full_name'         => 'required|string|max:255',
            'identity_number'   => 'required|string|max:20',
            'phone'             => 'required|string|max:20',
            'address'           => 'required|string',
            'bank_name'         => 'required|string|max:100',
            'bank_account_number' => 'required|string|max:50',
            'bank_passbook'     => 'required|file|mimes:jpeg,png,jpg,pdf|max:5120',
            'portfolio_link'    => 'nullable|url',
            'identity_document' => 'required|file|mimes:jpeg,png,jpg,pdf|max:5120',
            'selfie_with_id'    => 'required|image|mimes:jpeg,png,jpg|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $idDocPath    = $request->file('identity_document')->store('verifications/identity', 'public');
        $selfiePath   = $request->file('selfie_with_id')->store('verifications/selfie', 'public');
        $passbookPath = $request->file('bank_passbook')->store('verifications/passbook', 'public');

        $verification = SellerVerification::updateOrCreate(
            ['user_id' => $user->id],
            [
                'full_name'         => $request->full_name,
                'identity_number'   => $request->identity_number,
                'phone'             => $request->phone,
                'address'           => $request->address,
                'bank_name'         => $request->bank_name,
                'bank_account_number' => $request->bank_account_number,
                // Disk 'public' sudah memuat APP_URL, jadi jangan ditempel lagi.
                'bank_passbook'     => Storage::disk('public')->url($passbookPath),
                'portfolio_link'    => $request->portfolio_link,
                'identity_document' => Storage::disk('public')->url($idDocPath),
                'selfie_with_id'    => Storage::disk('public')->url($selfiePath),
                'status'            => 'pending',
                'rejection_reason'  => null,
                'seller_verified_at' => null,
            ]
        );

        Notification::create([
            'user_id' => $user->id,
            'type'    => 'seller_applied',
            'title'   => 'Permohonan Seller Terkirim',
            'message' => 'Permohonan Anda sedang ditinjau oleh tim admin JASAQ. Kami akan menghubungi Anda dalam 1×24 jam.',
        ]);

        return response()->json([
            'status'  => 'success',
            'data'    => $verification,
            'message' => 'Permohonan seller berhasil dikirim.',
        ], 201);
    }

    /**
     * Buyer checks their own verification status.
     */
    public function myStatus(Request $request)
    {
        $verification = SellerVerification::where('user_id', $request->user()->id)->first();

        return response()->json([
            'status' => 'success',
            'data'   => $verification,
        ]);
    }

    /**
     * Admin: list all verification applications.
     */
    public function index(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $query = SellerVerification::with('user:id,name,email,avatar,role');

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $verifications = $query->latest()->get();

        return response()->json([
            'status' => 'success',
            'data'   => $verifications,
        ]);
    }

    /**
     * Admin: view single verification.
     */
    public function show(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $verification = SellerVerification::with('user:id,name,email,avatar,role')->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data'   => $verification,
        ]);
    }

    /**
     * Admin: approve seller verification.
     * → changes user role to 'seller' and sets seller_verified_at.
     */
    public function approve(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $verification = SellerVerification::with('user')->findOrFail($id);

        $verification->update([
            'status'             => 'approved',
            'rejection_reason'   => null,
            'seller_verified_at' => now(),
        ]);

        // Upgrade user role
        $verification->user->update([
            'role'               => 'seller',
            'seller_verified_at' => now(),
        ]);

        // Carry the bank details already provided during verification over to
        // seller_bank_accounts (the table the payout/settlement flow actually reads),
        // so the seller isn't forced to re-enter the same account a second time.
        if ($verification->bank_name && $verification->bank_account_number) {
            \App\Models\SellerBankAccount::firstOrCreate(
                [
                    'seller_id'      => $verification->user_id,
                    'account_number' => $verification->bank_account_number,
                ],
                [
                    'bank_name'            => $verification->bank_name,
                    'account_holder_name'  => $verification->full_name,
                    'is_primary'           => true,
                ]
            );
        }

        Notification::create([
            'user_id' => $verification->user_id,
            'type'    => 'seller_approved',
            'title'   => 'Selamat! Akun Seller Aktif',
            'message' => 'Selamat, akun seller telah terverifikasi. Anda sekarang bisa mulai membuat dan memposting jasa di JASAQ.',
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Seller berhasil diverifikasi. Role telah diubah menjadi seller.',
            'data'    => $verification,
        ]);
    }

    /**
     * Admin: reject seller verification with reason.
     */
    public function reject(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'rejection_reason' => 'required|string|min:3',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $verification = SellerVerification::with('user')->findOrFail($id);

        $verification->update([
            'status'           => 'rejected',
            'rejection_reason' => $request->rejection_reason,
        ]);

        Notification::create([
            'user_id' => $verification->user_id,
            'type'    => 'seller_rejected',
            'title'   => 'Permohonan Seller Ditolak',
            'message' => "Pengajuan seller ditolak. Silakan perbaiki data yang diperlukan. Alasan: {$request->rejection_reason}",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Permohonan seller berhasil ditolak.',
            'data'    => $verification,
        ]);
    }
}
