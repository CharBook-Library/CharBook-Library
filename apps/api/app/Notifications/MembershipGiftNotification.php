<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use App\Services\ManualEntitlementService;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MembershipGiftNotification extends Notification
{
    use BuildsCodeMail;
    use Queueable;

    public const GRANTED = 'granted';

    public const REVOKED = 'revoked';

    public function __construct(
        public string $event,
        public string $plan,
        public CarbonInterface $endsAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $planName = ManualEntitlementService::planLabel($this->plan);

        if ($this->event === self::REVOKED) {
            return $this->codeMail("Tu regalo de {$planName} terminó — CharBook Library", [
                'preheader' => "Tu acceso de regalo a {$planName} se retiró.",
                'eyebrow' => 'Regalo de membresía',
                'heading' => "Tu regalo de {$planName} terminó",
                'name' => $notifiable->name,
                'intro' => "El regalo de {$planName} que tenías en CharBook Library se retiró antes de su fecha de fin. Si tienes una suscripción pagada, sigue activa igual que antes.",
                'details' => [
                    ['Plan', $planName],
                    ['Estado', 'Retirado'],
                ],
                'actionText' => 'Ver mi membresía',
                'actionPath' => '/ajustes/suscripciones',
                'note' => 'Si crees que se trata de un error, escríbenos desde la página de contacto.',
            ]);
        }

        $date = ManualEntitlementService::formatDate($this->endsAt);

        return $this->codeMail("Te regalamos {$planName} — CharBook Library", [
            'preheader' => "Disfruta {$planName} sin costo hasta el {$date}.",
            'eyebrow' => 'Regalo de membresía',
            'heading' => "Tienes {$planName} de regalo",
            'name' => $notifiable->name,
            'intro' => "El equipo de CharBook Library te regaló el plan {$planName}. No se te cobrará nada y no necesitas registrar ninguna tarjeta.",
            'details' => [
                ['Plan', $planName],
                ['Válido hasta', $date],
            ],
            'actionText' => 'Ver mi membresía',
            'actionPath' => '/ajustes/suscripciones',
            'actionHint' => 'Si quieres conservar el plan después del regalo, puedes suscribirte cuando quieras.',
            'note' => 'El regalo no se renueva ni genera cobros. Al terminar, tu cuenta vuelve a su plan anterior automáticamente.',
        ]);
    }
}
