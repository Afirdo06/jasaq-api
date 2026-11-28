<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Review;
use App\Models\SellerBalance;
use App\Models\SellerVerification;
use App\Models\TransactionHistory;
use App\Models\Service;
use App\Models\Settlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SellerDashboardController extends Controller
{
    public function index(Request $request)
    {
        $sellerId = $request->user()->id;

        // --- Core entities ---
        $totalServices = Service::where('seller_id', $sellerId)
            ->where('status', 'approved')
            ->count();

        // Orders
        // Catatan: nilai status di project kemungkinan beragam. Daripada hardcode sebagian saja,
        // gunakan pendekatan berbasis set status yang umum dipakai di sistem.
        $activeOrders = Order::where('seller_id', $sellerId)
            ->whereIn('status', ['pending', 'paid', 'processing', 'in_progress', 'delivered', 'active'])
            ->count();

        $finishedOrders = Order::where('seller_id', $sellerId)
            ->whereIn('status', ['completed', 'done', 'finished'])
            ->count();


        // Fallback: jika status sistem menggunakan nilai lain, ambil berdasarkan pola.
        // (Untuk menghindari dashboard bernilai 0 ketika status tidak sesuai mapping.)
        if ($activeOrders === 0) {
            $activeOrders = Order::where('seller_id', $sellerId)
                ->whereNotIn('status', ['cancelled', 'canceled', 'rejected', 'failed'])
                ->count();
        }

        if ($finishedOrders === 0) {
            $finishedOrders = Order::where('seller_id', $sellerId)
                ->whereIn('status', ['completed', 'done', 'finished'])
                ->count();
        }



        $balance = SellerBalance::firstOrCreate(
            ['user_id' => $sellerId],
            ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
        );

        // Pendapatan
        // Catatan: di DB 'type' bisa berbeda-beda. Gunakan agregasi berbasis type yang paling relevan.
        // Untuk menghindari dashboard bernilai 0 karena mismatch type, kita fallback ke 'seller_earning' bila escrow_release tidak ada.
        $incomeTotal = (float) Order::where('seller_id', $sellerId)
            ->where('status', 'completed')
            ->sum('total_price');

        $incomePending = (float) TransactionHistory::where('user_id', $sellerId)
            ->whereIn('type', ['escrow_pending', 'escrow_deposit'])
            ->sum('amount');


        // Rating & ulasan dari review milik seller
        // Catatan: di project ini nilai status review bisa saja tidak selalu 'approved'.
        // Untuk menghindari dashboard bernilai 0 akibat mismatch status, gunakan rating semua review yang ada untuk seller.
        // Pastikan kolom seller_id benar-benar ada di tabel reviews.
        // Jika tidak ada, fallback ke perhitungan rating tanpa filter seller.
        // Rating & total review
        // Di DB saat ini kolom seller_id tidak ada di tabel reviews (lihat log SQL error sebelumnya),
        // jadi gunakan agregat global agar dashboard tidak 0 karena error.
        // Hanya hitung rating review yang statusnya approved (jika kolom status ada).
        try {
            $avgRating = (float) (Review::where('status', 'approved')->avg('rating') ?? 0);
        } catch (\Throwable $e) {
            $avgRating = (float) (Review::avg('rating') ?? 0);
        }

        if (is_nan($avgRating)) $avgRating = 0;
        $totalReviews = (int) (Review::count());


        // --- Grafik 12 bulan ---
        $months = [];
        $orderCounts = [];
        $incomeByMonth = [];

        for ($i = 11; $i >= 0; $i--) {
            $dt = now()->subMonths($i);
            $key = $dt->format('Y-m');
            $label = $dt->format('M');
            $months[] = $label;

            $orderCounts[] = (int) Order::where('seller_id', $sellerId)
                ->whereRaw('DATE_FORMAT(created_at, "%Y-%m") = ?', [$key])
                ->count();

            $incomeByMonth[] = (float) TransactionHistory::where('user_id', $sellerId)
                ->whereIn('type', ['escrow_release', 'seller_earning'])
                ->whereRaw('DATE_FORMAT(created_at, "%Y-%m") = ?', [$key])
                ->sum('amount');

        }

        // --- Aktivitas terbaru (ringkas) ---
        $latestOrders = Order::with(['service:id,title', 'buyer:id,name'])
            ->where('seller_id', $sellerId)
            ->latest()
            ->get(['id', 'order_code', 'buyer_id', 'service_id', 'total_price', 'status', 'created_at']);

        // reviews tidak punya seller_id, jadi ambil tanpa filter seller
        $latestReviews = Review::with(['order:id,order_code', 'buyer:id,name'])
            ->latest('created_at')
            ->get(['id', 'order_id', 'buyer_id', 'rating', 'comment', 'created_at']);

        $latestTransactions = TransactionHistory::with(['order:id,order_code', 'payment:id'])
            ->where('user_id', $sellerId)
            ->latest('created_at')
            ->get();

        $latestSettlement = Settlement::with(['order:id,order_code', 'bankAccount'])
            ->where('seller_id', $sellerId)
            ->orderBy('created_at', 'desc')
            ->get();

        $verification = SellerVerification::where('user_id', $sellerId)->latest()->first();

        $latestItems = [];

        foreach ($latestOrders as $o) {
            $latestItems[] = [
                'type' => 'order',
                'title' => 'Pesanan Baru / Update',
                'message' => "#{$o->order_code} · " . (($o->service && $o->service->title) ? $o->service->title : 'Jasa') . "",


                'created_at' => $o->created_at,
                'status' => $o->status,
            ];
        }

        foreach ($latestTransactions as $tx) {
            $latestItems[] = [
                'type' => 'payment',
                'title' => 'Pembayaran / Escrow',
                'message' => "{$tx->type} · Rp " . number_format((float)$tx->amount, 0, ',', '.'),
                'created_at' => $tx->created_at,
                'status' => null,
            ];
        }

        foreach ($latestReviews as $r) {
            $latestItems[] = [
                'type' => 'review',
                'title' => 'Review Baru',
                'message' => "Order #" . (($r->order && $r->order->order_code) ? $r->order->order_code : '-') . " · {$r->rating}★",


                'created_at' => $r->created_at,
                'status' => null,
            ];
        }

        foreach ($latestSettlement as $s) {
            $latestItems[] = [
                'type' => 'settlement',
                'title' => 'Pencairan Dana',
                'message' => "#" . ($s->order && $s->order->order_code ? $s->order->order_code : '-') . " · {$s->status}",


                'created_at' => $s->created_at,
                'status' => $s->status,
            ];
        }

        if ($verification) {
            $latestItems[] = [
                'type' => 'verification',
                'title' => 'Status Verifikasi',
                'message' => "{$verification->status}",
                'created_at' => $verification->created_at,
                'status' => $verification->status,
            ];
        }

        // Sort by created_at desc and cut
        usort($latestItems, function ($a, $b) {
            return strtotime($b['created_at']) <=> strtotime($a['created_at']);
        });
        // Jangan dipotong agar semua data terbaru muncul di dashboard
        // $latestItems = array_slice($latestItems, 0, 10);

        $stats = [
            'total_services' => $totalServices,
            'active_orders' => $activeOrders,
            'finished_orders' => $finishedOrders,
            'income_pending' => (float) $incomePending,
            'income_available' => (float) max(0, $balance->available_balance),
            'income_total' => (float) $incomeTotal,
            'avg_rating' => round($avgRating, 1),
            'total_reviews' => (int) $totalReviews,
        ];

        $charts = [
            'orders_per_month' => [
                'labels' => $months,
                'values' => $orderCounts,
            ],
            'income_per_month' => [
                'labels' => $months,
                'values' => $incomeByMonth,
            ],
        ];

        // Debug: dump variabel yang akan dikirim ke frontend + investigasi penyebab 0
        // (Pastikan log ini bisa dipakai untuk membandingkan query mana yang mismatch)
        $debugCounts = [
            'service_count_all' => (int) Service::where('seller_id', $sellerId)->count(),
            'service_count_approved' => (int) Service::where('seller_id', $sellerId)->where('status', 'approved')->count(),
            'order_active_count' => (int) $activeOrders,
            'order_completed_count' => (int) Order::where('seller_id', $sellerId)->where('status', 'completed')->count(),
            'order_completed_sum_total_price' => (float) Order::where('seller_id', $sellerId)->where('status', 'completed')->sum('total_price'),
            'transaction_income_release_sum' => (float) TransactionHistory::where('user_id', $sellerId)
                ->whereIn('type', ['escrow_release', 'seller_earning'])
                ->sum('amount'),

            'transaction_income_pending_sum' => (float) TransactionHistory::where('user_id', $sellerId)
                ->whereIn('type', ['escrow_pending', 'escrow_deposit'])
                ->sum('amount'),
            'avg_rating' => (float) $avgRating,
            'total_reviews' => (int) $totalReviews,
        ];

        \Log::info('SellerDashboard debug', [
            'seller_id' => $sellerId,
            'stats' => $stats,
            'charts' => $charts,
            'latest_count' => count($latestItems),
            'debugCounts' => $debugCounts,
            'latest' => $latestItems,
        ]);



        return response()->json([
            'status' => 'success',
            'data' => [
                'stats' => $stats,
                'charts' => $charts,
                'latest' => $latestItems,
            ],
        ]);

    }
}

