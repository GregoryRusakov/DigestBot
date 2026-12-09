<?php

declare(strict_types=1);

namespace DigestBot\Service\Schedule;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class ScheduleCalculator
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string, mixed> $bot */
    public function dueAt(array $bot, DateTimeImmutable $now): ?int
    {
        $timestamp = $now->getTimestamp();
        if ($bot['schedule_mode'] === 'cron') {
            $zone = new DateTimeZone((string) $bot['timezone']);
            $cron = new CronExpression((string) $bot['cron_expr']);
            $scheduled = $cron->getPreviousRunDate($now, 0, true, $zone->getName())->getTimestamp();
            return $timestamp - $scheduled < 300 ? $scheduled : null;
        }

        $scheduled = $this->intervalAt($bot);
        return $timestamp >= $scheduled ? $scheduled : null;
    }

    /** @param array<string, mixed> $bot */
    public function nextAt(array $bot, DateTimeImmutable $now): int
    {
        if ($bot['schedule_mode'] === 'interval') {
            return $this->intervalAt($bot);
        }

        $zone = new DateTimeZone((string) $bot['timezone']);
        $cron = new CronExpression((string) $bot['cron_expr']);
        $due = $this->dueAt($bot, $now);
        if ($due !== null) {
            $claimed = $this->pdo->prepare('SELECT 1 FROM schedule_claims WHERE bot_id = ? AND scheduled_at = ?');
            $claimed->execute([$bot['id'], $due * 1000]);
            if ($claimed->fetchColumn() === false) {
                return $due;
            }
        }

        return $cron->getNextRunDate($now, 0, false, $zone->getName())->getTimestamp();
    }

    /** @param array<string, mixed> $bot */
    private function intervalAt(array $bot): int
    {
        $interval = (int) $bot['interval_seconds'];
        if ($interval < 60) {
            throw new RuntimeException('Некорректный интервал запуска.');
        }
        $statement = $this->pdo->prepare("SELECT MAX(COALESCE(finished_at, started_at)) FROM runs WHERE bot_id = ? AND trigger = 'schedule'");
        $statement->execute([$bot['id']]);
        $last = $statement->fetchColumn();
        $anchor = $last === false || $last === null ? (int) floor($bot['created_at'] / 1000) : (int) floor($last / 1000);

        return $anchor + $interval;
    }
}
