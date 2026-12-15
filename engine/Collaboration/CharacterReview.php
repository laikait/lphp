<?php

declare(strict_types=1);

namespace App\Engine\Collaboration;

use App\Engine\Http\HttpException;
use App\Engine\Presentation\RichText;

/** Keep markup fixed and let reviewers choose only server-held graphemes. */
final class CharacterReview
{
    /** @return array{characters:list<array{before:string,after:string,context:string}>,content:string} */
    public static function review(string $base, string $proposal, mixed $choices = null): array
    {
        $invalid = new HttpException(422, 'Use block review for formatting changes or large edits.');
        if (\strlen($base) + \strlen($proposal) > 131072 || ($choices !== null && (!\is_string($choices) || !\preg_match('/^[01]+$/D', $choices)))) {
            throw $invalid;
        }
        $parse = static function (string $html): array {
            $doc = new \DOMDocument();
            $doc->loadHTML('<!doctype html><meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $nodes = [];
            foreach ((new \DOMXPath($doc))->query('//body//text()') ?: [] as $node) {
                $nodes[] = [$node, $node->textContent ?? ''];
                $node->nodeValue = '#';
            }
            return [$doc, $nodes];
        };
        [$doc, $left] = $parse($base);
        [$other, $right] = $parse($proposal);
        if ($doc->saveHTML() !== $other->saveHTML() || \count($left) !== \count($right)) {
            throw $invalid;
        }
        $changes = [];
        foreach ($left as $index => [$node, $before]) {
            $after = $right[$index][1];
            \preg_match_all('/\X/u', $before, $a);
            \preg_match_all('/\X/u', $after, $b);
            $a = $a[0];
            $b = $b[0];
            $i = $j = 0;
            $value = '';
            while (isset($a[$i]) || isset($b[$j])) {
                $x = $a[$i] ?? '';
                $y = $b[$j] ?? '';
                if ($x === $y) {
                    $value .= $x;
                } else {
                    for ($step = 1; $step <= 32 && $x !== '' && $y !== ''; ++$step) {
                        if (($a[$i + $step] ?? null) === $y) {
                            $y = '';
                            break;
                        }
                        if (($b[$j + $step] ?? null) === $x) {
                            $x = '';
                            break;
                        }
                        if (($a[$i + $step] ?? null) === ($b[$j + $step] ?? null)) {
                            break;
                        }
                    }
                    $n = \count($changes);
                    if ($n >= 1000) {
                        throw $invalid;
                    }
                    $changes[] = ['before' => $x, 'after' => $y, 'context' => \implode('', \array_slice($a, \max(0, $i - 12), \min(12, $i)))];
                    $value .= ($choices[$n] ?? '1') === '1' ? $y : $x;
                }
                $i += (int) ($x !== '');
                $j += (int) ($y !== '');
            }
            $node->nodeValue = $value;
        }
        if (!$changes || ($choices !== null && \strlen($choices) !== \count($changes))) {
            throw $invalid;
        }
        $html = '';
        foreach ($doc->getElementsByTagName('body')->item(0)->childNodes ?? [] as $child) {
            $html .= $doc->saveHTML($child);
        }
        $content = match (true) {
            $choices === null, !\str_contains($choices, '0') => $proposal,
            !\str_contains($choices, '1') => $base,
            default => RichText::clean($html),
        };
        return ['characters' => $changes, 'content' => $content];
    }
}
