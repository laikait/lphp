<?php

declare(strict_types=1);

namespace App\Engine\Observability;

/**
 * A position in a W3C trace: which distributed trace, and which span in it.
 *
 * This is what the `traceparent` and `tracestate` headers carry
 * (https://www.w3.org/TR/trace-context/), and it is what lets a request here,
 * the service that called it and the services it calls show up in one trace in
 * whatever collects them -- an OpenTelemetry collector, Jaeger, Tempo, a vendor.
 *
 *     traceparent: 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01
 *                  |  |                                |                |
 *                  |  trace id, 32 hex                 span id, 16 hex  flags (01 = sampled)
 *                  version
 *
 * It sits beside the framework's own ids rather than replacing them. A trace's
 * id and correlation id are what this application's log and X-Request-Id have
 * always used, and they keep meaning what they meant; the trace id and span id
 * here are the standard's, for joining up with everybody else.
 *
 * **Parsing is strict**, because the header comes from outside and both ids end
 * up in every log line: lowercase hex of exactly the right length, neither id all
 * zeros, as the specification requires. Anything else is treated as absent, and
 * the work starts a trace of its own -- the same answer the specification gives.
 */
final class TraceContext
{
    public const HEADER = 'traceparent';

    public const STATE_HEADER = 'tracestate';

    private const VERSION = '00';

    private const FLAG_SAMPLED = 0x01;

    /** The specification's limit on tracestate; longer is dropped rather than cut. */
    private const MAX_STATE_LENGTH = 512;

    private function __construct(
        /** 32 lowercase hex characters, never all zeros. */
        public readonly string $traceId,
        /** 16 lowercase hex characters, never all zeros. */
        public readonly string $spanId,
        public readonly bool $sampled = true,
        /** Vendor-specific data that rides along unchanged; null when there is none. */
        public readonly ?string $state = null,
    ) {}

    /** The start of a new trace, sampled. */
    public static function fresh(): self
    {
        return new self(self::randomId(16), self::randomId(8));
    }

    /**
     * The context a traceparent header names, or null when it names none.
     *
     * A version this does not know is read as far as version 00 goes, as the
     * specification asks -- a newer sender may append fields, but may not move
     * the ones that are there. Version ff is invalid by definition.
     */
    public static function parse(?string $traceparent, ?string $tracestate = null): ?self
    {
        if ($traceparent === null) {
            return null;
        }

        $traceparent = \trim($traceparent);

        if (\preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/', $traceparent, $parts) !== 1) {
            return null;
        }

        [, $version, $traceId, $spanId, $flags] = $parts;
        $rest = $parts[5] ?? '';

        if ($version === 'ff' || ($version === self::VERSION && $rest !== '')) {
            return null;
        }

        if (\trim($traceId, '0') === '' || \trim($spanId, '0') === '') {
            return null;
        }

        return new self($traceId, $spanId, (\hexdec($flags) & self::FLAG_SAMPLED) !== 0, self::state($tracestate));
    }

    /** A new span in the same trace, with the same sampling decision and state. */
    public function child(): self
    {
        return new self($this->traceId, self::randomId(8), $this->sampled, $this->state);
    }

    /** The traceparent header naming this span, for a call made from inside it. */
    public function header(): string
    {
        return \sprintf('%s-%s-%s-%02x', self::VERSION, $this->traceId, $this->spanId, $this->sampled ? self::FLAG_SAMPLED : 0);
    }

    /**
     * Keep a tracestate only if it could be one: printable ASCII, no longer than
     * the specification allows. Its members are vendors' business and are not
     * checked one by one; this is about what may reach a log line and another
     * service's headers.
     */
    private static function state(?string $tracestate): ?string
    {
        if ($tracestate === null) {
            return null;
        }

        $tracestate = \trim($tracestate);

        if ($tracestate === '' || \strlen($tracestate) > self::MAX_STATE_LENGTH || \preg_match('/^[\x20-\x7e]+$/', $tracestate) !== 1) {
            return null;
        }

        return $tracestate;
    }

    /** @param int<1, max> $bytes */
    private static function randomId(int $bytes): string
    {
        do {
            $id = \bin2hex(\random_bytes($bytes));
        } while (\trim($id, '0') === '');

        return $id;
    }
}
