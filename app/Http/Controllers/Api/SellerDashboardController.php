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
        $activeOrders = Order::where('seller_id', $sellerId)
            ->whereIn('status', ['pending', 'paid', 'processing', 'in_progress', 'delivered', 'active'])
            ->count();

        $finishedOrders = Order::where('seller_id', $sellerId)
            ->whereIn('status', ['completed', 'done', 'finished'])
            ->count();

        $balance = SellerBalance::firstOrCreate(
            ['user_id' => $sellerId],
            ['total_balance' => 0, 'pending_balance' => 0, 'available_balance' => 0, 'withheld_balance' => 0]
        );

        // Pendapatan
        $incomeTotal = (float) Order::where('seller_id', $sellerId)
            ->where('status', 'completed')
            ->sum('total_price');

        $incomePending = (float) TransactionHistory::where('user_id', $sellerId)
            ->whereIn('type', ['escrow_pending', 'escrow_deposit'])
            ->sum('amount');


        // Tabel reviews tidak punya seller_id, jadi ulasan disaring lewat jasanya.
        // withTrashed: ulasan atas jasa yang sudah dihapus tetap milik penjual ini.
        $sellerReviews = Review::whereHas('service', fn ($q) => $q->withTrashed()->where('seller_id', $sellerId));

        $reviewSummary = (clone $sellerReviews)
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')
            ->first();
        $avgRating = (float) ($reviewSummary->average ?? 0);
        $totalReviews = (int) $reviewSummary->total;

        // --- Grafik 12 bulan ---
        // Satu query per grafik lalu dikelompokkan di PHP, bukan satu query per bulan.
        $start = now()->startOfMonth()->subMonths(11);
        $monthStarts = collect(range(0, 11))->map(fn ($i) => $start->copy()->addMonths($i));

        $ordersPerMonth = Order::where('seller_id', $sellerId)
            ->where('created_at', '>=', $start)
            ->get(['created_at'])
            ->countBy(fn ($order) => $order->created_at->format('Y-m'));

        $incomePerMonth = TransactionHistory::where('user_id', $sellerId)
            ->whereIn('type', ['escrow_release', 'seller_earning'])
            ->where('created_at', '>=', $start)
            ->get(['amount', 'created_at'])
            ->groupBy(fn ($tx) => $tx->created_at->format('Y-m'))
            ->map->sum('amount');

        $months = $monthStarts->map->format('M')->all();
        $orderCounts = $monthStarts->map(fn ($m) => (int) $ordersPerMonth->get($m->format('Y-m'), 0))->all();
        $incomeByMonth = $monthStarts->map(fn ($m) => (float) $incomePerMonth->get($m->format('Y-m'), 0))->all();

        // --- Aktivitas terbaru (ringkas) ---
        $latestOrders = Order::with(['service:id,title', 'buyer:id,name'])
            ->where('seller_id', $sellerId)
            ->latest()
            ->get(['id', 'order_code', 'buyer_id', 'service_id', 'total_price', 'status', 'created_at']);

        $latestReviews = (clone $sellerReviews)
            ->with(['order:id,order_code'])
            ->latest('created_at')
            ->get(['id', 'order_id', 'service_id', 'rating', 'created_at']);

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

