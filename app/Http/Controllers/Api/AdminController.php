<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Service;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminController extends Controller
{
    /**
     * Get platform statistics.
     */
    public function stats(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $totalUsers = User::count();
        $totalServices = Service::where('status', 'approved')->count();
        $totalTransactions = Order::count();
        
        // Let's sum available/completed transaction amounts or simply total order value
        $platformRevenue = Order::where('status', 'completed')->sum('total_price');

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_users' => $totalUsers,
                'total_services' => $totalServices,
                'total_transactions' => $totalTransactions,
                'platform_revenue' => $platformRevenue,
            ]
        ]);
    }

    /**
     * Get list of all users.
     */
    public function users(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $perPage = min((int) $request->get('per_page', 25), 100);

        $users = User::withCount(['services' => function ($query) {
            $query->where('status', 'approved');
        }])->latest()->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $users
        ]);
    }

    /**
     * Suspend or reactivate a user account.
     */
    public function updateUserStatus(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:active,suspended',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $user = User::findOrFail($id);

        if ($user->id === $request->user()->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak dapat mengubah status akun sendiri.'
            ], 400);
        }

        $user->update(['status' => $request->status]);

        return response()->json([
            'status' => 'success',
            'message' => $request->status === 'suspended' ? 'Pengguna berhasil dinonaktifkan.' : 'Pengguna berhasil diaktifkan kembali.',
            'data' => $user
        ]);
    }

    /**
     * Get transaction history (all orders / payments).
     */
    public function transactions(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $perPage = min((int) $request->get('per_page', 25), 100);

        $orders = Order::with(['buyer:id,name,email', 'seller:id,name,email', 'service:id,title,price'])
            ->latest()
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $orders
        ]);
    }
}
