<?php

declare(strict_types=1);

namespace DigestBot\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final class AuditRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function category(string $action): string
    {
        return match (true) {
            str_starts_with($action, 'auth.') => 'login',
            $action === 'bot.run', str_starts_with($action, 'run.') => 'ai',
            $action === 'bot.digest_sent', $action === 'bot.telegram_test_sent', str_starts_with($action, 'telegram.') => 'send',
            default => 'change',
        };
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    public function log(
        ?string $userId,
        string $action,
        ?string $entity = null,
        ?string $entityId = null,
        ?array $payload = null,
        ?string $ip = null,
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO audit_log (id, user_id, action, entity, entity_id, payload, ip, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $statement->execute([
            Uuid::uuid4()->toString(),
            $userId,
            $action,
            $entity,
            $entityId,
            $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE),
            $ip,
            (int) (microtime(true) * 1000),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function search(?string $userId, string $category, ?int $from, ?int $to, int $limit, int $offset, ?string $botId = null): array
    {
        $where = $this->where($userId, $category, $from, $to, $botId);

        $statement = $this->pdo->prepare(
            'SELECT a.*, u.username
             FROM audit_log a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE ' . $where['sql'] . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT ? OFFSET ?'
        );

        $index = 1;
        foreach ($where['params'] as $value) {
            $statement->bindValue($index++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue($index++, $limit, PDO::PARAM_INT);
        $statement->bindValue($index, $offset, PDO::PARAM_INT);

        $statement->execute();

        return $statement->fetchAll();
    }

    public function countFiltered(?string $userId, string $category, ?int $from, ?int $to, ?string $botId = null): int
    {
        $where = $this->where($userId, $category, $from, $to, $botId);

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM audit_log a WHERE ' . $where['sql']);
        $statement->execute($where['params']);

        return (int) $statement->fetchColumn();
    }

    public function deleteFiltered(?string $userId, string $category, ?string $botId = null): int
    {
        $where = $this->where($userId, $category, null, null, $botId);
        $statement = $this->pdo->prepare('DELETE FROM audit_log AS a WHERE ' . $where['sql']);
        $statement->execute($where['params']);

        return $statement->rowCount();
    }

    /**
     * @return array{sql: string, params: list<int|string>}
     */
    private function where(?string $userId, string $category, ?int $from = null, ?int $to = null, ?string $botId = null): array
    {
        $conditions = ['1 = 1'];
        $params = [];

        if ($botId !== null) {
            $conditions[] = "a.entity = 'bot' AND a.entity_id = ?";
            $params[] = $botId;
        }

        if ($userId !== null && $userId !== '') {
            $conditions[] = 'a.user_id = ?';
            $params[] = $userId;
        }

        if ($from !== null && $to !== null) {
            $conditions[] = 'a.created_at >= ? AND a.created_at < ?';
            $params[] = $from;
            $params[] = $to;
        }

        if ($category === 'login') {
            $conditions[] = "a.action LIKE 'auth.%'";
        } elseif ($category === 'change') {
            $conditions[] = "(a.action LIKE '%.created' OR a.action LIKE '%.updated' OR a.action LIKE '%.deleted'
                OR a.action LIKE '%.enabled' OR a.action LIKE '%.disabled' OR a.action LIKE '%.duplicated')";
        } elseif ($category === 'ai') {
            $conditions[] = "(a.action = 'bot.run' OR a.action LIKE 'run.%')";
        } elseif ($category === 'send') {
            $conditions[] = "(a.action IN ('bot.digest_sent', 'bot.telegram_test_sent') OR a.action LIKE 'telegram.%')";
        }

        return ['sql' => implode(' AND ', $conditions), 'params' => $params];
    }
}
