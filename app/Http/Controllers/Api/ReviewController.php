<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Review;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ReviewController extends Controller
{
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string',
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

        if ($order->status !== 'completed') {
            return response()->json([
                'status' => 'error',
                'message' => 'Review can only be submitted after order completion.'
            ], 422);
        }

        // Idempotency: review hanya boleh dibuat 1x untuk setiap order (buyer)
        // (unique(order_id, buyer_id) juga sudah ada di database)
        $existingReview = Review::where('order_id', $order->id)
            ->where('buyer_id', $request->user()->id)
            ->first();

        if ($existingReview) {
            return response()->json([
                'status' => 'error',
                'message' => 'You have already reviewed this order'
            ], 409);
        }

        $review = Review::create([
            'order_id' => $order->id,
            'service_id' => $order->service_id,
            'buyer_id' => $request->user()->id,
            'rating' => $request->rating,
            'comment' => $request->comment,
        ]);

        // Seller boleh menghapus jasa sementara pesanan lamanya tetap ada, dan
        // buyer masih berhak menilai pesanan itu. Versi sebelumnya memakai
        // findOrFail() di sini: ulasan sudah tersimpan pada baris di atas, lalu
        // permintaan berakhir 404 sehingga buyer melihat galat, rata-rata rating
        // tidak dihitung ulang, dan seller tidak pernah menerima notifikasi.
        $service = Service::withTrashed()->find($order->service_id);

        if ($service) {
            $service->average_rating = Review::where('service_id', $service->id)
                ->avg('rating') ?? 0;
            $service->save();
        }

        Notification::create([
            'user_id' => $order->seller_id,
            'type' => 'new_review',
            'title' => 'New Service Review',
            'message' => $service
                ? "Your service '{$service->title}' received a new review."
                : "Order {$order->order_code} received a new review.",
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $review,
        ]);
    }

    public function getServiceReviews(Request $request, $serviceId)
    {
        $reviews = Review::where('service_id', $serviceId)
            ->with(['buyer:id,name,avatar', 'service:id,title'])
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return response()->json([
            'status' => 'success',
            'data' => $reviews
        ]);
    }

    public function getRatingSummary(Request $request, $serviceId)
    {
        $service = Service::findOrFail($serviceId);

        $reviews = Review::where('service_id', $serviceId)->get();

        $totalReviews = $reviews->count();
        $averageRating = $reviews->avg('rating') ?? 0;

        // Rating distribution
        $ratingDistribution = [];
        for ($i = 5; $i >= 1; $i--) {
            $count = $reviews->where('rating', $i)->count();
            $ratingDistribution[$i] = [
                'count' => $count,
                'percentage' => $totalReviews > 0 ? round(($count / $totalReviews) * 100, 1) : 0
            ];
        }

        // Get total orders
        $totalOrders = $service->orders()->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'service_id' => $service->id,
                'service_title' => $service->title,
                'average_rating' => round($averageRating, 1),
                'total_reviews' => $totalReviews,
                'total_orders' => $totalOrders,
                'rating_distribution' => $ratingDistribution,
                'recent_reviews' => Review::where('service_id', $serviceId)
                    ->with('buyer:id,name,avatar')
                    ->orderBy('created_at', 'desc')
                    ->limit(5)
                    ->get()
            ]
        ]);
    }
}
