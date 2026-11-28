<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SellerBalance;
use App\Models\TransactionHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction;

class PaymentController extends Controller
{
    public function __construct()
    {
        // Initialize Midtrans configuration
        Config::$serverKey = config('midtrans.server_key');
        Config::$clientKey = config('midtrans.client_key');
        Config::$isSanitized = config('midtrans.sanitizer', true);
        Config::$isProduction = config('midtrans.is_production', false);
    }

    /**
     * Create Midtrans payment token (Snap)
     */
    public function createTransaction(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $order = Order::findOrFail($request->order_id);

        if ($request->user()->id !== $order->buyer_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        try {
            // Check if payment already exists
            $existingPayment = Payment::where('order_id', $order->id)
                ->whereIn('transaction_status', ['pending', 'capture', 'settlement'])
                ->first();

            if ($existingPayment) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Payment already exists for this order'
                ], 422);
            }

            // Generate unique order ID for Midtrans
            $midtransOrderId = 'ORDER-' . $order->id . '-' . time();

            // Prepare transaction details
            $transactionDetails = [
                'order_id' => $midtransOrderId,
                'gross_amount' => (int) $order->total_price,
            ];

            // Prepare customer details
            $customerDetails = [
                'first_name' => $order->buyer->name ?? 'Buyer',
                'email' => $order->buyer->email ?? 'buyer@example.com',
                'phone' => $order->buyer->phone ?? '',
            ];

            // Prepare item details
            $itemDetails = [];
            if ($order->orderItems && $order->orderItems->count() > 0) {
                foreach ($order->orderItems as $item) {
                    $itemDetails[] = [
                        'id' => $item->service_id,
                        'price' => (int) $item->price,
                        'quantity' => $item->quantity,
                        'name' => $item->service->title ?? 'Service',
                    ];
                }
            } else {
                // Robust fallback if no order items are present in DB
                $itemDetails[] = [
                    'id' => $order->service_id ?? 0,
                    'price' => (int) $order->total_price,
                    'quantity' => 1,
                    'name' => $order->service->title ?? 'Service',
                ];
            }

            // Get Snap Token
            $snapToken = Snap::getSnapToken([
                'transaction_details' => $transactionDetails,
                'customer_details' => $customerDetails,
                'item_details' => $itemDetails,
            ]);

            // Save payment record with pending status
            $payment = Payment::create([
                'order_id' => $order->id,
                'midtrans_order_id' => $midtransOrderId,
                'gross_amount' => $order->total_price,
                'transaction_status' => 'pending',
                'escrow_status' => 'pending',
            ]);

            return response()->json([
                'status' => 'success',
                'data' => [
                    'payment_id' => $payment->id,
                    'snap_token' => $snapToken,
                    'midtrans_order_id' => $midtransOrderId,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create transaction: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Handle Midtrans webhook notification
     */
    public function handleNotification(Request $request)
    {
        try {
            // Midtrans typically sends transaction data directly in the webhook payload.
            // Using Transaction::getStatus($request->order_id) can break when the given id is not supported.
            $rawPayload = $request->all();

            $order_id = $rawPayload['order_id'] ?? null;
            $transaction_id = $rawPayload['transaction_id'] ?? null;
            $transaction_status = $rawPayload['transaction_status'] ?? null;
            $fraud_status = $rawPayload['fraud_status'] ?? null;
            $status_code = $rawPayload['status_code'] ?? null;
            $gross_amount = $rawPayload['gross_amount'] ?? null;

            // ----- Signature verification (security) -----
            // Midtrans sends the signature_key in the notification BODY (not header).
            // Expected signature = sha512(order_id + status_code + gross_amount + ServerKey).
            // This prevents forged webhooks from triggering escrow/balance changes without a real transaction.
            $signatureKey = $rawPayload['signature_key'] ?? null;
            $serverKey = config('midtrans.server_key');

            if ($order_id && $status_code && $gross_amount !== null && $signatureKey) {
                $expectedSignature = hash('sha512', $order_id . $status_code . $gross_amount . $serverKey);
                if (!hash_equals($expectedSignature, $signatureKey)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Invalid signature',
                    ], 403);
                }
            } else {
                // Missing required fields for signature check → reject rather than process blindly.
                return response()->json([
                    'status' => 'error',
                    'message' => 'Missing signature verification data',
                ], 403);
            }

            // Fallback: if some fields are missing, try to fetch status using transaction_id.
            // (Only when transaction_id exists.)
            if (($transaction_status === null || $order_id === null) && $transaction_id) {
                $notification = Transaction::getStatus($transaction_id);
                $order_id = $notification->order_id ?? $order_id;
                $transaction_id = $notification->transaction_id ?? $transaction_id;
                $transaction_status = $notification->transaction_status ?? $transaction_status;
                $fraud_status = $notification->fraud_status ?? $fraud_status;
                $rawPayload = array_merge($rawPayload, (array) $notification);
            }

            if (!$order_id || !$transaction_id || !$transaction_status) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid webhook payload',
                    'debug' => [
                        'order_id' => $order_id,
                        'transaction_id' => $transaction_id,
                        'transaction_status' => $transaction_status,
                    ],
                ], 422);
            }



