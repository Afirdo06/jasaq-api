<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Chat;
use App\Models\Message;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChatController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $chats = Chat::with(['buyer', 'seller', 'messages' => function($q) {
            $q->latest()->limit(1);
        }])
        ->where('buyer_id', $user->id)
        ->orWhere('seller_id', $user->id)
        ->latest()
        ->get();

        return response()->json([
            'status' => 'success',
            'data' => $chats
        ]);
    }

    public function show(Request $request, $id)
    {
        $chat = Chat::with(['buyer', 'seller', 'messages.sender'])->findOrFail($id);

        if ($request->user()->id !== $chat->buyer_id && $request->user()->id !== $chat->seller_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $chat
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'seller_id' => 'required|exists:users,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        if ((int) $request->seller_id === (int) $request->user()->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak dapat membuka chat dengan diri sendiri.'
            ], 422);
        }

        // Check if chat already exists
        $chat = Chat::where('buyer_id', $request->user()->id)
                    ->where('seller_id', $request->seller_id)
                    ->first();

        if (!$chat) {
            $chat = Chat::create([
                'buyer_id' => $request->user()->id,
                'seller_id' => $request->seller_id,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $chat
        ]);
    }

    public function sendMessage(Request $request)
    {
        // Isi offer_data ikut divalidasi agar selaras dengan aturan pembuatan order
        // (revision_limit minimal 0). Tanpa ini, penawaran bernilai negatif dapat
        // tersimpan dan baru gagal ketika Buyer menekan "Terima & Bayar".
        $validator = Validator::make($request->all(), [
            'chat_id' => 'required|exists:chats,id',
            'message' => 'required|string',
            'type' => 'required|in:text,offer,payment',
            'offer_data' => 'nullable|array',
            'offer_data.price' => 'required_if:type,offer|numeric|min:1',
            'offer_data.delivery_time' => 'required_if:type,offer|integer|min:1',
            'offer_data.revisions' => 'nullable|integer|min:0',
            'offer_data.description' => 'required_if:type,offer|string',
            'offer_data.status' => 'nullable|in:pending,accepted,rejected',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $chat = Chat::findOrFail($request->chat_id);

        if ($request->user()->id !== $chat->buyer_id && $request->user()->id !== $chat->seller_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $message = Message::create([
            'chat_id' => $request->chat_id,
            'sender_id' => $request->user()->id,
            'message' => $request->message,
            'type' => $request->type,
            'offer_data' => $request->offer_data,
        ]);

        // Trigger notification if it's an offer
        if ($request->type === 'offer') {
            $recipientId = ($request->user()->id === $chat->buyer_id) ? $chat->seller_id : $chat->buyer_id;
            Notification::create([
                'user_id' => $recipientId,
                'type' => 'offer_received',
                'title' => 'New Offer Received',
                'message' => "You have received a new offer from {$request->user()->name}.",
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $message->load('sender')
        ]);
    }

    /**
     * Atomically transition a Custom Offer message from pending -> accepted/rejected.
     * Guards against duplicate acceptance from double-clicks, chat polling races,
     * or multiple concurrent requests (e.g. two browser tabs).
     */
    public function updateOfferStatus(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:accepted,rejected',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $outcome = DB::transaction(function () use ($request, $id) {
            $message = Message::where('id', $id)->lockForUpdate()->first();

            if (!$message) {
                return ['code' => 404, 'error' => 'Pesan tidak ditemukan.'];
            }

            if ($message->type !== 'offer') {
                return ['code' => 422, 'error' => 'Pesan ini bukan penawaran (offer).'];
            }

            $chat = Chat::find($message->chat_id);

            if (!$chat || ($request->user()->id !== $chat->buyer_id && $request->user()->id !== $chat->seller_id)) {
                return ['code' => 403, 'error' => 'Unauthorized'];
            }

            if ($message->sender_id === $request->user()->id) {
                return ['code' => 403, 'error' => 'Tidak dapat menanggapi penawaran sendiri.'];
            }

            $offerData = $message->offer_data ?? [];
            $currentStatus = $offerData['status'] ?? 'pending';

            if ($currentStatus !== 'pending') {
                return ['code' => 409, 'error' => 'Penawaran ini sudah ditanggapi sebelumnya.', 'message' => $message];
            }

            $offerData['status'] = $request->status;
            $message->offer_data = $offerData;
            $message->save();

            return ['code' => 200, 'message' => $message];
        });

        if ($outcome['code'] !== 200) {
            return response()->json([
                'status' => 'error',
                'message' => $outcome['error'],
                'data' => $outcome['message'] ?? null,
            ], $outcome['code']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $outcome['message']
        ]);
    }

    public function uploadFile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:jpeg,png,jpg,gif,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt|max:20480', // limit to 20MB with allowed file types
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $filename = time() . '_' . preg_replace('/[^A-Za-z0-9\._-]/', '', $file->getClientOriginalName());
            // Harus eksplisit ke disk 'public'. Tanpa itu berkas jatuh ke disk
            // bawaan 'local' (storage/app/private) yang tidak dilayani oleh
            // symlink public/storage, sehingga tautannya selalu gagal dibuka.
            $path = $file->storeAs('chats', $filename, 'public');
            $url = asset('storage/chats/' . $filename);

            return response()->json([
                'status' => 'success',
                'data' => [
                    'url' => $url,
                    'name' => $file->getClientOriginalName(),
                    'size' => $file->getSize()
                ]
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'No file uploaded'
        ], 400);
    }
}
