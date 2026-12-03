<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Generic supply-network notification.
 *
 * The business event is already committed when this is sent (it is drained from
 * the outbox), so a mail failure must never imply the order or stock change
 * failed. It is sent synchronously, matching the rest of this app, so shared
 * hosting needs no queue worker.
 */
class SupplyNetworkNotice extends Mailable
{
    /**
     * @param  list<array{label: string, value: string}>  $rows
     */
    public function __construct(
        public string $subjectLine,
        public string $heading,
        public string $intro,
        public array $rows = [],
        public ?string $url = null,
        public string $actionLabel = 'Open StockPilot',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.supply-network-notice',
            with: [
                'heading' => $this->heading,
                'intro' => $this->intro,
                'rows' => $this->rows,
                'url' => $this->url,
                'actionLabel' => $this->actionLabel,
            ],
        );
    }
}
