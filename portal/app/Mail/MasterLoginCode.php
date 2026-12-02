<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Second-factor code for the master admin panel. Sent synchronously (not
 * queued), matching PasswordResetLink/LowStockAlert — shared hosting has no
 * queue worker.
 */
class MasterLoginCode extends Mailable
{
    public function __construct(
        public string $code,
        public int $expiresMinutes,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your '.config('app.name').' master admin code',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.master-login-code',
            with: [
                'code' => $this->code,
                'expiresMinutes' => $this->expiresMinutes,
            ],
        );
    }
}
