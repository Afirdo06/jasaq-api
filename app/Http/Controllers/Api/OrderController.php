<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Chat;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Service;
use App\Models\SellerBalance;
use App\Models\TransactionHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if ($user->role === 'seller') {
            $orders = Order::with(['buyer', 'service'])->where('seller_id', $user->id)->latest()->get();
        } else if ($user->role === 'admin') {
            $orders = Order::with(['buyer', 'seller', 'service'])->latest()->get();
        } else {
            $orders = Order::with(['seller', 'service'])->where('buyer_id', $user->id)->latest()->get();
        }

        return response()->json([
            'status' => 'success',
            'data' => $orders
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'service_id' => 'required|exists:services,id',
            'notes' => 'nullable|string',
            'price' => 'nullable|numeric|min:0',
            'revision_limit' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $service = Service::findOrFail($request->service_id);

        // Hanya jasa yang sudah lolos moderasi Admin yang boleh dipesan. Tanpa ini,
        // jasa berstatus pending/rejected masih bisa dipesan lewat permintaan langsung
        // meskipun tidak pernah tampil di katalog publik.
        if ($service->status !== 'approved') {
            return response()->json([
                'status' => 'error',
                'message' => 'Jasa ini belum tersedia untuk dipesan.',
            ], 422);
        }

        // Harga dan batas revisi selalu diambil dari jasa, kecuali memang berasal dari
        // Custom Offer yang sudah disetujui pada percakapan antara Buyer ini dan Seller
        // pemilik jasa. Tanpa pemeriksaan ini, nilai `price` dari klien dipakai apa adanya
        // dan jumlah yang ditagihkan ke Midtrans bisa jauh di bawah harga jasa.
        $totalPrice = $service->price;
        $revisionLimit = $service->revision_limit;

        if ($request->filled('price') && abs((float) $request->price - (float) $service->price) >= 0.01) {
            $offer = $this->findAcceptedOffer(
                $request->user()->id,
                $service->seller_id,
                (float) $request->price
            );

            if (! $offer) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Harga pesanan tidak sesuai dengan harga jasa maupun penawaran yang telah disetujui.',
                ], 422);
            }

            // Nilai diambil dari penawaran yang tersimpan, bukan dari isi permintaan.
            $totalPrice = (float) $offer['price'];
            if (isset($offer['revisions']) && $offer['revisions'] !== null) {
                $revisionLimit = (int) $offer['revisions'];
            }
        }

        $order = Order::create([
            'order_code' => 'JQ' . strtoupper(uniqid()),
            'buyer_id' => $request->user()->id,
            'seller_id' => $service->seller_id,
            'service_id' => $service->id,
            'total_price' => $totalPrice,
            'status' => 'pending',
            'payment_status' => 'pending',
            'notes' => $request->notes,
            'revision_limit' => $revisionLimit,
        ]);

        // Create OrderItem to ensure payment gateway processes correctly
        \App\Models\OrderItem::create([
            'order_id' => $order->id,
            'service_id' => $service->id,
            'quantity' => 1,
            'price' => $order->total_price,
            'subtotal' => $order->total_price,
            'notes' => $request->notes,
        ]);

        Notification::create([
            'user_id' => $service->seller_id,
            'type' => 'order_created',
            'title' => 'New Order Received',
            'message' => "You have a new order for '{$service->title}' from {$request->user()->name}.",
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $order
        ]);
    }

    /**
     * Cari Custom Offer berstatus `accepted` pada percakapan antara kedua pihak yang
     * nilainya sama dengan harga yang diminta. Arah percakapan tidak dipastikan karena
     * pembuat percakapan selalu disimpan sebagai `buyer_id`, sehingga pasangan
     * buyer/seller diperiksa pada kedua arah.
     */
    private function findAcceptedOffer(int $userId, int $sellerId, float $price): ?array
    {
        $chatIds = Chat::where(function ($q) use ($userId, $sellerId) {
                $q->where('buyer_id', $userId)->where('seller_id', $sellerId);
            })
            ->orWhere(function ($q) use ($userId, $sellerId) {
                $q->where('buyer_id', $sellerId)->where('seller_id', $userId);
            })
            ->pluck('id');

        if ($chatIds->isEmpty()) {
            return null;
        }

        $offers = Message::whereIn('chat_id', $chatIds)
            ->where('type', 'offer')
            ->orderByDesc('id')
            ->get();

        foreach ($offers as $offer) {
            $data = $offer->offer_data ?? [];

            if (($data['status'] ?? null) !== 'accepted') {
                continue;
            }
            if (! isset($data['price'])) {
                continue;
            }
            if (abs((float) $data['price'] - $price) < 0.01) {
                return $data;
            }
        }

        return null;
    }

    public function updateStatus(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $user = $request->user();

        // Check authorization
        if ($user->id !== $order->buyer_id && $user->id !== $order->seller_id && $user->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:pending,paid,completed,cancelled',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        // 'paid' and 'completed' must only ever be set by verified payment/escrow flows
        // (Midtrans webhook or sync-status, and releaseEscrow/confirmDelivery respectively) —
        // never directly by a buyer/seller request, or anyone could mark their own order paid
        // without actually paying.
        if ($user->role !== 'admin' && in_array($request->status, ['paid', 'completed'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Status ini hanya dapat diperbarui melalui proses pembayaran/konfirmasi resmi.'
            ], 403);
        }

        $order->status = $request->status;
        $order->save();

        // Notify other party
        $recipientId = ($user->id === $order->buyer_id) ? $order->seller_id : $order->buyer_id;
        Notification::create([
            'user_id' => $recipientId,
            'type' => 'order_status_updated',
            'title' => 'Order Status Updated',
            'message' => "Order #{$order->id} status has been updated to {$request->status}.",
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $order
        ]);
    }

    /**
     * Seller submits (or resubmits, after a revision request) the finished work.
     */
    /**
     * Seller menandai pesanan mulai dikerjakan (work_stage: not_started -> in_progress).
     * Tahap ini membuat Buyer dapat membedakan pesanan yang belum disentuh dari yang
     * sedang berjalan, bukan hanya menunggu sampai hasil dikirim.
     */
    public function startWork(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $user = $request->user();

        if ($order->seller_id !== $user->id) {
            return response()->json(['status' => 'error', 'message' => 'Hanya seller pemilik order yang dapat memulai pengerjaan.'], 403);
        }

        // Pengerjaan hanya boleh dimulai setelah dana Buyer benar-benar tertahan di escrow.
        if ($order->status !== 'paid' || $order->escrow_status !== 'held') {
            return response()->json(['status' => 'error', 'message' => 'Pengerjaan baru dapat dimulai setelah pembayaran Buyer diterima dan dana tertahan di escrow.'], 422);
        }

        if ($order->work_stage !== 'not_started') {
            return response()->json(['status' => 'error', 'message' => 'Pesanan ini sudah dalam pengerjaan atau sudah dikirim.'], 409);
        }

        $order->update([
            'work_stage' => 'in_progress',
            'started_at' => now(),
        ]);

        Notification::create([
            'user_id' => $order->buyer_id,
            'type'    => 'order_started',
            'title'   => 'Pengerjaan Dimulai',
            'message' => "Seller telah mulai mengerjakan pesanan #{$order->order_code}. Anda dapat memantau perkembangannya pada halaman detail pesanan.",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Pesanan ditandai sedang dikerjakan.',
            'data'    => $order->fresh(),
        ]);
    }

    public function deliver(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $user = $request->user();

        if ($order->seller_id !== $user->id) {
            return response()->json(['status' => 'error', 'message' => 'Hanya seller pemilik order yang dapat mengirim hasil pekerjaan.'], 403);
        }

        if ($order->status !== 'paid') {
            return response()->json(['status' => 'error', 'message' => 'Order harus berstatus dibayar sebelum hasil pekerjaan dapat dikirim.'], 422);
        }

        if ($order->work_stage === 'delivered') {
            return response()->json(['status' => 'error', 'message' => 'Hasil pekerjaan sudah dikirim, menunggu tinjauan Buyer.'], 409);
        }

        $validator = Validator::make($request->all(), [
            'note' => 'required|string',
            'file_url' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'message' => $validator->errors()], 422);
        }

        $isRedelivery = $order->work_stage === 'revision_requested';

        $order->update([
            'work_stage' => 'delivered',
            'delivery_note' => $request->note,
            'delivery_file' => $request->file_url,
            'delivered_at' => now(),
            // Bila Seller langsung mengirim tanpa menandai mulai, tahap "dikerjakan"
            // tetap dicatat agar linimasa Buyer tidak bolong.
            'started_at' => $order->started_at ?? now(),
        ]);

        Notification::create([
            'user_id' => $order->buyer_id,
            'type' => 'order_delivered',
            'title' => $isRedelivery ? 'Hasil Revisi Dikirim' : 'Hasil Pekerjaan Dikirim',
            'message' => "Seller telah mengirim" . ($isRedelivery ? ' hasil revisi' : ' hasil pekerjaan') . " untuk order #{$order->order_code}. Silakan tinjau.",
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Hasil pekerjaan berhasil dikirim.',
            'data' => $order->fresh(['buyer', 'seller', 'service']),
        ]);
    }

    /**
     * Buyer requests a revision on the most recently delivered work.
     * Enforces the order's revision_limit (negotiated via the Custom Offer, or the
     * service's default) — null limit means unlimited revisions.
     */
    public function requestRevision(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $user = $request->user();

        if ($order->buyer_id !== $user->id) {
            return response()->json(['status' => 'error', 'message' => 'Hanya buyer pemilik order yang dapat meminta revisi.'], 403);
        }

        if ($order->work_stage !== 'delivered') {
            return response()->json(['status' => 'error', 'message' => 'Revisi hanya dapat diminta setelah Seller mengirim hasil pekerjaan.'], 422);
        }

        if ($order->revision_limit !== null && $order->revision_count >= $order->revision_limit) {
            return response()->json([
                'status' => 'error',
                'message' => "Batas revisi ({$order->revision_limit}x) untuk order ini sudah tercapai.",
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'note' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'message' => $validator->errors()], 422);
        }

        $order->update([
            'work_stage' => 'revision_requested',
            'revision_note' => $request->note,
            'revision_requested_at' => now(),
            'revision_count' => $order->revision_count + 1,
        ]);

        Notification::create([
            'user_id' => $order->seller_id,
            'type' => 'revision_requested',
            'title' => 'Revisi Diminta',
            'message' => "Buyer meminta revisi untuk order #{$order->order_code}.",
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan revisi berhasil dikirim.',
            'data' => $order->fresh(['buyer', 'seller', 'service']),
        ]);
    }

    public function confirmDelivery(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $user = $request->user();

        if ($order->status !== 'completed') {
            return response()->json([
                'status' => 'error',
                'message' => 'Order must be in completed status to confirm'
            ], 400);
        }

        if ($user->id === $order->buyer_id) {
            if ($order->buyer_confirmed) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You have already confirmed this order'
                ], 400);
            }

            DB::transaction(function () use ($order, $user) {
                $freshOrder = Order::lockForUpdate()->findOrFail($order->id);

                $freshOrder->buyer_confirmed = true;
                $freshOrder->buyer_confirmed_at = now();

                // Idempotent escrow release + balance transfer
                if ($freshOrder->escrow_status === 'held') {
                    $amount = $freshOrder->escrow_amount;

                    $sellerBalance = SellerBalance::firstOrCreate(
                        ['user_id' => $freshOrder->seller_id],
                        ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
                    );

                    // lock seller balance row
                    $sellerBalance = SellerBalance::where('user_id', $freshOrder->seller_id)->lockForUpdate()->first();

                    $balanceBefore = $sellerBalance->available_balance;

                    // move pending -> available
                    $sellerBalance->pending_balance -= $amount;
                    $sellerBalance->available_balance += $amount;
                    $sellerBalance->save();

                    TransactionHistory::create([
                        'user_id' => $freshOrder->seller_id,
                        'order_id' => $freshOrder->id,
                        'payment_id' => $freshOrder->payment?->id,
                        'type' => 'escrow_release',
                        'amount' => $amount,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $sellerBalance->available_balance,
                        'note' => "Escrow released to seller for order {$freshOrder->order_code}.",
                    ]);

                    $freshOrder->escrow_status = 'released';
                    $freshOrder->escrow_released_at = now();
                }

                $freshOrder->save();

                Notification::create([
                    'user_id' => $freshOrder->seller_id,
                    'type' => 'buyer_confirmed',
                    'title' => 'Buyer Confirmed',
                    'message' => "Buyer has confirmed delivery for order #{$freshOrder->order_code}.",
                ]);
            });

            $order = Order::findOrFail($id);
        } elseif ($user->id === $order->seller_id) {
            if ($order->seller_confirmed) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You have already confirmed this order'
                ], 400);
            }

            $order->update([
                'seller_confirmed' => true,
                'seller_confirmed_at' => now()
            ]);

            // Notify buyer
            Notification::create([
                'user_id' => $order->buyer_id,
                'type' => 'seller_confirmed',
                'title' => 'Seller Confirmed',
                'message' => "Seller has confirmed delivery for order #{$order->order_code}.",
            ]);
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Delivery confirmed successfully',
            'data' => $order
        ]);
    }

    public function getConfirmationStatus(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $user = $request->user();

        if ($user->id !== $order->buyer_id && $user->id !== $order->seller_id && $user->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'order_id' => $order->id,
                'order_code' => $order->order_code,
                'buyer_confirmed' => $order->buyer_confirmed,
                'seller_confirmed' => $order->seller_confirmed,
                'buyer_confirmed_at' => $order->buyer_confirmed_at,
                'seller_confirmed_at' => $order->seller_confirmed_at,
                'both_confirmed' => $order->buyer_confirmed && $order->seller_confirmed,
                'confirmed_at' => $order->buyer_confirmed && $order->seller_confirmed ? 
                    max($order->buyer_confirmed_at, $order->seller_confirmed_at) : null
            ]
        ]);
    }
}

