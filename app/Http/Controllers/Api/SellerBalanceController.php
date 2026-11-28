<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SellerBalance;
use App\Models\TransactionHistory;
use Illuminate\Http\Request;

class SellerBalanceController extends Controller
{
    public function show(Request $request)
    {
        $balance = SellerBalance::firstOrCreate(
            ['user_id' => $request->user()->id],
            ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
        );

        return response()->json([
            'status' => 'success',
            'data' => $balance,
        ]);
    }

    public function transactions(Request $request)
    {
        $transactions = TransactionHistory::with(['order', 'payment'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(15);

        return response()->json([
            'status' => 'success',
            'data' => $transactions,
        ]);
    }
}
