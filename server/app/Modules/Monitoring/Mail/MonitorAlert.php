<?php

namespace App\Modules\Monitoring\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * One `monitor:check` run's news for Netrex operations (REC-5, Q-206): failures that started,
 * failures still going after the repeat interval, and failures that cleared. Each is key => message.
 */
final class MonitorAlert extends Mailable
{
    /**
     * @param  array<string, string>  $started
     * @param  array<string, string>  $ongoing
     * @param  array<string, string>  $cleared
     */
    public function __construct(
        public readonly array $started,
        public readonly array $ongoing,
        public readonly array $cleared,
        public readonly string $appName,
    ) {}

    public function envelope(): Envelope
    {
        $failing = count($this->started) + count($this->ongoing);

        return new Envelope(subject: $failing > 0
            ? "[{$this->appName}] ALERT: {$failing} check(s) failing"
            : "[{$this->appName}] Cleared: ".count($this->cleared).' check(s) back to normal');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.monitor-alert');
    }
}
