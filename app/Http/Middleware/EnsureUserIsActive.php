<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menolak permintaan dari akun yang dinonaktifkan Admin.
 *
 * Tanpa middleware ini status suspended hanya diperiksa saat login, sehingga
 * pengguna yang sedang aktif tetap dapat memakai sistem sampai sesinya berakhir.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status === 'suspended') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Akun Anda sedang dinonaktifkan. Silakan hubungi Admin.',
            ], 403);
        }

        return $next($request);
    }
}
