<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The owners' email after the nightly chain (AUD-1; Q-185, Q-188): each closed day's fingerprint,
 * so the owner holds a copy outside Netrex's servers, and, for stores with the premium activity
 * summary, what happened over those days.
 */
final class AuditDigest extends Mailable
{
    /**
     * @param  list<array{date: string, hash: string}>  $days
     * @param  array<string, int>|null  $activity  null: fingerprints only
     * @param  int  $nameOnlyItems  items sold by name only on these days (CAT-3, Q-215)
     */
    public function __construct(
        public readonly string $storeName,
        public readonly array $days,
        public readonly ?array $activity = null,
        public readonly int $nameOnlyItems = 0,
    ) {}

    public function envelope(): Envelope
    {
        $first = $this->days[0]['date'] ?? '';
        $last = $this->days[count($this->days) - 1]['date'] ?? '';
        $what = $this->activity === null ? 'data fingerprints' : 'activity summary';

        return new Envelope(subject: "{$this->storeName}: {$what} ".($first === $last ? $first : "{$first} to {$last}"));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.audit-digest');
    }

    public static function rupees(int $paisa): string
    {
        return 'Rs '.number_format(intdiv($paisa, 100)).'.'.str_pad((string) abs($paisa % 100), 2, '0', STR_PAD_LEFT);
    }
}
