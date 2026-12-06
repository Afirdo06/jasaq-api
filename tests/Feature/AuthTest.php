<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function akun(array $override = []): User
    {
        static $n = 0;
        $n++;

        return User::factory()->create(array_merge([
            'username' => "pengguna{$n}",
            'role' => 'buyer',
            'status' => 'active',
        ], $override));
    }

    private function dataDaftar(array $override = []): array
    {
        return array_merge([
            'name' => 'Budi Santoso',
            'username' => 'budi',
            'email' => 'budi@example.com',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ], $override);
    }

    public function test_health_check_mengembalikan_ok(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok');
    }

    public function test_daftar_berhasil_dan_kata_sandi_disimpan_sebagai_hash(): void
    {
        $this->postJson('/api/auth/register', $this->dataDaftar())
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $user = User::where('email', 'budi@example.com')->firstOrFail();
        $this->assertNotSame('rahasia123', $user->password);
        $this->assertTrue(password_verify('rahasia123', $user->password));
    }

    public function test_daftar_tidak_bisa_memilih_peran_admin(): void
    {
        $this->postJson('/api/auth/register', $this->dataDaftar(['role' => 'admin']))
            ->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'budi@example.com']);
    }

    public function test_daftar_sebagai_seller_tetap_disimpan_sebagai_buyer(): void
    {
        $this->postJson('/api/auth/register', $this->dataDaftar(['role' => 'seller']))
            ->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'budi@example.com', 'role' => 'buyer']);
    }

    public function test_daftar_menolak_konfirmasi_kata_sandi_yang_berbeda(): void
    {
        $this->postJson('/api/auth/register', $this->dataDaftar(['password_confirmation' => 'beda']))
            ->assertStatus(422);
    }

    public function test_daftar_menolak_email_yang_sudah_dipakai(): void
    {
        $this->akun(['email' => 'budi@example.com']);

        $this->postJson('/api/auth/register', $this->dataDaftar())
            ->assertStatus(422);
    }

    public function test_masuk_dengan_kata_sandi_benar(): void
    {
        $this->akun(['email' => 'ani@example.com']);

        // Login memakai sesi, jadi permintaan harus datang dari domain frontend yang stateful.
        $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/auth/login', ['email' => 'ani@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_masuk_dengan_kata_sandi_salah_ditolak(): void
    {
        $this->akun(['email' => 'ani@example.com']);

        $this->postJson('/api/auth/login', ['email' => 'ani@example.com', 'password' => 'salah'])
            ->assertStatus(401);
    }

    public function test_akun_yang_dinonaktifkan_tidak_bisa_masuk(): void
    {
        $this->akun(['email' => 'ani@example.com', 'status' => 'suspended']);

        $this->postJson('/api/auth/login', ['email' => 'ani@example.com', 'password' => 'password'])
            ->assertStatus(403);
    }
}
