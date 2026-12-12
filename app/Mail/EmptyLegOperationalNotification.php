<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class EmptyLegOperationalNotification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $title, public readonly string $message) {}

    public function build(): static
    {
        return $this->subject($this->title)
            ->view('emails.empty_legs.notification')
            ->with(['title' => $this->title, 'message' => $this->message]);
    }
}
