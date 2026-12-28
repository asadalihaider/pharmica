<?php

namespace App\Mail;

use App\Modules\Users\StorePasswords;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The link an owner locked out of the store sets a new password with (PRM-1, Q-262). Encrypted while it waits in the queue. */
final class PasswordLink extends Mailable implements ShouldBeEncrypted
{
    public function __construct(
        public readonly string $storeName,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->storeName}: set a new password");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-link', with: ['minutes' => StorePasswords::LINK_MINUTES]);
    }
}
