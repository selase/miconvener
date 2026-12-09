<?php

declare(strict_types=1);

namespace App\Mail\Events;

use App\Mail\Concerns\BrandedForTenant;
use App\Models\Event;
use App\Models\EventRegistration;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class EventApplicationCompletionRequested extends Mailable
{
    use BrandedForTenant;
    use Queueable;
    use SerializesModels;

    public function __construct(public EventRegistration $registration, public string $completionUrl) {}

    public function envelope(): Envelope
    {
        return $this->brandedEnvelope('Complete your application for '.$this->registration->event->name);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.events.application-completion-requested');
    }

    protected function brandingEvent(): ?Event
    {
        return $this->registration->event;
    }
}
