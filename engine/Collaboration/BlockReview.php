<?php

declare(strict_types=1);

namespace App\Engine\Collaboration;

use App\Engine\Http\HttpException;
use App\Engine\Presentation\RichText;

/** A decision selects server-held blocks, never reviewer-supplied replacement HTML. */
final class BlockReview
{
    /** @return list<string> */
    private static function blocks(string $html): array
    {
        $doc = new \DOMDocument();
        $doc->loadHTML('<!doctype html><meta charset="utf-8"><body>' . $html . '</body>', \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING);
        $blocks = [];
        foreach ($doc->getElementsByTagName('body')->item(0)->childNodes ?? [] as $node) {
            $blocks[] = (string) $doc->saveHTML($node);
        }
        return $blocks;
    }

    /** @return list<array{before:string,after:string}> */
    public static function pairs(string $base, string $proposal): array
    {
        $left = self::blocks($base);
        $right = self::blocks($proposal);
        $pairs = [];
        $i = $j = 0;
        while (isset($left[$i]) || isset($right[$j])) {
            $a = $left[$i] ?? '';
            $b = $right[$j] ?? '';
            if ($a !== $b && $a !== '' && $b !== '') {
                // Look ahead for the next unchanged block after insertions or deletions.
                for ($step = 1; $step <= 16; ++$step) {
                    if (($left[$i + $step] ?? null) === ($right[$j + $step] ?? null)) {
                        break;
                    }
                    if (($left[$i + $step] ?? null) === $b) {
                        $b = '';
                        break;
                    }
                    if (($right[$j + $step] ?? null) === $a) {
                        $a = '';
                        break;
                    }
                }
            }
            $pairs[] = ['before' => $a, 'after' => $b];
            $i += (int) ($a !== '');
            $j += (int) ($b !== '');
        }
        return $pairs;
    }

    public static function select(string $base, string $proposal, mixed $choices): string
    {
        $pairs = self::pairs($base, $proposal);
        if (!\is_string($choices) || !\preg_match('/^[01]+$/D', $choices) || \strlen($choices) !== \count($pairs)) {
            throw new HttpException(422, 'Review each changed block.');
        }
        $html = '';
        foreach ($pairs as $index => $pair) {
            $html .= $pair[$choices[$index] === '1' ? 'after' : 'before'];
        }
        if (\strlen($html) > 1048576) {
            throw new HttpException(422, 'The combined revision exceeds 1 MB.');
        }
        return RichText::clean($html);
    }
}
