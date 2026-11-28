<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BuyerVerification;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class BuyerVerificationController extends Controller
{
    /**
     * Buyer submits identity verification (optional trust badge — does not gate checkout).
     */
    public function apply(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'buyer') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya buyer yang dapat mengajukan verifikasi identitas ini.',
            ], 403);
        }

        $existing = BuyerVerification::where('user_id', $user->id)->first();
        if ($existing && $existing->status === 'approved') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Identitas Anda sudah terverifikasi.',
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
            'identity_document' => 'required|file|mimes:jpeg,png,jpg,pdf|max:5120',
            'selfie_with_id'    => 'required|image|mimes:jpeg,png,jpg|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $idDocPath  = $request->file('identity_document')->store('verifications/buyer-identity', 'public');
        $selfiePath = $request->file('selfie_with_id')->store('verifications/buyer-selfie', 'public');

        $verification = BuyerVerification::updateOrCreate(
            ['user_id' => $user->id],
            [
                'full_name'         => $request->full_name,
                'identity_number'   => $request->identity_number,
                'phone'             => $request->phone,
                'address'           => $request->address,
                // Disk 'public' sudah memuat APP_URL, jadi jangan ditempel lagi.
                'identity_document' => Storage::disk('public')->url($idDocPath),
                'selfie_with_id'    => Storage::disk('public')->url($selfiePath),
                'status'            => 'pending',
                'rejection_reason'  => null,
                'buyer_verified_at' => null,
            ]
        );

        Notification::create([
            'user_id' => $user->id,
            'type'    => 'buyer_verification_applied',
            'title'   => 'Verifikasi Identitas Terkirim',
            'message' => 'Permohonan verifikasi identitas Anda sedang ditinjau oleh tim admin JASAQ.',
        ]);

        return response()->json([
            'status'  => 'success',
            'data'    => $verification,
            'message' => 'Permohonan verifikasi identitas berhasil dikirim.',
        ], 201);
    }

    /**
     * Buyer checks their own verification status.
     */
    public function myStatus(Request $request)
    {
        $verification = BuyerVerification::where('user_id', $request->user()->id)->first();

        return response()->json([
            'status' => 'success',
            'data'   => $verification,
        ]);
    }

    /**
     * Admin: list all buyer verification applications.
     */
    public function index(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $query = BuyerVerification::with('user:id,name,email,avatar,role');

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        return response()->json([
            'status' => 'success',
            'data'   => $query->latest()->get(),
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

        return response()->json([
            'status' => 'success',
            'data'   => BuyerVerification::with('user:id,name,email,avatar,role')->findOrFail($id),
        ]);
    }

    /**
     * Admin: approve buyer identity verification.
     * Sets a trust badge only — the user's role and checkout access are unaffected.
     */
    public function approve(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $verification = BuyerVerification::with('user')->findOrFail($id);

        $verification->update([
            'status'             => 'approved',
            'rejection_reason'   => null,
            'buyer_verified_at'  => now(),
        ]);

        $verification->user->update([
            'buyer_verified_at' => now(),
        ]);

        Notification::create([
            'user_id' => $verification->user_id,
            'type'    => 'buyer_verification_approved',
            'title'   => 'Identitas Terverifikasi',
            'message' => 'Selamat, identitas Anda telah terverifikasi. Lencana Buyer Terverifikasi kini tampil di profil Anda.',
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Identitas buyer berhasil diverifikasi.',
            'data'    => $verification,
        ]);
    }

    /**
     * Admin: reject buyer identity verification with reason.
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

        $verification = BuyerVerification::with('user')->findOrFail($id);

        $verification->update([
            'status'           => 'rejected',
            'rejection_reason' => $request->rejection_reason,
        ]);

        Notification::create([
            'user_id' => $verification->user_id,
            'type'    => 'buyer_verification_rejected',
            'title'   => 'Verifikasi Identitas Ditolak',
            'message' => "Pengajuan verifikasi identitas ditolak. Silakan perbaiki data yang diperlukan. Alasan: {$request->rejection_reason}",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Permohonan verifikasi berhasil ditolak.',
            'data'    => $verification,
        ]);
    }
}
