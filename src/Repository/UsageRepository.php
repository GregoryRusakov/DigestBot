<?php

declare(strict_types=1);

namespace DigestBot\Repository;

use PDO;
use Psr\Log\LoggerInterface;
use Throwable;

final class UsageRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function record(string $type): void
    {
        try {
            $statement = $this->pdo->prepare('INSERT INTO usage_events (type, created_at) VALUES (?, ?)');
            $statement->execute([$type, (int) (microtime(true) * 1000)]);
        } catch (Throwable $e) {
            $this->logger?->error('Не удалось записать событие для счётчика', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{gigachat_request: int, telegram_message: int} */
    public function countBetween(int $from, int $to): array
    {
        $counts = ['gigachat_request' => 0, 'telegram_message' => 0];
        $statement = $this->pdo->prepare('SELECT type, COUNT(*) AS total FROM usage_events WHERE created_at >= ? AND created_at < ? GROUP BY type');
        $statement->execute([$from, $to]);
        foreach ($statement->fetchAll() as $row) {
            if (array_key_exists($row['type'], $counts)) {
                $counts[$row['type']] = (int) $row['total'];
            }
        }

        return $counts;
    }
}
