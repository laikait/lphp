<?php

declare(strict_types=1);

trait PortalLogic
{
    public static function transform(array $rows, array $steps): array
    {
        $output = [];
        foreach ($rows as $row) {
            foreach ($steps as $step) {
                $a = $row[$step['left']];
                $key = $step['right'];
                $b = array_key_exists($key, $row) ? $row[$key] : ltrim($key, '"');
                $op = $step['op'];
                $equal = (string) $a === (string) $b;
                if ($op === 'Keep' || $op === 'Exclude') {
                    if ($equal !== ($op === 'Keep')) {
                        continue 2;
                    }
                    continue;
                }
                $row[$step['out']] = match ($op) {
                    '=', '>', '<' => (match ($op) {
                        '=' => $equal, '>' => $a > $b, '<' => $a < $b,
                    }) ? $step['yes'] : $step['no'],
                    default => !is_numeric($a) || !is_numeric($b) ? null : match ($op) {
                        '+' => $a + $b, '-' => $a - $b, '*' => $a * $b,
                        '/' => (float) $b === 0.0 ? null : $a / $b,
                    },
                };
            }
            $output[] = $row;
        }
        return $output;
    }
}
