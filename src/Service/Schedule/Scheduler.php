<?php

declare(strict_types=1);

namespace DigestBot\Service\Schedule;

use DateTimeImmutable;
use DigestBot\Repository\AuditRepository;
use PDO;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

final class Scheduler
{
    public function __construct(private readonly PDO $pdo, private readonly string $locksDirectory)
    {
    }

    /** @param callable(array<string, mixed>): void $execute */
    public function tick(DateTimeImmutable $now, callable $execute): int
    {
        if (!is_dir($this->locksDirectory) && !mkdir($this->locksDirectory, 0775, true) && !is_dir($this->locksDirectory)) {
            throw new RuntimeException('Не удалось создать каталог блокировок.');
        }

        $bots = $this->pdo->query("SELECT * FROM bots WHERE enabled = 1 AND deleted_at IS NULL AND schedule_mode IN ('cron', 'interval')")->fetchAll();
        $calculator = new ScheduleCalculator($this->pdo);
        $count = 0;
        foreach ($bots as $bot) {
            try {
                $scheduled = $calculator->dueAt($bot, $now);
                if ($scheduled === null) {
                    continue;
                }
                $lock = fopen($this->locksDirectory . '/bot-' . hash('sha256', (string) $bot['id']) . '.lock', 'c');
                if ($lock === false) {
                    throw new RuntimeException('Не удалось открыть блокировку бота.');
                }
                try {
                    if (!flock($lock, LOCK_EX | LOCK_NB)) {
                        continue;
                    }
                    $id = Uuid::uuid4()->toString();
                    $started = (int) (microtime(true) * 1000);
                    $this->pdo->beginTransaction();
                    try {
                        $claim = $this->pdo->prepare('INSERT OR IGNORE INTO schedule_claims (bot_id, scheduled_at) VALUES (?, ?)');
                        $claim->execute([$bot['id'], $scheduled * 1000]);
                        if ($claim->rowCount() === 0) {
                            $this->pdo->rollBack();
                            continue;
                        }
                        $insert = $this->pdo->prepare("INSERT INTO runs (id, bot_id, trigger, status, scheduled_at, started_at, created_at) VALUES (?, ?, 'schedule', 'running', ?, ?, ?)");
                        $insert->execute([$id, $bot['id'], $scheduled * 1000, $started, $started]);
                        $this->pdo->commit();
                    } catch (Throwable $e) {
                        if ($this->pdo->inTransaction()) {
                            $this->pdo->rollBack();
                        }
                        throw $e;
                    }
                    $count++;
                    try {
                        $execute($bot);
                        $finish = $this->pdo->prepare("UPDATE runs SET status = 'success', finished_at = ?, duration_ms = ? WHERE id = ?");
                        $end = (int) (microtime(true) * 1000);
                        $finish->execute([$end, $end - $started, $id]);
                        $this->pdo->prepare('UPDATE bots SET last_run_at = ? WHERE id = ?')->execute([$started, $bot['id']]);
                    } catch (Throwable $e) {
                        $end = (int) (microtime(true) * 1000);
                        $finish = $this->pdo->prepare("UPDATE runs SET status = 'failed', finished_at = ?, duration_ms = ?, error_message = ? WHERE id = ?");
                        $finish->execute([$end, $end - $started, $e->getMessage(), $id]);
                        $this->recordFailure($bot, $e);
                        fwrite(STDERR, sprintf("Бот %s: %s\n", $bot['name'], $e->getMessage()));
                    }
                } finally {
                    fclose($lock);
                }
            } catch (Throwable $e) {
                $this->recordFailure($bot, $e);
                fwrite(STDERR, sprintf("Расписание бота %s: %s\n", $bot['name'], $e->getMessage()));
            }
        }
        return $count;
    }

    /** @param array<string, mixed> $bot */
    private function recordFailure(array $bot, Throwable $error): void
    {
        try {
            (new AuditRepository($this->pdo))->log(null, 'run.failed', 'bot', (string) $bot['id'], [
                'trigger' => 'schedule',
                'error' => $error->getMessage(),
            ]);
        } catch (Throwable $loggingError) {
            fwrite(STDERR, sprintf("Не удалось записать ошибку в журнал: %s\n", $loggingError->getMessage()));
        }
    }

}
