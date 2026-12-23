<?php

namespace App\Mail;

use App\Models\TripNotice;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Notice to the people of one outing. Transactional: it's about something they bought, so it has no unsubscribe link. */
class TripNoticeMail extends Mailable
{
    public function __construct(public TripNotice $notice, public string $name) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Aviso sobre tu salida {$this->notice->activity_name}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.trip-notice');
    }
}
