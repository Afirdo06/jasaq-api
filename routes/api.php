<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BuyerVerificationController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SellerBalanceController;
use App\Http\Controllers\Api\SellerBankAccountController;
use App\Http\Controllers\Api\SellerDashboardController;
use App\Http\Controllers\Api\SellerVerificationController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\SettlementController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/
Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/login',    [AuthController::class, 'login']);
Route::post('/auth/logout',   [AuthController::class, 'logout']);
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/auth/reset-password',  [AuthController::class, 'resetPassword']);

// Email verification — OTP code, keyed by email (same non-enumeration shape as
// forgot-password), so it works both right after register (not yet logged in)
// and from the dashboard banner (already logged in).
Route::post('/email/otp/send',   [AuthController::class, 'sendOtp'])->middleware('throttle:5,1');
Route::post('/email/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');

// Public marketplace — approved services only
Route::get('/services',      [ServiceController::class, 'index']);
Route::get('/services/{id}', [ServiceController::class, 'show']);
Route::get('/services/{id}/reviews', [ReviewController::class, 'getServiceReviews']);
Route::get('/services/{id}/rating-summary', [ReviewController::class, 'getRatingSummary']);

// Public categories
Route::get('/categories', [CategoryController::class, 'index']);

// Health check
Route::get('/health', fn() => response()->json(['status' => 'ok', 'time' => now()]));

// Midtrans Webhook (no auth required)
Route::post('/payments/webhook', [PaymentController::class, 'handleNotification']);

