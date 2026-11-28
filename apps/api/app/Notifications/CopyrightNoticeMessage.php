<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsCodeMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CopyrightNoticeMessage extends Notification
{
    use BuildsCodeMail;
    use Queueable;

    public function __construct(
        public string $subject,
        public string $heading,
        public string $recipientName,
        public string $intro,
        public array $details,
        public string $note,
        public ?string $actionText = null,
        public ?string $actionPath = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->codeMail($this->subject.' — CharBook Library', [
            'replyable' => true,
            'preheader' => $this->heading,
            'eyebrow' => 'Derechos de autor',
            'heading' => $this->heading,
            'name' => $this->recipientName,
            'intro' => $this->intro,
            'details' => $this->details,
            'actionText' => $this->actionText,
            'actionPath' => $this->actionPath,
            'note' => $this->note,
        ]);

        $replyTo = config('legal.owner.email');

        return is_string($replyTo) && $replyTo !== '' ? $message->replyTo($replyTo) : $message;
    }
}
