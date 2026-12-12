<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Review;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardSellerTest extends TestCase
{
    use RefreshDatabase;

    private function penjualDenganUlasan(string $nama, int $rating): User
    {
        $penjual = User::factory()->create(['username' => $nama, 'role' => 'seller', 'status' => 'active']);
        $pembeli = User::factory()->create(['username' => "beli-$nama", 'role' => 'buyer', 'status' => 'active']);
        $kategori = Category::firstOrCreate(['slug' => 'desain'], ['name' => 'Desain']);
        $jasa = Service::create([
            'seller_id' => $penjual->id, 'category_id' => $kategori->id, 'title' => "Jasa $nama",
            'slug' => "jasa-$nama", 'description' => 'x', 'price' => 100000,
            'delivery_days' => 3, 'revision_limit' => 1, 'status' => 'approved',
        ]);
        $pesanan = Order::create([
            'order_code' => "JQ-$nama", 'buyer_id' => $pembeli->id, 'seller_id' => $penjual->id,
            'service_id' => $jasa->id, 'total_price' => 100000, 'status' => 'completed',
            'payment_status' => 'paid',
        ]);
        Review::create([
            'order_id' => $pesanan->id, 'service_id' => $jasa->id, 'buyer_id' => $pembeli->id,
            'rating' => $rating, 'comment' => "ulasan $nama",
        ]);

        return $penjual;
    }

    public function test_dashboard_hanya_memuat_data_milik_penjual_itu(): void
    {
        $ani = $this->penjualDenganUlasan('ani', 5);
        $this->penjualDenganUlasan('budi', 1);

        Sanctum::actingAs($ani);
        DB::enableQueryLog();
        $res = $this->getJson('/api/seller/dashboard')->assertOk();
        $jumlahQuery = count(DB::getQueryLog());
        // Sebelumnya 24 query hanya untuk grafik; batas ini menjaga agar tidak kembali.

        $res->assertJsonPath('data.stats.total_reviews', 1)
            ->assertJsonPath('data.stats.avg_rating', 5)
            ->assertJsonPath('data.stats.finished_orders', 1)
            ->assertJsonPath('data.stats.active_orders', 0)
            ->assertDontSee('JQ-budi');
        $this->assertSame(1, $res->json('data.charts.orders_per_month.values.11'));
        $this->assertLessThanOrEqual(20, $jumlahQuery);
    }
}
