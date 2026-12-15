<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The owner's audit digest (AUD-1, Q-185): each closed day's chain hash and counts, so the owner
 * holds a copy outside Netrex's servers and any later change to the log would show.
 */
final class AuditDigest extends Mailable
{
    /**
     * @param  list<array{date: string, hash: string, audit_count: int, inbox_count: int, support_sessions: int}>  $days
     */
    public function __construct(
        public readonly string $storeName,
        public readonly array $days,
    ) {}

    public function envelope(): Envelope
    {
        $first = $this->days[0]['date'] ?? '';
        $last = $this->days[count($this->days) - 1]['date'] ?? '';

        return new Envelope(subject: "{$this->storeName}: audit digest ".($first === $last ? $first : "{$first} to {$last}"));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.audit-digest');
    }
}
