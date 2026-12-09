<?php

declare(strict_types=1);

namespace DigestBot\Service\Schedule;

final class Schedule
{
    public static function intervalSeconds(string $minutes): ?int
    {
        if ($minutes === '' || !ctype_digit($minutes)) {
            return null;
        }
        $normalized = ltrim($minutes, '0');
        $value = filter_var($normalized === '' ? '0' : $normalized, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 5, 'max_range' => intdiv(PHP_INT_MAX, 60)],
        ]);

        return $value === false ? null : $value * 60;
    }

    /** @return array{hour: string, minute: string, days: list<string>}|null */
    public static function fromExpression(?string $expression): ?array
    {
        $parts = preg_split('/\s+/', trim((string) $expression));
        if (count($parts) !== 5 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])
            || (int) $parts[0] > 59 || (int) $parts[1] > 23 || $parts[2] !== '*' || $parts[3] !== '*') {
            return null;
        }

        $days = [];
        if ($parts[4] === '*') {
            $days = ['1', '2', '3', '4', '5', '6', '0'];
        } else {
            foreach (explode(',', $parts[4]) as $part) {
                if (!preg_match('/^([0-7])(?:-([0-7]))?$/', $part, $match)) {
                    return null;
                }
                $first = (int) $match[1];
                $last = isset($match[2]) ? (int) $match[2] : $first;
                if ($last < $first) {
                    return null;
                }
                foreach (range($first, $last) as $day) {
                    $days[] = (string) ($day % 7);
                }
            }
        }

        return ['hour' => $parts[1], 'minute' => $parts[0], 'days' => array_values(array_unique($days))];
    }

    /** @param list<mixed> $days */
    public static function expression(string $hour, string $minute, array $days): ?string
    {
        if (!ctype_digit($hour) || !ctype_digit($minute) || (int) $hour > 23 || (int) $minute > 59 || $days === []) {
            return null;
        }
        foreach ($days as $day) {
            if (!is_string($day) || !in_array($day, ['0', '1', '2', '3', '4', '5', '6'], true)) {
                return null;
            }
        }

        $days = array_values(array_unique($days));
        sort($days);

        return sprintf('%d %d * * %s', (int) $minute, (int) $hour, implode(',', $days));
    }
}
