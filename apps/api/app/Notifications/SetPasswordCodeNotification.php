<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Código para ESTABLECER una contraseña en una cuenta que hoy no tiene ninguna
 * (cuentas creadas con Google). Es distinto de recuperar una contraseña
 * existente: aquí se crea una credencial permanente nueva, así que el código
 * viaja al correo confirmado y nunca se registra en logs.
 */
class SetPasswordCodeNotification extends Notification
{
    use BuildsCodeMail;
    use Queueable;

    public function __construct(public string $code, public int $expiresInMinutes) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->codeMail('Confirma que eres tú para crear tu contraseña — CharBook Library', [
            'preheader' => "Tu código para crear tu contraseña. Vence en {$this->expiresInMinutes} minutos.",
            'eyebrow' => 'Crear contraseña',
            'heading' => 'Confirma que eres tú',
            'name' => $notifiable->name,
            'intro' => 'Se solicitó crear una contraseña para tu cuenta de CharBook, que hasta ahora entra con Google.',
            'code' => $this->code,
            'expiry' => "Vence en {$this->expiresInMinutes} minutos y solo se puede usar una vez.",
            'note' => 'Si no fuiste tú, ignora este correo: tu cuenta seguirá entrando solo con Google. Te recomendamos revisar tus sesiones activas.',
        ]);
    }
}
