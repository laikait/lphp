<?php

declare(strict_types=1);

namespace App\Engine\Mail;

use App\Engine\Filter\FilterEngine;
use App\Engine\Hook\HookEngine;
use App\Engine\Queue\Queue;
use App\Engine\Template\TemplateManager;
use App\Engine\Template\ThemeRegistry;

/**
 * Sends email.
 *
 *     public function __construct(private readonly Mailer $mailer) {}
 *
 *     $this->mailer->send($message);     // now, in this request
 *     $this->mailer->queue($message);    // by a queue worker, later
 *
 * Which transport is configured -- SMTP, sendmail, the log -- is
 * mail.transport's business, not the caller's. A message without a From gets
 * mail.from.
 *
 * **Queue it when a request is waiting.** Talking to an SMTP server takes
 * hundreds of milliseconds and can time out; a password reset page should not.
 * queue() serialises the message -- with its view's data, unrendered -- and a
 * worker sends it with the same code.
 *
 * Extension points, all receiving the Message just before it is built:
 *
 *   mail.message  filter  return a changed Message -- a Bcc added, a subject prefixed
 *   mail.allowed  filter  return false to not send it (a staging server, an unsubscribed address)
 *   mail.sent     hook    the Envelope, after the transport accepted it
 */
final class Mailer
{
    public function __construct(
        private readonly Transport $transport,
        private readonly ?TemplateManager $templates = null,
        private readonly ?Address $from = null,
        private readonly ?FilterEngine $filters = null,
        private readonly ?HookEngine $hooks = null,
        private readonly ?Queue $queue = null,
        /** Switched to the message's theme while a view renders; see render(). */
        private readonly ?ThemeRegistry $themes = null,
    ) {}

    public function transport(): Transport
    {
        return $this->transport;
    }

    /**
     * @return ?string the Message-ID, or null when the mail.allowed filter said no
     *
     * @throws MailException
     */
    public function send(Message $message): ?string
    {
        $message = $this->render($this->pinTheme($message)->withDefaultFrom($this->from));

        if ($this->filters !== null) {
            /** @var Message $message */
            $message = $this->filters->apply('mail.message', $message);

            if ($this->filters->apply('mail.allowed', true, $message) !== true) {
                return null;
            }
        }

        $envelope = MimeBuilder::build($message);
        $this->transport->send($envelope);
        $this->hooks?->do('mail.sent', $envelope);

        return $envelope->messageId;
    }

    /**
     * Send it from a queue worker. The message is checked now -- a missing
     * recipient fails here, not an hour later in a worker.
     *
     * @return string the job id
     */
    public function queue(Message $message, ?string $queue = null, int $delay = 0): string
    {
        if ($message->recipients() === []) {
            throw MailException::noRecipients();
        }

        if ($this->queue === null) {
            throw MailException::noQueue();
        }

        return $this->queue->push(new SendMessageJob($this->pinTheme($message)), $queue, $delay);
    }

    /**
     * Fix the message's theme to the one active now, unless it chose its own.
     *
     * Done when a message is sent or queued, never in the worker: a worker has
     * no request and so no theme, and "sync" and a real queue must send the
     * same email.
     */
    private function pinTheme(Message $message): Message
    {
        return $message->theme === null ? $message->theme($this->themes?->active() ?? '') : $message;
    }

    /**
     * Render the view in the message's theme, if it has one.
     *
     * The page's own theme is given back afterwards for the rest of it. A theme
     * this process does not know -- a worker without that provider -- renders
     * as no theme rather than failing the job.
     */
    private function render(Message $message): Message
    {
        if ($message->view === null || $this->templates === null) {
            return $message;
        }

        $previous = $this->themes?->active();
        $theme = $message->theme ?? '';
        $this->themes?->use($theme !== '' && $this->themes->has($theme) ? $theme : null);

        try {
            $html = $this->templates->render($message->view, $message->viewData);
            $text = $this->templates->exists($message->view . '.text')
                ? $this->templates->render($message->view . '.text', $message->viewData)
                : null;
        } finally {
            $this->themes?->use($previous);
        }

        return $message->rendered($html, $text);
    }
}
