<?php

declare(strict_types=1);

namespace DigestBot\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final class BotRepository
{
    public const FIELDS = [
        'name', 'slug', 'description', 'enabled', 'timezone', 'owner_id',
        'gigachat_credential_id', 'gigachat_model', 'gigachat_temperature', 'gigachat_max_tokens', 'answer_max_chars',
        'system_prompt', 'prompt_template',
        'catalog_path', 'catalog_recursive', 'catalog_include_glob', 'catalog_exclude_glob',
        'catalog_max_files', 'catalog_max_chars', 'catalog_sort',
        'catalog_new_files_only', 'catalog_zip',
        'answer_dir', 'answer_timezone', 'save_meta',
        'telegram_credential_id', 'telegram_chat_id', 'telegram_thread_id',
        'telegram_parse_mode', 'telegram_markdown_input', 'telegram_send_mode', 'telegram_note', 'telegram_text_before', 'telegram_text_after',
        'telegram_proxy_enabled', 'telegram_proxy_host', 'telegram_proxy_port',
        'schedule_mode', 'cron_expr', 'interval_seconds',
    ];

    private const SELECT = 'SELECT b.*, b.timezone AS answer_timezone,
            gc.name AS gigachat_credential_name,
            tc.name AS telegram_credential_name,
            owner.username AS owner_name
        FROM bots b
        LEFT JOIN credentials gc ON gc.id = b.gigachat_credential_id
        LEFT JOIN credentials tc ON tc.id = b.telegram_credential_id
        LEFT JOIN users owner ON owner.id = b.owner_id';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->pdo
            ->query(self::SELECT . ' WHERE b.deleted_at IS NULL ORDER BY b.name')
            ->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function allForOwner(string $ownerId): array
    {
        $statement = $this->pdo->prepare(self::SELECT . ' WHERE b.deleted_at IS NULL AND b.owner_id = ? ORDER BY b.name');
        $statement->execute([$ownerId]);

        return $statement->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare(self::SELECT . ' WHERE b.id = ? AND b.deleted_at IS NULL LIMIT 1');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM bots WHERE slug = ? LIMIT 1');
        $statement->execute([$slug]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): string
    {
        $id = Uuid::uuid4()->toString();
        $now = (int) (microtime(true) * 1000);

        $columns = array_merge(['id', 'created_at', 'updated_at'], self::FIELDS);
        $values = [$id, $now, $now];

        foreach (self::FIELDS as $field) {
            $values[] = $data[$field] ?? ($field === 'telegram_markdown_input' ? 0 : null);
        }

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));

        $statement = $this->pdo->prepare(
            sprintf('INSERT INTO bots (%s) VALUES (%s)', implode(', ', $columns), $placeholders)
        );
        $statement->execute($values);

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(string $id, array $data): void
    {
        $assignments = [];
        $values = [];

        foreach (self::FIELDS as $field) {
            $assignments[] = sprintf('%s = ?', $field);
            $values[] = $data[$field] ?? ($field === 'telegram_markdown_input' ? 0 : null);
        }

        $values[] = (int) (microtime(true) * 1000);
        $values[] = $id;

        $statement = $this->pdo->prepare(
            sprintf('UPDATE bots SET %s, updated_at = ? WHERE id = ?', implode(', ', $assignments))
        );
        $statement->execute($values);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $statement = $this->pdo->prepare('UPDATE bots SET enabled = ?, updated_at = ? WHERE id = ?');
        $statement->execute([
            $enabled ? 1 : 0,
            (int) (microtime(true) * 1000),
            $id,
        ]);
    }

    public function delete(string $id): void
    {
        $now = (int) (microtime(true) * 1000);

        $statement = $this->pdo->prepare(
            'UPDATE bots SET deleted_at = ?, enabled = 0, next_run_at = NULL, updated_at = ? WHERE id = ?'
        );
        $statement->execute([$now, $now, $id]);
    }

    public function duplicate(string $id): ?string
    {
        $source = $this->find($id);

        if ($source === null) {
            return null;
        }

        $data = [];
        foreach (self::FIELDS as $field) {
            $data[$field] = $source[$field] ?? null;
        }

        $data['name'] = mb_substr((string) $source['name'] . ' (копия)', 0, 120);
        $data['slug'] = $this->uniqueSlug((string) $source['slug']);
        $data['enabled'] = 1;

        return $this->create($data);
    }

    public function uniqueSlug(string $base): string
    {
        $base = self::slugify($base);
        $slug = $base;
        $counter = 2;

        while ($this->findBySlug($slug) !== null) {
            $slug = $base . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    public static function slugify(string $value): string
    {
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
            'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];

        $value = strtr(mb_strtolower(trim($value)), $map);
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
        $value = trim($value, '-');

        return $value === '' ? 'bot' : mb_substr($value, 0, 120);
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM bots WHERE deleted_at IS NULL')->fetchColumn();
    }
}
