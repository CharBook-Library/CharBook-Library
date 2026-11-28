<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TwoFactorEmailCodeNotification extends Notification
{
    use BuildsCodeMail;
    use Queueable;

    public function __construct(public string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->codeMail('Código de seguridad — CharBook Library', [
            'preheader' => 'Tu código de seguridad de CharBook. Vence en 10 minutos.',
            'eyebrow' => 'Código de seguridad',
            'heading' => 'Confirma que eres tú',
            'name' => $notifiable->name,
            'intro' => 'Usa este código para iniciar sesión o confirmar una acción de seguridad en tu cuenta.',
            'code' => $this->code,
            'expiry' => 'Vence en 10 minutos.',
            'note' => 'Si no pediste este código, alguien podría conocer tu contraseña: cámbiala cuanto antes.',
        ]);
    }
}
