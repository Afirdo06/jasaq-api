<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        /*
        |----------------------------------------------------------------------
        | Seed Core Accounts (Admin only + demo buyer)
        | Seller accounts should only exist after going through verification.
        |----------------------------------------------------------------------
        */
        $admin = User::firstOrCreate(
            ['email' => 'admin@jasaq.com'],
            [
                'name'     => 'Admin JASAQ',
                'username' => 'admin_jasaq',
                'password' => Hash::make('password'),
                'role'     => 'admin',
            ]
        );

        $buyer = User::firstOrCreate(
            ['email' => 'buyer@jasaq.com'],
            [
                'name'     => 'Demo Buyer',
                'username' => 'demo_buyer',
                'password' => Hash::make('password'),
                'role'     => 'buyer',
            ]
        );

        /*
        |----------------------------------------------------------------------
        | Seed Service Categories (Digital Marketplace)
        |----------------------------------------------------------------------
        */
        $categories = [
            ['name' => 'Desain Grafis',         'slug' => 'desain-grafis',         'icon' => '🎨', 'description' => 'Logo, banner, ilustrasi, dan desain visual lainnya.'],
            ['name' => 'Pengembangan Web',       'slug' => 'pengembangan-web',      'icon' => '💻', 'description' => 'Website, landing page, web app, dan API.'],
            ['name' => 'Video & Animasi',        'slug' => 'video-animasi',         'icon' => '🎬', 'description' => 'Editing video, motion graphics, dan animasi 2D/3D.'],
            ['name' => 'Penulisan & Konten',     'slug' => 'penulisan-konten',      'icon' => '✍️', 'description' => 'Artikel, copywriting, press release, dan penerjemahan.'],
            ['name' => 'Pemasaran Digital',      'slug' => 'pemasaran-digital',     'icon' => '📣', 'description' => 'SEO, social media, iklan digital, dan strategi konten.'],
            ['name' => 'Musik & Audio',          'slug' => 'musik-audio',           'icon' => '🎵', 'description' => 'Produksi musik, voice over, dan sound design.'],
            ['name' => 'Pemrograman & Tech',     'slug' => 'pemrograman-tech',      'icon' => '⚙️', 'description' => 'Aplikasi mobile, otomasi, dan solusi teknis lainnya.'],
            ['name' => 'Bisnis & Konsultasi',    'slug' => 'bisnis-konsultasi',     'icon' => '📊', 'description' => 'Riset pasar, strategi bisnis, dan konsultasi manajemen.'],
            ['name' => 'Foto & Editing',          'slug' => 'foto-editing',          'icon' => '📷', 'description' => 'Retouching foto, editing produk, dan photography.'],
            ['name' => 'AI & Machine Learning',  'slug' => 'ai-machine-learning',   'icon' => '🤖', 'description' => 'Model AI, scraping data, dan automasi cerdas.'],
        ];

        foreach ($categories as $cat) {
            Category::firstOrCreate(['slug' => $cat['slug']], $cat);
        }
    }
}
