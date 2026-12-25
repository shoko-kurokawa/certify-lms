<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\NotificationType;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class InteractionNotificationMail extends Mailable
{
    public function __construct(public readonly NotificationType $notificationType) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Certify LMS：'.$this->notificationType->title());
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.interaction-notification',
            with: [
                'messageText' => $this->notificationType->message(),
                'notificationUrl' => route('notifications.index'),
            ],
        );
    }
}