/*
|--------------------------------------------------------------------------
| Protected Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'aktif'])->group(function () {

    // Auth
    Route::get('/user',     fn(Request $r) => $r->user());
    Route::get('/auth/me',  [AuthController::class, 'me']);
    // multipart tidak bisa lewat PUT, jadi profil diperbarui dengan POST
    Route::post('/profile', [AuthController::class, 'updateProfile']);

    /*
    | Seller Verification (Buyer → Apply to Become Seller)
    */
    Route::post('/seller-verification/apply',  [SellerVerificationController::class, 'apply']);
    Route::get('/seller-verification/status',  [SellerVerificationController::class, 'myStatus']);

    /*
    | Admin — Seller Verification Management
    */
    Route::get('/admin/seller-verifications',             [SellerVerificationController::class, 'index']);
    Route::get('/admin/seller-verifications/{id}',        [SellerVerificationController::class, 'show']);
    Route::post('/admin/seller-verifications/{id}/approve', [SellerVerificationController::class, 'approve']);
    Route::post('/admin/seller-verifications/{id}/reject',  [SellerVerificationController::class, 'reject']);

    /*
    | Buyer Identity Verification (optional trust badge — does not gate checkout)
    */
    Route::post('/buyer-verification/apply',  [BuyerVerificationController::class, 'apply']);
    Route::get('/buyer-verification/status',  [BuyerVerificationController::class, 'myStatus']);

    /*
    | Admin — Buyer Verification Management
    */
    Route::get('/admin/buyer-verifications',              [BuyerVerificationController::class, 'index']);
    Route::get('/admin/buyer-verifications/{id}',         [BuyerVerificationController::class, 'show']);
    Route::post('/admin/buyer-verifications/{id}/approve', [BuyerVerificationController::class, 'approve']);
    Route::post('/admin/buyer-verifications/{id}/reject',  [BuyerVerificationController::class, 'reject']);

    // Admin Dashboard Analytics
    Route::get('/admin/stats',        [AdminController::class, 'stats']);
    Route::get('/admin/users',        [AdminController::class, 'users']);
    Route::patch('/admin/users/{id}/status', [AdminController::class, 'updateUserStatus']);
    Route::get('/admin/transactions', [AdminController::class, 'transactions']);
    Route::get('/admin/settlements',               [SettlementController::class, 'index']);
    Route::get('/admin/settlements/{id}',          [SettlementController::class, 'show']);
    Route::post('/admin/settlements/{id}/process', [SettlementController::class, 'process']);
    Route::post('/admin/settlements/{id}/confirm', [SettlementController::class, 'confirmTransfer']);
    Route::post('/admin/settlements/generate',     [SettlementController::class, 'createSettlementsForConfirmedOrders']);

    /*
    | Services
    */
    // Seller: create / update
    Route::post('/services',         [ServiceController::class, 'store'])->middleware('verified');
    Route::post('/services/{id}',    [ServiceController::class, 'update']); // POST for multipart/form-data
    Route::put('/services/{id}',     [ServiceController::class, 'update']);
    Route::delete('/services/{id}',  [ServiceController::class, 'destroy']);

    // Seller: my services
    Route::get('/seller/services',   [ServiceController::class, 'myServices']);

    // Admin: all services moderation
    Route::get('/admin/services',                      [ServiceController::class, 'adminIndex']);
    Route::post('/admin/services/{id}/approve',        [ServiceController::class, 'approve']);
    Route::post('/admin/services/{id}/reject',         [ServiceController::class, 'reject']);
    Route::delete('/admin/services/{id}',            [ServiceController::class, 'adminDestroy']);


    /*
    | Categories (Admin CRUD)
    */
    Route::get('/admin/categories',                 [CategoryController::class, 'adminIndex']);
    Route::post('/categories',                    [CategoryController::class, 'store']);
    Route::put('/categories/{id}',               [CategoryController::class, 'update']);
    Route::patch('/admin/categories/{id}/status', [CategoryController::class, 'setStatus']);
    Route::delete('/admin/categories/{id}',       [CategoryController::class, 'destroy']);


    /*
    | Orders
    */
    Route::get('/orders',                  [OrderController::class, 'index']);
    Route::post('/orders',                 [OrderController::class, 'store'])->middleware('verified');
    Route::patch('/orders/{id}/status',    [OrderController::class, 'updateStatus']);
    Route::post('/orders/{id}/start',      [OrderController::class, 'startWork']);
    Route::post('/orders/{id}/deliver',    [OrderController::class, 'deliver']);
    Route::post('/orders/{id}/request-revision', [OrderController::class, 'requestRevision']);
    Route::post('/orders/{id}/confirm',    [OrderController::class, 'confirmDelivery']);
    Route::get('/orders/{id}/confirmation-status', [OrderController::class, 'getConfirmationStatus']);

    /*
    | Chat
    */
    Route::get('/chats',          [ChatController::class, 'index']);
    Route::get('/chats/{id}',     [ChatController::class, 'show']);
    Route::post('/chats',         [ChatController::class, 'store']);
    Route::post('/messages',      [ChatController::class, 'sendMessage']);
    Route::post('/messages/upload', [ChatController::class, 'uploadFile']);
    Route::patch('/messages/{id}/offer-status', [ChatController::class, 'updateOfferStatus']);

    /*
    | Notifications
    */
    Route::get('/notifications',                   [NotificationController::class, 'index']);
    Route::post('/notifications/read-all',         [NotificationController::class, 'readAll']);
    Route::patch('/notifications/{id}/read',       [NotificationController::class, 'markAsRead']);

    /*
    | Payments
    */
    Route::post('/payments/create-transaction',      [PaymentController::class, 'createTransaction']);
    Route::post('/payments/notification',            [PaymentController::class, 'handleNotification']);
    Route::post('/payments',                        [PaymentController::class, 'store']);
    Route::get('/payments/{orderId}',               [PaymentController::class, 'show']);
    Route::post('/payments/{orderId}/release',      [PaymentController::class, 'releaseEscrow']);
    Route::post('/payments/{orderId}/sync-status',  [PaymentController::class, 'syncStatus']);

    /*
    | Invoices
    */
    Route::post('/invoices', [InvoiceController::class, 'store']);
    Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
    Route::get('/orders/{orderId}/invoice', [InvoiceController::class, 'getByOrderId']);
    Route::post('/invoices/{id}/issue', [InvoiceController::class, 'issue']);

    /*
    | Reviews
    */
    Route::post('/reviews', [ReviewController::class, 'store']);

    /*
    | Seller Bank Accounts
    */
    Route::get('/seller/bank-accounts',           [SellerBankAccountController::class, 'index']);
    Route::post('/seller/bank-accounts',          [SellerBankAccountController::class, 'store']);
    Route::put('/seller/bank-accounts/{id}',      [SellerBankAccountController::class, 'update']);
    Route::delete('/seller/bank-accounts/{id}',   [SellerBankAccountController::class, 'destroy']);
    Route::post('/seller/bank-accounts/{id}/set-primary', [SellerBankAccountController::class, 'setPrimary']);

    /*
    | Seller Dashboard Aggregation
    */
    Route::get('/seller/dashboard',      [SellerDashboardController::class, 'index']);

    /*
    | Seller Balance
    */
    Route::get('/seller/balance',       [SellerBalanceController::class, 'show']);
    Route::get('/seller/transactions',  [SellerBalanceController::class, 'transactions']);
    Route::get('/seller/settlements',   [SettlementController::class, 'mySettlements']);
});

