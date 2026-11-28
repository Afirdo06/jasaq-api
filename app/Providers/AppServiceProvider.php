<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Point password-reset emails at the SPA's reset page instead of the API's own domain.
        ResetPassword::createUrlUsing(function ($user, string $token) {
            $email = urlencode($user->email);
            return rtrim(config('app.frontend_url'), '/') . "/reset-password?token={$token}&email={$email}";
        });
    }
}
