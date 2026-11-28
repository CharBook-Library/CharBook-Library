<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VerifyEmailCodeNotification extends Notification
{
    use BuildsCodeMail;
    use Queueable;

    public function __construct(public string $code, public int $expiresInMinutes = 30) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->codeMail('Confirma tu correo — CharBook Library', [
            'preheader' => "Tu código para verificar tu correo. Vence en {$this->expiresInMinutes} minutos.",
            'eyebrow' => 'Verificación de correo',
            'heading' => 'Confirma tu correo',
            'name' => $notifiable->name,
            'intro' => 'Usa este código para confirmar que esta dirección es tuya y activar todas las funciones de tu cuenta.',
            'code' => $this->code,
            'expiry' => "Vence en {$this->expiresInMinutes} minutos y solo funciona una vez.",
            'actionText' => 'Ir a verificar mi correo',
            'actionPath' => '/ajustes/seguridad#verificar-correo',
            'actionHint' => 'Escribe el código en Ajustes › Seguridad.',
            'note' => '¿No creaste una cuenta en CharBook? Ignora este correo: sin este código tu dirección no quedará verificada.',
        ]);
    }
}
