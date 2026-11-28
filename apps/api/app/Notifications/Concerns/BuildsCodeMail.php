<?php

namespace App\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;

trait BuildsCodeMail
{
    protected function codeMail(string $subject, array $content): MailMessage
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $actionPath = $content['actionPath'] ?? null;
        unset($content['actionPath']);

        return (new MailMessage)
            ->subject($subject)
            ->view(['emails.auth-code', 'emails.auth-code-text'], $content + [
                'code' => null,
                'expiry' => null,
                'details' => [],
                'replyable' => false,
                'actionText' => null,
                'actionUrl' => is_string($actionPath) ? $frontend.$actionPath : null,
                'actionHint' => null,
                'homeUrl' => $frontend,
                'termsUrl' => $frontend.'/terminos',
                'privacyUrl' => $frontend.'/privacidad',
                'year' => now()->year,
            ]);
    }
}
