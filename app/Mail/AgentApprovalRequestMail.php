<?php

namespace App\Mail;

use App\Models\AgentRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AgentApprovalRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public AgentRequest $agentRequest,
        public string $reviewUrl
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'New Agent Registration Pending Approval: '.$this->agentRequest->name,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.agent_approval_request',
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
