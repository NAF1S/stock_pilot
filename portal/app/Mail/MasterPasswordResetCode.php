<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * One-time code that authorises a master password reset.
 *
 * Sent synchronously for the same reason as MasterLoginCode.
 */
class MasterPasswordResetCode extends Mailable
{
    public function __construct(
        public string $code,
        public int $expiresMinutes,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your '.config('app.name').' master password',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.master-password-reset-code',
            with: [
                'code' => $this->code,
                'expiresMinutes' => $this->expiresMinutes,
            ],
        );
    }
}