            // Extract Laravel order ID from Midtrans order ID
            preg_match('/ORDER-(\d+)-/', $order_id, $matches);
            $laravel_order_id = $matches[1] ?? null;

            if (!$laravel_order_id) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid order ID format'
                ], 422);
            }

            $order = Order::find($laravel_order_id);
            if (!$order) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Order not found'
                ], 404);
            }

            $payment = Payment::where('midtrans_order_id', $order_id)->first();
            if (!$payment) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Payment not found'
                ], 404);
            }

            // Idempotency webhook:
            // - Jika transaction_id sudah tersimpan dan sudah diproses pada state yang sama, skip perubahan proses.
            $alreadyHandled = $payment->transaction_id === $transaction_id
                && $payment->transaction_status === $transaction_status;

            // Simpan payload mentah selalu (idempotent: overwrite sama)
            $payment->payload = $rawPayload;
            $payment->transaction_id = $transaction_id;

            if ($alreadyHandled) {
                // update field status ringan bila diperlukan, tapi hindari double-process balance/order
                $payment->save();
                return response()->json([
                    'status' => 'success',
                    'message' => 'Notification received (idempotent)'
                ]);
            }

            // Handle transaction status (hanya saat belum ditangani)
            $this->applyTransactionStatus($order, $payment, $transaction_status, $fraud_status);

            $payment->save();
            $order->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Notification received'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to handle notification: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Applies a Midtrans transaction_status to the Payment/Order records.
     * Shared by the webhook handler and the manual sync-status endpoint so both
     * paths always agree on what a given Midtrans status means for our data —
     * only this method (fed by real Midtrans data) is allowed to move an order
     * into 'paid'/escrow 'held'; nothing client-side may do so directly.
     */
    private function applyTransactionStatus(Order $order, Payment $payment, string $transactionStatus, ?string $fraudStatus): void
    {
        if ($transactionStatus === 'capture') {
            if ($fraudStatus === 'challenge') {
                $payment->transaction_status = 'challenge';
                $payment->escrow_status = 'pending';
            } elseif ($fraudStatus === 'accept') {
                $payment->transaction_status = 'capture';
                $payment->escrow_status = 'held';
                $payment->payment_time = now();
                $this->processPaymentHeld($order, $payment);
            }
        } elseif ($transactionStatus === 'settlement') {
            $payment->transaction_status = 'settlement';
            $payment->escrow_status = 'held';
            $payment->payment_time = now();
            $this->processPaymentHeld($order, $payment);
        } elseif ($transactionStatus === 'pending') {
            $payment->transaction_status = 'pending';
            $payment->escrow_status = 'pending';
        } elseif (in_array($transactionStatus, ['deny', 'cancel', 'expire'])) {
            $payment->transaction_status = $transactionStatus;
            $payment->escrow_status = 'failed';

            // Guard: only revert the order if escrow was never actually held/released.
            // Prevents a stray/late notification from clobbering a legitimately completed order.
            if (!in_array($order->escrow_status, ['held', 'released'])) {
                $order->payment_status = 'failed';
                $order->status = 'cancelled';
            }
        } elseif ($transactionStatus === 'refund') {
            $payment->transaction_status = 'refund';
            $payment->escrow_status = 'refunded';
            $this->processPaymentRefund($order, $payment);
        }
    }

    /**
     * Manually reconcile an order's payment with Midtrans's real transaction status.
     * This exists because the Snap.js onSuccess/onPending callbacks only reflect what
     * happened in the browser popup, not a verified payment — and the webhook (the
     * real source of truth) cannot reach a local/unreachable server. The frontend calls
     * this right after Snap closes so the order state always reflects Midtrans's actual
     * record, not just what the client-side dialog reported.
     */
    public function syncStatus(Request $request, $orderId)
    {
        $order = Order::with('payment')->findOrFail($orderId);

        if ($request->user()->id !== $order->buyer_id && $request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $payment = $order->payment;
        if (!$payment || !$payment->midtrans_order_id) {
            return response()->json(['status' => 'error', 'message' => 'No payment record found for this order.'], 404);
        }

        try {
            $result = Transaction::status($payment->midtrans_order_id);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to check payment status with Midtrans: ' . $e->getMessage(),
            ], 502);
        }

        $transactionStatus = $result->transaction_status ?? null;
        $fraudStatus = $result->fraud_status ?? null;
        $transactionId = $result->transaction_id ?? null;

        if (!$transactionStatus) {
            return response()->json(['status' => 'error', 'message' => 'Midtrans returned no transaction status.'], 502);
        }

        $alreadyHandled = $payment->transaction_id === $transactionId
            && $payment->transaction_status === $transactionStatus;

        if (!$alreadyHandled) {
            $payment->transaction_id = $transactionId;
            $payment->payload = (array) $result;
            $this->applyTransactionStatus($order, $payment, $transactionStatus, $fraudStatus);
            $payment->save();
            $order->save();
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'order' => $order->fresh(),
                'payment' => $payment->fresh(),
            ],
        ]);
    }

    /**
     * Process payment when held in escrow
     */
    private function processPaymentHeld(Order $order, Payment $payment)
    {
        if ($order->payment_status === 'paid') {
            return; // Already processed
        }

        $order->payment_status = 'paid';
        $order->status = $order->status === 'pending' ? 'paid' : $order->status;
        $order->escrow_status = 'held';
        $order->escrow_amount = $payment->gross_amount;
        $order->save();

        // Update seller balance
        $sellerBalance = SellerBalance::firstOrCreate(
            ['user_id' => $order->seller_id],
            ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
        );

        $balanceBefore = $sellerBalance->pending_balance;
        $sellerBalance->pending_balance += $payment->gross_amount;
        $sellerBalance->total_balance += $payment->gross_amount;
        $sellerBalance->save();

        // Create transaction history
        TransactionHistory::create([
            'user_id' => $order->seller_id,
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'type' => 'escrow_deposit',
            'amount' => $payment->gross_amount,
            'balance_before' => $balanceBefore,
            'balance_after' => $sellerBalance->pending_balance,
            'note' => "Midtrans payment held in escrow for order {$order->order_code}.",
        ]);

        // Create notification
        Notification::create([
            'user_id' => $order->seller_id,
            'type' => 'payment_received',
            'title' => 'Payment Received',
            'message' => "Payment for order #{$order->order_code} has been received and is now held in escrow.",
        ]);
    }

    /**
     * Process payment when refunded
     */
    private function processPaymentRefund(Order $order, Payment $payment)
    {
        $order->payment_status = 'refunded';
        $order->escrow_status = 'refunded';
        $order->save();

        // Reverse seller balance if it was added
        if ($payment->escrow_status === 'held') {
            $sellerBalance = SellerBalance::where('user_id', $order->seller_id)->first();
            if ($sellerBalance) {
                $balanceBefore = $sellerBalance->pending_balance;
                $sellerBalance->pending_balance -= $payment->gross_amount;
                $sellerBalance->total_balance -= $payment->gross_amount;
                $sellerBalance->save();

                TransactionHistory::create([
                    'user_id' => $order->seller_id,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'type' => 'refund',
                    'amount' => -$payment->gross_amount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $sellerBalance->pending_balance,
                    'note' => "Refund processed for order {$order->order_code}.",
                ]);
            }
        }

        // Create notification
        Notification::create([
            'user_id' => $order->buyer_id,
            'type' => 'payment_refund',
            'title' => 'Payment Refunded',
            'message' => "Payment for order #{$order->order_code} has been refunded.",
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
            'midtrans_order_id' => 'nullable|string',
            'payment_type' => 'required|string',
            'transaction_id' => 'required|string',
            'gross_amount' => 'required|numeric|min:0',
            'transaction_status' => 'required|in:pending,capture,settlement,deny,cancel,expire,refund',
            'payment_time' => 'nullable|date',
            'payload' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $order = Order::findOrFail($request->order_id);

        // Endpoint ini mencatat pembayaran secara manual tanpa verifikasi ke Midtrans,
        // sehingga hanya boleh dipakai Admin. Buyer mendapatkan status pembayaran melalui
        // webhook Midtrans atau melalui /payments/{order}/sync-status.
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $escrowStatus = 'pending';
        if (in_array($request->transaction_status, ['capture', 'settlement'])) {
            $escrowStatus = 'held';
        } elseif ($request->transaction_status === 'refund') {
            $escrowStatus = 'refunded';
        }

        $payment = Payment::create([
            'order_id' => $order->id,
            'midtrans_order_id' => $request->midtrans_order_id,
            'payment_type' => $request->payment_type,
            'transaction_id' => $request->transaction_id,
            'gross_amount' => $request->gross_amount,
            'transaction_status' => $request->transaction_status,
            'escrow_status' => $escrowStatus,
            'payment_time' => $request->payment_time,
            'payload' => $request->payload,
        ]);

        if ($escrowStatus === 'held') {
            $order->payment_status = 'paid';
            // Ubah status order ke `paid` jika sebelumnya masih pending.
            // Ini memastikan buyer melihat timeline/pembayaran berhasil dan bisa lanjut konfirmasi.
            if ($order->status === 'pending') {
                $order->status = 'paid';
            }

            $order->escrow_status = 'held';
            $order->escrow_amount = $request->gross_amount;

            $sellerBalance = SellerBalance::firstOrCreate(
                ['user_id' => $order->seller_id],
                ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
            );

            $balanceBefore = $sellerBalance->pending_balance;
            $sellerBalance->pending_balance += $request->gross_amount;
            $sellerBalance->total_balance += $request->gross_amount;
            $sellerBalance->save();

            TransactionHistory::create([
                'user_id' => $order->seller_id,
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'type' => 'escrow_deposit',
                'amount' => $request->gross_amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $sellerBalance->pending_balance,
                'note' => "Midtrans payment held in escrow for order {$order->order_code}.",
            ]);
        }

        if ($escrowStatus === 'refunded') {
            $order->payment_status = 'refunded';
            $order->escrow_status = 'refunded';
        }

        $order->save();

        Notification::create([
            'user_id' => $order->seller_id,
            'type' => 'payment_received',
            'title' => 'Payment Received',
            'message' => "Payment for order #{$order->order_code} has been received and is now held in escrow.",
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $payment,
        ]);
    }

    public function show(Request $request, $orderId)
    {
        $order = Order::with('payment')->findOrFail($orderId);

        if ($request->user()->id !== $order->buyer_id && $request->user()->id !== $order->seller_id && $request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $order->payment,
        ]);
    }

    public function releaseEscrow(Request $request, $orderId)
    {
        // Use DB transaction with lock to prevent double-release race condition
        $result = DB::transaction(function () use ($request, $orderId) {
            // Lock the order row from concurrent access
            $order = Order::lockForUpdate()->with('payment')->findOrFail($orderId);

            if ($request->user()->role !== 'admin' && $request->user()->id !== $order->buyer_id) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Strict guard: escrow must be in 'held' state. Removed OR condition with status='paid'
            // to prevent double-release when state is inconsistent.
            if ($order->escrow_status !== 'held') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Escrow can only be released from held status.'
                ], 422);
            }

            // A buyer may only release payment once the seller has actually delivered
            // something — otherwise there's nothing to have approved. Admin can still
            // override this for support cases.
            if ($request->user()->role !== 'admin' && $order->work_stage !== 'delivered') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Pembayaran hanya dapat dirilis setelah Seller mengirim hasil pekerjaan.'
                ], 422);
            }

            $payment = $order->payment;
            $amount = $order->escrow_amount ?: ($payment?->gross_amount ?? 0);

            $balance = SellerBalance::firstOrCreate(
                ['user_id' => $order->seller_id],
                ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
            );

            $balanceBefore = $balance->available_balance;
            $balance->pending_balance -= $amount;
            $balance->available_balance += $amount;
            $balance->save();

            TransactionHistory::create([
                'user_id' => $order->seller_id,
                'order_id' => $order->id,
                'payment_id' => $payment?->id,
                'type' => 'escrow_release',
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balance->available_balance,
                'note' => "Escrow released to seller for order {$order->order_code}.",
            ]);

            if ($payment) {
                $payment->escrow_status = 'released';
                $payment->escrow_released_at = now();
                $payment->save();
            }

            $order->escrow_status = 'released';
            $order->escrow_released_at = now();
            $order->status = 'completed';
            $order->save();

            Notification::create([
                'user_id' => $order->seller_id,
                'type' => 'escrow_released',
                'title' => 'Escrow Released',
                'message' => "Escrow has been released for order #{$order->order_code}.",
            ]);

            return response()->json([
                'status' => 'success',
                'data' => $order,
            ]);
        });

        return $result;
    }
}
