# JASAQ API

Backend REST API untuk **JASAQ**, marketplace jasa berbasis web yang mempertemukan penyedia jasa (Seller) dan pengguna jasa (Buyer) dalam satu aplikasi. Dibangun sebagai tugas akhir S1 Teknik Informatika, Universitas Komputer Indonesia (2026).

Frontend (React + TypeScript): https://github.com/Afirdo06/Jasaq

## Latar belakang

Transaksi jasa daring sering berlangsung di platform yang terpisah: promosi lewat media sosial, negosiasi lewat aplikasi pesan, pembayaran lewat transfer langsung. Riwayat negosiasi, bukti bayar, dan progres kerja jadi sulit dilacak saat terjadi sengketa. Pra-survei terhadap 28 penyedia jasa dan 26 pengguna jasa menunjukkan seluruh penyedia kesulitan mengelola pesanan lintas media, dan seluruh pengguna merasa lebih aman membayar lewat sistem aplikasi.

JASAQ menyatukan komunikasi, negosiasi, pemesanan, pembayaran, pemantauan pekerjaan, dan ulasan dalam satu platform.

## Fitur utama

- **Tiga peran:** Admin, Seller, Buyer, dengan hak akses terpisah (Role Based Access Control).
- **Pembayaran dengan escrow:** pembayaran lewat Midtrans Snap, dana ditahan sistem sampai Buyer mengonfirmasi pekerjaan selesai, lalu masuk ke saldo Seller dan dicairkan melalui settlement.
- **Webhook Midtrans:** memverifikasi signature SHA-512 dan memeriksa idempotensi agar satu notifikasi tidak diproses dua kali.
- **Verifikasi email dengan OTP:** kode sekali pakai dengan pembatasan percobaan (rate limiting).
- **Verifikasi identitas:** Seller dan Buyer mengunggah dokumen identitas yang ditinjau Admin.
- **Chat dan negosiasi** antara Buyer dan Seller, termasuk penawaran dan unggah berkas.
- **Alur pesanan:** pesan, mulai kerja, kirim hasil, minta revisi, konfirmasi selesai, lalu ulasan.
- **Invoice, notifikasi, rekening bank Seller, dasbor Seller dan Admin** (statistik, moderasi jasa, kategori, pencairan dana).

## Teknologi

| Bagian | Teknologi |
|---|---|
| Framework | Laravel (PHP 8.3+) |
| Autentikasi | Laravel Sanctum |
| Database | MySQL (SQLite untuk percobaan lokal) |
| Pembayaran | Midtrans (Snap, mode sandbox) |
| Frontend | React, TypeScript, Tailwind CSS (repo terpisah) |

## Ringkasan endpoint

Total sekitar 89 endpoint, dikelompokkan sebagai berikut.

| Kelompok | Contoh |
|---|---|
| Publik | `GET /api/services`, `GET /api/services/{id}`, `GET /api/categories`, `GET /api/health` |
| Autentikasi | `POST /api/auth/register`, `/auth/login`, `/auth/forgot-password`, `/email/otp/send`, `/email/otp/verify` |
| Pesanan | `POST /api/orders`, `POST /api/orders/{id}/start`, `/deliver`, `/request-revision`, `/confirm` |
| Pembayaran | `POST /api/payments/create-transaction`, `POST /api/payments/webhook`, `POST /api/payments/{orderId}/release` |
| Chat | `GET /api/chats`, `POST /api/messages`, `POST /api/messages/upload` |
| Seller | `/api/seller/dashboard`, `/seller/balance`, `/seller/bank-accounts`, `/seller/settlements` |
| Admin | `/api/admin/stats`, `/admin/users`, `/admin/services`, `/admin/seller-verifications`, `/admin/settlements` |

Daftar lengkap ada di [`routes/api.php`](routes/api.php).

## Alur escrow

1. Buyer membuat pesanan lalu membayar lewat jendela Midtrans Snap.
2. Midtrans mengirim notifikasi ke `POST /api/payments/webhook`. Sistem memverifikasi signature, lalu menandai pembayaran `paid` dan dana `held`, serta menambah saldo tertahan Seller.
3. Seller mengerjakan dan mengirim hasil. Buyer dapat meminta revisi atau mengonfirmasi.
4. Setelah dikonfirmasi, dana dipindahkan dari saldo tertahan ke saldo tersedia Seller.
5. Admin memproses settlement ke rekening Seller.

## Menjalankan secara lokal

Prasyarat: PHP 8.3+, Composer, MySQL (atau SQLite), Node.js (opsional).

```bash
git clone https://github.com/Afirdo06/jasaq-api.git
cd jasaq-api
composer install
cp .env.example .env
php artisan key:generate
```

Atur koneksi database di `.env` (untuk MySQL: `DB_CONNECTION=mysql`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`), lalu:

```bash
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

API berjalan di `http://localhost:8000`. Seeder membuat akun contoh untuk percobaan lokal (`admin@jasaq.com`, `buyer@jasaq.com`). Ganti kata sandinya sebelum dipakai di luar komputer sendiri.

### Variabel lingkungan penting

| Variabel | Fungsi |
|---|---|
| `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_MERCHANT_ID` | Kunci Midtrans Sandbox dari dasbor Midtrans milikmu |
| `MIDTRANS_IS_PRODUCTION` | `false` untuk sandbox |
| `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS` | Alamat frontend yang diizinkan |
| `MAIL_*` | Pengiriman email OTP (`MAIL_MAILER=log` untuk percobaan lokal) |

Jangan pernah menyimpan berkas `.env` atau kunci Midtrans di repositori.

## Pengujian

Pengujian dilakukan secara fungsional dengan metode black box terhadap 69 kasus uji (16 Admin, 22 Seller, 31 Buyer) dan seluruhnya berhasil. Uji penerimaan pengguna pada 36 responden (21 pengguna jasa, 15 penyedia jasa) menghasilkan skor 95,69%.

## Batasan

- Integrasi pembayaran memakai Midtrans Sandbox, bukan transaksi sungguhan.
- Keamanan dibatasi pada tingkat aplikasi: verifikasi email, pembatasan percobaan OTP, hash kata sandi, otorisasi berbasis peran, dan validasi masukan.

## Penulis

Afirdo Ridwan Pakpahan
