<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class InvoiceController extends Controller
{
    public function store(Request $request)
    {
        $user = Auth::user();

        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
            'amount' => 'required|numeric|min:0',
            'due_date' => 'nullable|date_format:Y-m-d H:i:s|after:now',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()
            ], 422);
        }

        $order = Order::findOrFail($request->order_id);

        // Only seller can create invoice
        if ($order->seller_id !== $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only the seller can create an invoice for this order'
            ], 403);
        }

        // Check if invoice already exists
        $existingInvoice = Invoice::where('order_id', $order->id)->first();
        if ($existingInvoice) {
            return response()->json([
                'status' => 'error',
                'message' => 'An invoice already exists for this order'
            ], 400);
        }

        $invoiceNumber = 'INV-' . date('Ym') . '-' . str_pad($order->id, 6, '0', STR_PAD_LEFT);

        $invoice = Invoice::create([
            'order_id' => $order->id,
            'seller_id' => $order->seller_id,
            'buyer_id' => $order->buyer_id,
            'invoice_number' => $invoiceNumber,
            'amount' => $request->amount,
            'due_date' => $request->due_date,
            'status' => 'draft',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Invoice created successfully',
            'data' => $invoice
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $user = Auth::user();
        $invoice = Invoice::with('order', 'seller', 'buyer')->findOrFail($id);

        // Check authorization
        if ($invoice->seller_id !== $user->id && $invoice->buyer_id !== $user->id && $user->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $invoice
        ]);
    }

    public function getByOrderId(Request $request, $orderId)
    {
        $user = Auth::user();
        $order = Order::findOrFail($orderId);

        // Check authorization
        if ($order->seller_id !== $user->id && $order->buyer_id !== $user->id && $user->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        $invoice = Invoice::where('order_id', $orderId)->first();

        if (!$invoice) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invoice not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $invoice
        ]);
    }

    public function issue(Request $request, $id)
    {
        $user = Auth::user();
        $invoice = Invoice::findOrFail($id);

        // Only seller can issue invoice
        if ($invoice->seller_id !== $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only the seller can issue this invoice'
            ], 403);
        }

        if ($invoice->status !== 'draft') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only draft invoices can be issued'
            ], 400);
        }

        $invoice->update([
            'status' => 'issued',
            'issued_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Invoice issued successfully',
            'data' => $invoice
        ]);
    }
}
