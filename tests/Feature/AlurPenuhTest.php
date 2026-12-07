<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AlurPenuhTest extends TestCase
{
    use RefreshDatabase;

    public function test_alur_dari_jasa_sampai_pencairan(): void
    {
        config(['midtrans.server_key' => 'SB-Mid-server-test']);

        $admin = User::factory()->create(['username' => 'adm', 'role' => 'admin', 'status' => 'active']);
        $seller = User::factory()->create(['username' => 'sel', 'role' => 'seller', 'status' => 'active']);
        $buyer = User::factory()->create(['username' => 'buy', 'role' => 'buyer', 'status' => 'active']);
        $kat = Category::create(['name' => 'Desain', 'slug' => 'desain']);

        // 1. Seller: rekening bank
        Sanctum::actingAs($seller);
        $this->postJson('/api/seller/bank-accounts', [
            'bank_name' => 'BCA', 'account_number' => '1234567890',
            'account_holder_name' => 'Seller', 'is_primary' => true,
        ])->assertSuccessful();

        // 2. Seller membuat jasa -> pending
        $res = $this->postJson('/api/services', [
            'title' => 'Logo', 'category_id' => $kat->id, 'description' => 'Desain logo',
            'price' => 100000, 'delivery_days' => 3, 'revision_limit' => 1,
        ]);
        $res->assertSuccessful();
        $service = Service::firstOrFail();
        $this->assertSame('pending', $service->status);

        // pesanan atas jasa pending ditolak
        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', ['service_id' => $service->id])->assertStatus(422);

        // 3. Admin menyetujui
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/services/{$service->id}/approve")->assertSuccessful();
        $this->assertSame('approved', $service->fresh()->status);
        $this->getJson('/api/services')->assertOk()->assertJsonFragment(['title' => 'Logo']);

        // 4. Chat buyer-seller
        Sanctum::actingAs($buyer);
        $chat = $this->postJson('/api/chats', ['seller_id' => $seller->id]);
        $chat->assertSuccessful();
        $chatId = $chat->json('data.id');
        $this->postJson('/api/messages', ['chat_id' => $chatId, 'message' => 'Halo', 'type' => 'text'])->assertSuccessful();

        // 5. Pesanan: harga dari server, klien tidak bisa menurunkan harga
        $this->postJson('/api/orders', ['service_id' => $service->id, 'price' => 1000])->assertStatus(422);
        $order = $this->postJson('/api/orders', ['service_id' => $service->id])->assertSuccessful();
        $orderId = $order->json('data.id');

        // buyer tidak bisa menandai dirinya sudah bayar
        $this->patchJson("/api/orders/{$orderId}/status", ['status' => 'paid'])->assertStatus(403);

        // 6. Webhook: tanda tangan salah ditolak, benar diterima
        $midId = "ORDER-{$orderId}-12345";
        Payment::create([
            'order_id' => $orderId, 'midtrans_order_id' => $midId, 'gross_amount' => 100000,
            'transaction_status' => 'pending', 'escrow_status' => 'pending',
        ]);
        $payload = [
            'order_id' => $midId, 'transaction_id' => 'trx-1', 'transaction_status' => 'settlement',
            'status_code' => '200', 'gross_amount' => '100000.00', 'fraud_status' => 'accept',
        ];
        $this->postJson('/api/payments/webhook', $payload + ['signature_key' => 'palsu'])->assertStatus(403);
        $payload['signature_key'] = hash('sha512', $midId . '200' . '100000.00' . 'SB-Mid-server-test');
        $this->postJson('/api/payments/webhook', $payload)->assertSuccessful();
        // webhook ganda tidak menggandakan saldo
        $this->postJson('/api/payments/webhook', $payload)->assertSuccessful();

        $o = \App\Models\Order::find($orderId);
        $this->assertSame('paid', $o->status);
        $this->assertSame('held', $o->escrow_status);
        $this->assertEquals(100000, \App\Models\SellerBalance::where('user_id', $seller->id)->value('pending_balance'));

        // 7. Rilis sebelum dikirim ditolak; seller mulai & kirim; buyer minta revisi; kirim ulang
        $this->postJson("/api/payments/{$orderId}/release")->assertStatus(422);
        Sanctum::actingAs($seller);
        $this->postJson("/api/orders/{$orderId}/start")->assertSuccessful();
        $this->postJson("/api/orders/{$orderId}/deliver", ['note' => 'Selesai v1'])->assertSuccessful();
        Sanctum::actingAs($buyer);
        $this->postJson("/api/orders/{$orderId}/request-revision", ['note' => 'Ganti warna'])->assertSuccessful();
        Sanctum::actingAs($seller);
        $this->postJson("/api/orders/{$orderId}/deliver", ['note' => 'Selesai v2'])->assertSuccessful();
        Sanctum::actingAs($buyer);
        // batas revisi 1x
        $this->postJson("/api/orders/{$orderId}/request-revision", ['note' => 'Lagi'])->assertStatus(422);

        // ulasan sebelum selesai ditolak
        $this->postJson('/api/reviews', ['order_id' => $orderId, 'rating' => 5])->assertStatus(422);

        // 8. Buyer melepas dana
        $this->postJson("/api/payments/{$orderId}/release")->assertSuccessful();
        $this->postJson("/api/payments/{$orderId}/release")->assertStatus(422); // tidak bisa dua kali
        $this->assertEquals(100000, \App\Models\SellerBalance::where('user_id', $seller->id)->value('available_balance'));
        $this->assertSame('completed', \App\Models\Order::find($orderId)->status);

        // 9. Ulasan, sekali saja
        $this->postJson('/api/reviews', ['order_id' => $orderId, 'rating' => 5, 'comment' => 'Bagus'])->assertSuccessful();
        $this->postJson('/api/reviews', ['order_id' => $orderId, 'rating' => 4])->assertStatus(409);
        $this->assertEquals(5, $service->fresh()->average_rating);

        // 10. Admin: settlement
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/settlements/generate')->assertSuccessful();
        $st = \App\Models\Settlement::firstOrFail();
        $this->postJson("/api/admin/settlements/{$st->id}/process", ['transfer_reference' => 'TRF-1', 'platform_fee' => 5000])->assertSuccessful();
        $this->postJson("/api/admin/settlements/{$st->id}/confirm")->assertSuccessful();
        $this->assertSame('transferred', $st->fresh()->status);

        // 11. Seller melihat saldo & pencairan; notifikasi ada
        Sanctum::actingAs($seller);
        $this->getJson('/api/seller/balance')->assertOk();
        $this->getJson('/api/seller/settlements')->assertOk();
        $this->getJson('/api/notifications')->assertOk();
    }
}
