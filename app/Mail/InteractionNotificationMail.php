<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\NotificationType;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class InteractionNotificationMail extends Mailable
{
    public function __construct(
        public readonly NotificationType $notificationType,
        public readonly ?string $title = null,
        public readonly ?string $body = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Certify LMS：'.($this->title ?? $this->notificationType->title()));
    }

    public function content(): Content
    {
        if ($this->body !== null) {
            return new Content(view: 'emails.announcement', with: [
                'announcementTitle' => $this->title ?? $this->notificationType->title(),
                'messageText' => $this->body,
                'notificationUrl' => route('notifications.index'),
            ]);
        }

        return new Content(
            markdown: 'emails.interaction-notification',
            with: [
                'messageText' => $this->notificationType->message(),
                'notificationUrl' => route('notifications.index'),
            ],
        );
    }
}
