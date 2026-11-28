<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Notification;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ServiceController extends Controller
{
    /**
     * Public marketplace — only approved services.
     * Admin can query by status.
     */
    public function index(Request $request)
    {
        $query = Service::with(['seller:id,name,username,avatar', 'category:id,name,slug,icon']);

        $user = $request->user();

        // Admin can filter by status
        if ($user && $user->role === 'admin' && $request->has('status')) {
            $query->where('status', $request->status);
        } else if ($user && $user->role === 'seller' && $request->has('mine')) {
            // Seller fetching their own services
            $query->where('seller_id', $user->id);
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }
        } else {
            // Public: only approved
            $query->where('status', 'approved');
        }

        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->has('seller_id')) {
            $query->where('seller_id', $request->seller_id);
        }

        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $perPage = min((int) $request->get('per_page', 20), 100);
        $services = $query->latest()->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data'   => $services,
        ]);
    }

    /**
     * Seller creates a new service (status = pending).
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'seller') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya seller yang dapat membuat jasa.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'title'             => 'required|string|max:255',
            'category_id'       => 'required|exists:categories,id',
            'short_description' => 'nullable|string|max:500',
            'description'       => 'required|string',
            'price'             => 'required|numeric|min:0',
            'delivery_days'     => 'required|integer|min:1|max:365',
            'revision_limit'    => 'required|integer|min:0',
            'thumbnail'         => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $slug = Str::slug($request->title) . '-' . Str::random(6);

        $thumbnailPath = null;
        if ($request->hasFile('thumbnail')) {
            $thumbnailPath = $request->file('thumbnail')->store('thumbnails', 'public');
        }

        $service = Service::create([
            'seller_id'         => $user->id,
            'category_id'       => $request->category_id,
            'title'             => $request->title,
            'slug'              => $slug,
            'short_description' => $request->short_description,
            'description'       => $request->description,
            'price'             => $request->price,
            'delivery_days'     => $request->delivery_days,
            'revision_limit'    => $request->revision_limit,
            // Disk 'public' sudah mengembalikan URL lengkap (APP_URL + /storage).
            // Menempelkan config('app.url') lagi membuat domainnya tertulis dua kali.
            'thumbnail'         => $thumbnailPath ? Storage::disk('public')->url($thumbnailPath) : null,
            'status'            => 'pending',
        ]);

        // Notify admin (optional: could use a separate admin notification)
        Notification::create([
            'user_id' => $user->id,
            'type'    => 'service_submitted',
            'title'   => 'Jasa Terkirim ke Admin',
            'message' => "Jasa \"{$service->title}\" berhasil dikirim. Menunggu persetujuan admin.",
        ]);

        return response()->json([
            'status'  => 'success',
            'data'    => $service->load(['seller:id,name,username,avatar', 'category:id,name,slug']),
            'message' => 'Jasa berhasil dikirim dan menunggu persetujuan admin.',
        ], 201);
    }

    /**
     * Show a single service.
     */
    public function show(Request $request, $id)
    {
        $service = Service::with([
            'seller:id,name,username,avatar,bio',
            'category:id,name,slug,icon',
            'reviews.buyer:id,name,avatar',
        ])->withCount(['orders as completed_orders_count' => function ($q) {
            $q->where('status', 'completed');
        }])->where('id', $id)
          ->orWhere('slug', $id)
          ->firstOrFail();

        // Increment view count for approved services
        if ($service->status === 'approved') {
            $service->increment('views');
        }

        return response()->json([
            'status' => 'success',
            'data'   => $service,
        ]);
    }

    /**
     * Seller updates their own service.
     */
    public function update(Request $request, $id)
    {
        $service = Service::findOrFail($id);
        $user = $request->user();

        if ($user->id !== $service->seller_id && $user->role !== 'admin') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'title'             => 'sometimes|string|max:255',
            'category_id'       => 'sometimes|exists:categories,id',
            'short_description' => 'nullable|string|max:500',
            'description'       => 'sometimes|string',
            'price'             => 'sometimes|numeric|min:0',
            'delivery_days'     => 'sometimes|integer|min:1|max:365',
            'revision_limit'    => 'sometimes|integer|min:0',
            'thumbnail'         => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        $data = $request->only([
            'title', 'category_id', 'short_description',
            'description', 'price', 'delivery_days', 'revision_limit',
        ]);

        if ($request->hasFile('thumbnail')) {
            $thumbnailPath = $request->file('thumbnail')->store('thumbnails', 'public');
            $data['thumbnail'] = Storage::disk('public')->url($thumbnailPath);
        }

        // When seller edits, re-submit for moderation
        if ($user->role === 'seller') {
            $data['status'] = 'pending';
            $data['rejection_reason'] = null;
        }

        if (isset($data['title'])) {
            $data['slug'] = Str::slug($data['title']) . '-' . Str::random(6);
        }

        $service->update($data);

        return response()->json([
            'status' => 'success',
            'data'   => $service->fresh(['seller:id,name,username,avatar', 'category:id,name,slug']),
        ]);
    }

    /**
     * Admin approves a service.
     */
    public function approve(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $service = Service::findOrFail($id);
        $service->update([
            'status'           => 'approved',
            'rejection_reason' => null,
        ]);

        Notification::create([
            'user_id' => $service->seller_id,
            'type'    => 'service_approved',
            'title'   => '🚀 Jasa Disetujui!',
            'message' => "Jasa \"{$service->title}\" telah disetujui dan kini tampil di marketplace.",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Jasa berhasil disetujui.',
            'data'    => $service,
        ]);
    }

    /**
     * Admin rejects a service with a reason.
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

        $service = Service::findOrFail($id);
        $service->update([
            'status'           => 'rejected',
            'rejection_reason' => $request->rejection_reason,
        ]);

        Notification::create([
            'user_id' => $service->seller_id,
            'type'    => 'service_rejected',
            'title'   => 'Jasa Ditolak',
            'message' => "Jasa \"{$service->title}\" ditolak. Alasan: {$request->rejection_reason}",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Jasa berhasil ditolak.',
            'data'    => $service,
        ]);
    }

    /**
     * Admin list: all services with any status.
     */
    public function adminIndex(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $query = Service::with(['seller:id,name,username,avatar', 'category:id,name,slug']);

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $services = $query->latest()->get();

        return response()->json([
            'status' => 'success',
            'data'   => $services,
        ]);
    }

    /**
     * Admin: delete/hide a service.
     * Safe approach: soft delete (uses SoftDeletes) and/or mark inactive.
     */
    public function adminDestroy(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $service = Service::withTrashed()->findOrFail($id);

        // Optional safety: prevent delete when service still referenced by non-cancelled orders.
        // Uncomment/adjust if you want strict behavior.
        // if ($service->orders()->whereNotIn('status', ['cancelled'])->exists()) {
        //     return response()->json(['status' => 'error', 'message' => 'Jasa tidak dapat dihapus karena masih terkait order aktif.'], 409);
        // }

        // Soft delete sudah cukup membuat jasa hilang dari semua daftar.
        // Sebelumnya di sini status diisi 'inactive', padahal enum kolom
        // services.status hanya menerima pending/approved/rejected sehingga
        // MySQL menolaknya dan permintaan berakhir 500.
        $service->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Jasa berhasil dihapus/di-nonaktifkan.',
        ]);
    }


    /**
     * Seller deletes their own service.
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $service = Service::findOrFail($id);

        if ($user->id !== $service->seller_id) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized',
            ], 403);
        }

        if ($service->orders()->whereNotIn('status', ['cancelled'])->exists()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Jasa tidak dapat dihapus karena masih terkait pesanan aktif.',
            ], 409);
        }

        $service->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Jasa berhasil dihapus.',
        ]);
    }

    /**
     * Seller's own services.
     */
    public function myServices(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'seller') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $services = Service::with(['category:id,name,slug'])
            ->where('seller_id', $user->id)
            ->latest()
            ->get();

        return response()->json([
            'status' => 'success',
            'data'   => $services,
        ]);
    }
}
