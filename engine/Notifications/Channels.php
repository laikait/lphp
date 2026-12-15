<?php

declare(strict_types=1);

namespace App\Engine\Notifications;

use App\Engine\Mail\Mailer;
use App\Engine\Mail\Message;
use App\Engine\Realtime\Events;
use App\Engine\Realtime\Gateway;

final class Channels
{
    public function __construct(private Mailer $mail, private Gateway $gateway, private Events $events) {}

    public function email(string $to, string $title, string $message): void
    {
        $this->mail->send(Message::create()->to($to)->subject($title)->text($message));
    }

    public function sms(string $to, string $message): void
    {
        $this->gateway->send('sms', \compact('to', 'message'));
    }

    public function webhook(string $recipient, string $title, string $message): void
    {
        $this->gateway->send('webhook', \compact('recipient', 'title', 'message'));
    }

    public function realtime(string $channel, string $title, string $message): void
    {
        $this->events->broadcast($channel, 'notification', \compact('title', 'message'));
    }
}
