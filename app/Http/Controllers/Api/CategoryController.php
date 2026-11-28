<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    public function index()
    {
        $categories = Category::where('status', 'active')->orderBy('name')->get();

        return response()->json([
            'status' => 'success',
            'data'   => $categories,
        ]);
    }

    /**
     * Admin: list all categories (active + inactive)
     */
    public function adminIndex()
    {
        if (request()->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $categories = Category::orderBy('name')->get();

        return response()->json([
            'status' => 'success',
            'data'   => $categories,
        ]);
    }

    /**
     * Admin: create category
     */
    public function store(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'name'        => 'required|string|unique:categories,name',
            'description' => 'nullable|string',
            'icon'        => 'nullable|string',
        ]);

        $category = Category::create([
            'name'        => $request->name,
            'slug'        => Str::slug($request->name),
            'description' => $request->description,
            'icon'        => $request->icon,
        ]);

        return response()->json([
            'status' => 'success',
            'data'   => $category,
        ], 201);
    }

    /**
     * Admin: update category
     */
    public function update(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $category = Category::findOrFail($id);

        $request->validate([
            'name'        => 'sometimes|string|unique:categories,name,' . $id,
            'description' => 'nullable|string',
            'icon'        => 'nullable|string',
            'status'      => 'sometimes|in:active,inactive',
        ]);

        $data = $request->only(['name', 'description', 'icon', 'status']);
        if (isset($data['name'])) {
            $data['slug'] = Str::slug($data['name']);
        }

        $category->update($data);

        return response()->json([
            'status' => 'success',
            'data'   => $category,
        ]);
    }

    /**
     * Admin: change category status
     */
    public function setStatus(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'status' => 'required|in:active,inactive',
        ]);

        $category = Category::findOrFail($id);
        $category->update(['status' => $request->status]);

        return response()->json([
            'status' => 'success',
            'data'   => $category,
        ]);
    }

    /**
     * Admin: delete category (hard delete) with simple relation validation
     */
    public function destroy(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $category = Category::findOrFail($id);

        // Optional safety: prevent delete when still has services.
        // If you prefer hard delete regardless, remove this check.
        if ($category->services()->count() > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kategori tidak dapat dihapus karena masih memiliki jasa terkait.',
            ], 409);
        }

        $category->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Kategori berhasil dihapus.',
        ]);
    }
}

