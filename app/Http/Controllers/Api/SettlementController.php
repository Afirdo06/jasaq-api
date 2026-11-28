<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Settlement;
use App\Models\Order;
use App\Models\Notification;
use App\Models\SellerBalance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SettlementController extends Controller
{
    public function index(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $settlements = Settlement::with([
            'order',
            'seller:id,name,email',
            'bankAccount'
        ])
        ->orderBy('created_at', 'desc')
        ->paginate(20);

        return response()->json([
            'status' => 'success',
            'data' => $settlements
        ]);
    }

    public function show(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $settlement = Settlement::with([
            'order.buyer',
            'order.seller',
            'seller:id,name,email',
            'bankAccount'
        ])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $settlement
        ]);
    }

    public function process(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $settlement = Settlement::findOrFail($id);

        if ($settlement->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Settlement is not in pending status'
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'transfer_reference' => 'required|string',
            'platform_fee' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        if ($request->platform_fee) {
            $settlement->platform_fee = $request->platform_fee;
            $settlement->net_amount = $settlement->amount - $request->platform_fee;
        }

        // Tahan saldo seller selama pencairan diproses supaya nominal yang sama
        // tidak dapat diajukan atau dicairkan dua kali.
        try {
            DB::transaction(function () use ($settlement, $request) {
                $balance = SellerBalance::where('user_id', $settlement->seller_id)->lockForUpdate()->first();
                if (!$balance || $balance->available_balance < $settlement->amount) {
                    throw new \RuntimeException('Saldo tersedia seller tidak mencukupi untuk pencairan ini.');
                }
                $balance->available_balance -= $settlement->amount;
                $balance->withheld_balance += $settlement->amount;
                $balance->save();

                $settlement->update([
                    'status' => 'processing',
                    'transfer_reference' => $request->transfer_reference,
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }

        // Notify seller
        Notification::create([
            'user_id' => $settlement->seller_id,
            'type' => 'settlement_processing',
            'title' => 'Settlement Processing',
            'message' => "Your settlement of Rp " . number_format($settlement->net_amount, 0, ',', '.') . " is being processed.",
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Settlement moved to processing',
            'data' => $settlement
        ]);
    }

    public function confirmTransfer(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $settlement = Settlement::findOrFail($id);

        if (!in_array($settlement->status, ['pending', 'processing'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Settlement cannot be confirmed in current status'
            ], 400);
        }

        // Kurangi saldo seller sesuai tahap pencairannya. Tanpa langkah ini
        // available_balance tidak pernah berkurang meski dana sudah ditransfer.
        $dariProses = $settlement->status === 'processing';
        try {
            DB::transaction(function () use ($settlement, $dariProses) {
                $balance = SellerBalance::where('user_id', $settlement->seller_id)->lockForUpdate()->first();
                if (!$balance) {
                    throw new \RuntimeException('Data saldo seller tidak ditemukan.');
                }
                if ($dariProses) {
                    // Nominal sudah ditahan saat pencairan diproses.
                    $balance->withheld_balance -= $settlement->amount;
                } else {
                    // Dikonfirmasi langsung tanpa melalui tahap processing.
                    if ($balance->available_balance < $settlement->amount) {
                        throw new \RuntimeException('Saldo tersedia seller tidak mencukupi untuk pencairan ini.');
                    }
                    $balance->available_balance -= $settlement->amount;
                }
                $balance->save();

                $settlement->update([
                    'status' => 'transferred',
                    'transferred_at' => now(),
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }

        // Notify seller with bank transfer confirmation
        Notification::create([
            'user_id' => $settlement->seller_id,
            'type' => 'settlement_transferred',
            'title' => 'Settlement Transferred',
            'message' => "Your settlement of Rp " . number_format($settlement->net_amount, 0, ',', '.') . " has been transferred to " . 
                        $settlement->bankAccount->bank_name . " account ending in " . 
                        substr($settlement->bankAccount->account_number, -4),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Settlement confirmed as transferred',
            'data' => $settlement
        ]);
    }

    /**
     * Seller: view their own settlement (payout) history.
     */
    public function mySettlements(Request $request)
    {
        $settlements = Settlement::with(['order', 'bankAccount'])
            ->where('seller_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $settlements
        ]);
    }

    /**
     * Create settlements for all mutually confirmed orders
     * This should be called by admin or scheduler
     */
    public function createSettlementsForConfirmedOrders(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        // Eligible = escrow has actually been released to the seller's available_balance.
        // Note: this deliberately does NOT require buyer_confirmed/seller_confirmed — those
        // flags are only set by the /orders/{id}/confirm flow, while a buyer releasing payment
        // via the chat "Setujui & Rilis Pembayaran" button (/payments/{id}/release) never touches
        // them. escrow_status='released' is the one signal both release paths set consistently.
        $confirmedOrders = Order::where('escrow_status', 'released')
            ->where('payment_status', 'paid')
            ->whereDoesntHave('settlement')
            ->with(['seller.bankAccounts'])
            ->get();

        $createdCount = 0;
        $errors = [];

        foreach ($confirmedOrders as $order) {
            try {
                $primaryBankAccount = $order->seller->bankAccounts()->where('is_primary', true)->first();

                if (!$primaryBankAccount) {
                    $errors[] = "Order {$order->order_code}: Seller has no primary bank account";
                    continue;
                }

                Settlement::create([
                    'order_id' => $order->id,
                    'seller_id' => $order->seller_id,
                    'bank_account_id' => $primaryBankAccount->id,
                    'amount' => $order->escrow_amount,
                    'platform_fee' => 0, // Set by admin later
                    'net_amount' => $order->escrow_amount,
                    'status' => 'pending',
                ]);

                $createdCount++;
            } catch (\Exception $e) {
                $errors[] = "Order {$order->order_code}: " . $e->getMessage();
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Created $createdCount settlements",
            'data' => [
                'created_count' => $createdCount,
                'errors' => $errors
            ]
        ]);
    }
}
