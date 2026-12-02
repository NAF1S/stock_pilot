<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Confirmation sent after the master password actually changes.
 *
 * Deliberately not a "click here if this wasn't you" link: the password has
 * already changed, so the useful instruction is the recovery command.
 */
class MasterPasswordChanged extends Mailable
{
    public function __construct(
        public string $changedAt,
        public ?string $ip = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your '.config('app.name').' master password was changed',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.master-password-changed',
            with: [
                'changedAt' => $this->changedAt,
                'ip' => $this->ip,
            ],
        );
    }
}
