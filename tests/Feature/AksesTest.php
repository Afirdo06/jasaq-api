<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AksesTest extends TestCase
{
    use RefreshDatabase;

    private function akun(string $role): User
    {
        static $n = 0;
        $n++;

        return User::factory()->create([
            'username' => "akses{$n}",
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public function test_tamu_ditolak_di_rute_yang_butuh_login(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
        $this->getJson('/api/admin/stats')->assertUnauthorized();
    }

    public function test_katalog_dan_kategori_terbuka_untuk_umum(): void
    {
        $this->getJson('/api/services')->assertOk();
        $this->getJson('/api/categories')->assertOk();
    }

    public function test_buyer_tidak_boleh_membuka_statistik_admin(): void
    {
        Sanctum::actingAs($this->akun('buyer'));

        $this->getJson('/api/admin/stats')->assertForbidden();
    }

    public function test_buyer_tidak_boleh_membuka_daftar_kategori_admin(): void
    {
        Sanctum::actingAs($this->akun('buyer'));

        $this->getJson('/api/admin/categories')->assertForbidden();
    }

    public function test_admin_boleh_membuka_statistik(): void
    {
        Sanctum::actingAs($this->akun('admin'));

        $this->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonStructure(['data' => ['total_users', 'total_services', 'total_transactions', 'platform_revenue']]);
    }

    public function test_akun_yang_dinonaktifkan_ditolak_di_rute_terproteksi(): void
    {
        $user = $this->akun('buyer');
        $user->update(['status' => 'suspended']);
        Sanctum::actingAs($user);

        $this->getJson('/api/orders')->assertStatus(403);
    }
}
