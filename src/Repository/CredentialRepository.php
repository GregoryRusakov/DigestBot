<?php

declare(strict_types=1);

namespace DigestBot\Repository;

use PDO;
use Ramsey\Uuid\Uuid;
use DigestBot\Security\Crypto;

final class CredentialRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Crypto $crypto,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(?string $type = null): array
    {
        if ($type === null) {
            return $this->pdo->query('SELECT * FROM credentials ORDER BY type, name')->fetchAll();
        }

        $statement = $this->pdo->prepare('SELECT * FROM credentials WHERE type = ? ORDER BY name');
        $statement->execute([$type]);

        return $statement->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM credentials WHERE id = ? LIMIT 1');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function create(string $type, string $name, array $payload, ?string $gigachatModel = null): string
    {
        $id = Uuid::uuid4()->toString();
        $now = (int) (microtime(true) * 1000);

        $sql = $gigachatModel === null
            ? 'INSERT INTO credentials (id, type, name, payload_enc, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
            : 'INSERT INTO credentials (id, type, name, payload_enc, created_at, updated_at, gigachat_model) VALUES (?, ?, ?, ?, ?, ?, ?)';
        $statement = $this->pdo->prepare($sql);
        $statement->bindValue(1, $id);
        $statement->bindValue(2, $type);
        $statement->bindValue(3, $name);
        $statement->bindValue(4, $this->crypto->encrypt($payload), PDO::PARAM_LOB);
        $statement->bindValue(5, $now, PDO::PARAM_INT);
        $statement->bindValue(6, $now, PDO::PARAM_INT);
        if ($gigachatModel !== null) {
            $statement->bindValue(7, $gigachatModel);
        }
        $statement->execute();

        return $id;
    }

    /**
     * @param array<string, mixed>|null $payload null — оставить секрет без изменений
     */
    public function update(string $id, string $name, ?array $payload, ?string $gigachatModel = null): void
    {
        $now = (int) (microtime(true) * 1000);

        if ($payload === null) {
            if ($gigachatModel === null) {
                $statement = $this->pdo->prepare('UPDATE credentials SET name = ?, updated_at = ? WHERE id = ?');
                $statement->execute([$name, $now, $id]);
            } else {
                $statement = $this->pdo->prepare('UPDATE credentials SET name = ?, updated_at = ?, gigachat_model = ? WHERE id = ?');
                $statement->execute([$name, $now, $gigachatModel, $id]);
            }

            return;
        }

        $sql = $gigachatModel === null
            ? 'UPDATE credentials SET name = ?, payload_enc = ?, updated_at = ? WHERE id = ?'
            : 'UPDATE credentials SET name = ?, payload_enc = ?, updated_at = ?, gigachat_model = ? WHERE id = ?';
        $statement = $this->pdo->prepare($sql);
        $statement->bindValue(1, $name);
        $statement->bindValue(2, $this->crypto->encrypt($payload), PDO::PARAM_LOB);
        $statement->bindValue(3, $now, PDO::PARAM_INT);
        if ($gigachatModel !== null) {
            $statement->bindValue(4, $gigachatModel);
            $statement->bindValue(5, $id);
        } else {
            $statement->bindValue(4, $id);
        }
        $statement->execute();
    }

    public function delete(string $id): void
    {
        $this->pdo->prepare('DELETE FROM credentials WHERE id = ?')->execute([$id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(array $credential): array
    {
        return $this->crypto->decrypt((string) $credential['payload_enc']);
    }

    /**
     * Публичное представление без секретов.
     *
     * @return list<array{id: string, name: string, type: string, bot_username: string, gigachat_model: string, updated_at: int}>
     */
    public function options(?string $type = null): array
    {
        return array_map(
            function (array $row): array {
                $username = '';
                if ($row['type'] === 'telegram') {
                    try {
                        $username = (string) ($this->payload($row)['bot_username'] ?? '');
                    } catch (\RuntimeException) {
                        // Повреждённое подключение остаётся доступным для исправления.
                    }
                }

                return [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'type' => (string) $row['type'],
                    'bot_username' => $username,
                    'gigachat_model' => (string) ($row['gigachat_model'] ?? ''),
                    'updated_at' => (int) $row['updated_at'],
                ];
            },
            $this->all($type)
        );
    }

    public function isUsedByBots(string $id): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM bots WHERE gigachat_credential_id = ? OR telegram_credential_id = ?'
        );
        $statement->execute([$id, $id]);

        return (int) $statement->fetchColumn() > 0;
    }

    /** @return list<array<string, mixed>> */
    public function legacyTelegramProxies(string $id): array
    {
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT telegram_proxy_enabled, telegram_proxy_host, telegram_proxy_port
             FROM bots WHERE telegram_credential_id = ? AND deleted_at IS NULL'
        );
        $statement->execute([$id]);

        return $statement->fetchAll();
    }
}
