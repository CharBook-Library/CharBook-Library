<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordResetCodeNotification extends Notification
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
        return $this->codeMail('Recupera tu contraseña — CharBook Library', [
            'preheader' => 'Tu código para restablecer tu contraseña. Vence en 20 minutos.',
            'eyebrow' => 'Recuperar contraseña',
            'heading' => 'Restablece tu contraseña',
            'name' => $notifiable->name,
            'intro' => 'Recibimos una solicitud para restablecer la contraseña de tu cuenta. Escribe este código en la página de recuperación para crear una nueva.',
            'code' => $this->code,
            'expiry' => 'Vence en 20 minutos.',
            'note' => 'Si no fuiste tú, ignora este correo: tu contraseña no cambiará.',
        ]);
    }
}
