<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SellerBankAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SellerBankAccountController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();

        if ($user->role !== 'seller') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only sellers can view bank accounts'
            ], 403);
        }

        $accounts = SellerBankAccount::where('seller_id', $user->id)->get();

        return response()->json([
            'status' => 'success',
            'data' => $accounts
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();

        if ($user->role !== 'seller') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only sellers can create bank accounts'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'bank_name' => 'required|string|max:100',
            'account_number' => 'required|string|unique:seller_bank_accounts',
            'account_holder_name' => 'required|string|max:255',
            'account_type' => 'nullable|string|in:individual,business',
            'is_primary' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        // Rekening baru hanya menjadi utama bila diminta, atau bila ini rekening
        // pertama seller. Sebelumnya nilainya default true tanpa menurunkan
        // rekening lama, sehingga seller bisa punya dua rekening utama sekaligus.
        $sudahPunya = SellerBankAccount::where('seller_id', $user->id)->exists();
        $jadiUtama  = $request->boolean('is_primary') || ! $sudahPunya;

        $account = DB::transaction(function () use ($request, $user, $jadiUtama) {
            if ($jadiUtama) {
                SellerBankAccount::where('seller_id', $user->id)
                    ->update(['is_primary' => false]);
            }

            return SellerBankAccount::create([
                'seller_id' => $user->id,
                'bank_name' => $request->bank_name,
                'account_number' => $request->account_number,
                'account_holder_name' => $request->account_holder_name,
                'account_type' => $request->account_type,
                'is_primary' => $jadiUtama,
                'is_verified' => false,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Bank account created successfully',
            'data' => $account
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();

        if ($user->role !== 'seller') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only sellers can update bank accounts'
            ], 403);
        }

        $account = SellerBankAccount::where('seller_id', $user->id)
            ->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'bank_name' => 'sometimes|string|max:100',
            'account_number' => 'sometimes|string|unique:seller_bank_accounts,account_number,' . $id,
            'account_holder_name' => 'sometimes|string|max:255',
            'account_type' => 'nullable|string|in:individual,business',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $account->update($request->only('bank_name', 'account_number', 'account_holder_name', 'account_type'));

        return response()->json([
            'status' => 'success',
            'message' => 'Bank account updated successfully',
            'data' => $account
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $user = Auth::user();

        if ($user->role !== 'seller') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only sellers can delete bank accounts'
            ], 403);
        }

        $account = SellerBankAccount::where('seller_id', $user->id)
            ->findOrFail($id);

        if ($account->is_primary && SellerBankAccount::where('seller_id', $user->id)->count() > 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Rekening utama tidak dapat dihapus. Tetapkan rekening lain sebagai utama terlebih dahulu.'
            ], 400);
        }

        // Rekening yang sudah pernah dipakai sebagai tujuan pencairan dilindungi
        // foreign key ON DELETE RESTRICT agar jejak audit settlement tetap utuh.
        if ($account->settlements()->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Rekening ini sudah pernah digunakan untuk pencairan dana sehingga tidak dapat dihapus. Anda masih dapat mengubah datanya atau menetapkan rekening lain sebagai rekening utama.'
            ], 409);
        }

        $account->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Bank account deleted successfully'
        ]);
    }

    public function setPrimary(Request $request, $id)
    {
        $user = Auth::user();

        if ($user->role !== 'seller') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only sellers can set primary bank account'
            ], 403);
        }

        $account = SellerBankAccount::where('seller_id', $user->id)
            ->findOrFail($id);

        // Penurunan rekening lain harus mengecualikan rekening sasaran. Pada versi
        // sebelumnya seluruh rekening diturunkan lebih dulu, lalu sasaran disetel
        // lewat $account->update(). Bila $account terlanjur dimuat dalam keadaan
        // is_primary = true, Eloquent menganggapnya tidak berubah dan sama sekali
        // tidak mengirim UPDATE — akibatnya tidak ada rekening utama tersisa,
        // sementara respons tetap melaporkan berhasil.
        DB::transaction(function () use ($user, $account) {
            SellerBankAccount::where('seller_id', $user->id)
                ->whereKeyNot($account->getKey())
                ->update(['is_primary' => false]);

            SellerBankAccount::whereKey($account->getKey())
                ->update(['is_primary' => true]);
        });

        $account->refresh();

        return response()->json([
            'status' => 'success',
            'message' => 'Primary bank account set successfully',
            'data' => $account
        ]);
    }
}
