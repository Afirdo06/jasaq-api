<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationOtp extends Notification
{
    use Queueable;

    public function __construct(private readonly string $code)
    {
        //
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Kode Verifikasi Email JASAQ')
            ->greeting('Halo, ' . $notifiable->name . '!')
            ->line('Gunakan kode berikut untuk memverifikasi email akun JASAQ kamu:')
            ->line(new \Illuminate\Support\HtmlString('<h2 style="letter-spacing: 4px; text-align: center;">' . $this->code . '</h2>'))
            ->line('Kode ini berlaku selama 10 menit.')
            ->line('Jika kamu tidak merasa mendaftar di JASAQ, abaikan email ini.');
    }
}
