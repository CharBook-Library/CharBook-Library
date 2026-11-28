<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SubscriptionRenewalReminderNotification extends Notification
{
    use BuildsCodeMail;
    use Queueable;

    public function __construct(
        public string $planName,
        public CarbonInterface $renewsAt,
        public float $priceUsd,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $date = $this->renewsAt->copy()->setTimezone((string) config('legal.timezone', 'America/Mexico_City'))->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
        $price = 'US$'.number_format($this->priceUsd, 2);

        return $this->codeMail("Tu plan {$this->planName} se renueva el {$date} — CharBook Library", [
            'preheader' => "Se cobrarán {$price} el {$date}. Puedes cancelar antes sin penalización.",
            'eyebrow' => 'Aviso de renovación',
            'heading' => "Tu plan {$this->planName} se renueva pronto",
            'name' => $notifiable->name,
            'intro' => "Tu suscripción se renueva automáticamente. Si no haces nada, el cargo se hará en la fecha indicada con la tarjeta que registraste en Stripe.",
            'details' => [
                ['Plan', $this->planName],
                ['Fecha del cargo', $date],
                ['Monto', "{$price} al mes"],
            ],
            'actionText' => 'Revisar o cancelar mi plan',
            'actionPath' => '/ajustes/suscripciones',
            'actionHint' => 'Si cancelas antes de la fecha, no se cobra y conservas los beneficios hasta el final del mes pagado.',
            'note' => 'Te enviamos este aviso al menos 5 días antes de cada renovación. Tu banco puede convertir el cargo a tu moneda.',
        ]);
    }
}
