<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AgentPasswordUpdatedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $agent,
        public string $plainPassword
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'EasyTax Agent Portal: Your Password Has Been Updated ('.$this->agent->agent_code.')',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.agent_password_updated',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
