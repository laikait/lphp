<?php

declare(strict_types=1);

namespace App\Tests\Unit\Observability;

use App\Engine\Observability\TraceContext;
use App\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The traceparent header, read and written as https://www.w3.org/TR/trace-context/ says. */
final class TraceContextTest extends TestCase
{
    private const VALID = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function test_a_valid_header_is_read(): void
    {
        $context = TraceContext::parse(self::VALID);

        self::assertNotNull($context);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $context->traceId);
        self::assertSame('00f067aa0ba902b7', $context->spanId);
        self::assertTrue($context->sampled);
        self::assertNull($context->state);
    }

    public function test_a_header_reads_back_as_it_was_written(): void
    {
        self::assertSame(self::VALID, TraceContext::parse(self::VALID)?->header());
        self::assertSame(
            '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00',
            TraceContext::parse('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00')?->header(),
            'not sampled stays not sampled',
        );
    }

    public function test_surrounding_whitespace_is_tolerated(): void
    {
        self::assertNotNull(TraceContext::parse('  ' . self::VALID . ' '));
    }

    public function test_only_the_sampled_flag_is_kept(): void
    {
        $context = TraceContext::parse('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-ff');

        self::assertNotNull($context);
        self::assertTrue($context->sampled);
        self::assertStringEndsWith('-01', $context->header());
    }

    /** @return array<string, array{string}> */
    public static function invalidHeaders(): array
    {
        return [
            'empty' => [''],
            'uppercase hex' => ['00-4BF92F3577B34DA6A3CE929D0E0E4736-00F067AA0BA902B7-01'],
            'an all-zero trace id' => ['00-00000000000000000000000000000000-00f067aa0ba902b7-01'],
            'an all-zero span id' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'],
            'a short trace id' => ['00-4bf92f3577b34da6a3ce929d0e0e473-00f067aa0ba902b7-01'],
            'a long span id' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b70-01'],
            'version ff' => ['ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
            'version 00 with more after it' => [self::VALID . '-extra'],
            'a newline, which would write a log line of its own' => ["00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01\nERROR forged"],
            'not hex' => ['00-4bf92f3577b34da6a3ce929d0e0e473z-00f067aa0ba902b7-01'],
            'wrong separators' => ['00_4bf92f3577b34da6a3ce929d0e0e4736_00f067aa0ba902b7_01'],
        ];
    }

    #[DataProvider('invalidHeaders')]
    public function test_an_invalid_header_names_no_trace(string $header): void
    {
        self::assertNull(TraceContext::parse($header));
    }

    public function test_no_header_names_no_trace(): void
    {
        self::assertNull(TraceContext::parse(null));
    }

    /** A newer sender may add fields after the four it shares with version 00. */
    public function test_a_future_version_is_read_as_far_as_version_00_goes(): void
    {
        $context = TraceContext::parse('01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-whatever-comes-next');

        self::assertNotNull($context);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $context->traceId);
        self::assertStringStartsWith('00-', $context->header(), 'what is sent on is the version this speaks');
    }

    public function test_a_plausible_tracestate_rides_along(): void
    {
        $context = TraceContext::parse(self::VALID, 'congo=t61rcWkgMzE,rojo=00f067aa0ba902b7');

        self::assertSame('congo=t61rcWkgMzE,rojo=00f067aa0ba902b7', $context?->state);
    }

    /** @return array<string, array{string}> */
    public static function unusableStates(): array
    {
        return [
            'empty' => [''],
            'a newline' => ["congo=t61rcWkgMzE\nERROR forged"],
            'longer than the specification allows' => [\str_repeat('a', 513)],
            'not ASCII' => ['congo=café'],
        ];
    }

    #[DataProvider('unusableStates')]
    public function test_an_unusable_tracestate_is_dropped_but_the_trace_is_kept(string $state): void
    {
        $context = TraceContext::parse(self::VALID, $state);

        self::assertNotNull($context);
        self::assertNull($context->state);
    }

    public function test_a_fresh_context_is_a_valid_new_trace(): void
    {
        $first = TraceContext::fresh();
        $second = TraceContext::fresh();

        self::assertNotSame($first->traceId, $second->traceId);
        self::assertTrue($first->sampled);
        self::assertSame($first->traceId, TraceContext::parse($first->header())?->traceId, 'what it writes, it can read');
    }

    public function test_a_child_is_a_new_span_in_the_same_trace(): void
    {
        $parent = TraceContext::parse('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00', 'congo=t61rcWkgMzE');
        self::assertNotNull($parent);

        $child = $parent->child();

        self::assertSame($parent->traceId, $child->traceId);
        self::assertNotSame($parent->spanId, $child->spanId);
        self::assertSame(16, \strlen($child->spanId));
        self::assertFalse($child->sampled, 'the sampling decision is inherited');
        self::assertSame('congo=t61rcWkgMzE', $child->state);
    }
}
