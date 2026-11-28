<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\SellerVerification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SellerController extends Controller
{
    public function apply(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nik' => 'required|string|max:255',
            'bio' => 'required|string',
            'documents' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $application = SellerVerification::updateOrCreate(
            ['user_id' => $request->user()->id],
            [
                'nik' => $request->nik,
                'bio' => $request->bio,
                'documents' => $request->documents,
                'status' => 'pending'
            ]
        );

        return response()->json([
            'status' => 'success',
            'data' => $application
        ]);
    }

    public function approve(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $application = SellerVerification::findOrFail($id);
        $application->status = 'approved';
        $application->verified_at = now();
        $application->save();

        $user = User::findOrFail($application->user_id);
        $user->role = 'seller';
        $user->save();

        Notification::create([
            'user_id' => $user->id,
            'type' => 'seller_approval',
            'title' => 'Seller Application Approved',
            'message' => 'Congratulations! Your application to become a seller has been approved.',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $application
        ]);
    }

    public function applications(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $applications = SellerVerification::with('user')->latest()->get();

        return response()->json([
            'status' => 'success',
            'data' => $applications
        ]);
    }
}
