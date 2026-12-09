<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Http\Controller\AuditController;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

final class AuditRepositoryTest extends TestCase
{
    public function testClearRespectsUserCategoryAndBotAcrossAllDates(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE audit_log (id TEXT, user_id TEXT, action TEXT, entity TEXT, entity_id TEXT, created_at INTEGER)');
        $insert = $pdo->prepare('INSERT INTO audit_log VALUES (?, ?, ?, ?, ?, ?)');
        $insert->execute(['1', 'user-1', 'bot.run', 'bot', 'first', 1]);
        $insert->execute(['2', 'user-1', 'run.finished', 'bot', 'first', 2]);
        $insert->execute(['3', 'user-2', 'bot.run', 'bot', 'first', 3]);
        $insert->execute(['4', 'user-1', 'bot.digest_sent', 'bot', 'first', 4]);
        $insert->execute(['5', 'user-1', 'bot.run', 'bot', 'second', 5]);
        $insert->execute(['6', 'user-1', 'bot.run', 'credential', 'first', 6]);

        $audit = new AuditRepository($pdo);
        self::assertSame(2, $audit->deleteFiltered('user-1', 'ai', 'first'));
        self::assertSame(['3', '4', '5', '6'], $pdo->query('SELECT id FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

        self::assertSame(2, $audit->deleteFiltered('user-1', 'ai'));
        self::assertSame(['3', '4'], $pdo->query('SELECT id FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(2, $audit->deleteFiltered(null, 'all'));
    }

    public function testFiltersDistinguishAiRequestsAndTelegramSends(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, username TEXT)');
        $pdo->exec('CREATE TABLE audit_log (id TEXT, user_id TEXT, action TEXT, entity TEXT, entity_id TEXT, payload TEXT, ip TEXT, created_at INTEGER)');
        $audit = new AuditRepository($pdo);

        foreach (['bot.run', 'run.finished', 'bot.digest_sent', 'bot.telegram_test_sent', 'telegram.sent', 'bot.updated'] as $action) {
            $audit->log(null, $action);
        }

        foreach (['ai' => 2, 'send' => 3, 'change' => 1] as $category => $count) {
            $rows = $audit->search(null, $category, null, null, 50, 0);
            self::assertCount($count, $rows);
            self::assertSame($count, $audit->countFiltered(null, $category, null, null));
            foreach ($rows as $row) {
                self::assertSame($category, AuditRepository::category($row['action']));
            }
        }
    }

    public function testBotJournalFiltersByBotCategoryAndPeriod(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, username TEXT)');
        $pdo->exec('CREATE TABLE audit_log (id TEXT, user_id TEXT, action TEXT, entity TEXT, entity_id TEXT, payload TEXT, ip TEXT, created_at INTEGER)');
        $statement = $pdo->prepare('INSERT INTO audit_log (id, action, entity, entity_id, created_at) VALUES (?, ?, ?, ?, ?)');
        $statement->execute(['1', 'bot.run', 'bot', 'first', strtotime('2024-01-02 12:00:00') * 1000]);
        $statement->execute(['2', 'bot.digest_sent', 'bot', 'first', strtotime('2024-01-03 12:00:00') * 1000]);
        $statement->execute(['3', 'bot.run', 'bot', 'second', strtotime('2024-01-02 12:00:00') * 1000]);
        $statement->execute(['4', 'bot.run', 'credential', 'first', strtotime('2024-01-02 12:00:00') * 1000]);
        $pdo->prepare('INSERT INTO audit_log (id, action, entity, entity_id, created_at, payload) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['5', 'bot.digest_sent', 'bot', 'first', strtotime('2024-01-04 12:00:00') * 1000, '{"trigger":"schedule"}']);

        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $controller = new AuditController(new AuditRepository($pdo), new UserRepository($pdo), $twig);
        $all = $controller->journalData(['range' => 'all'], 'first');
        self::assertSame(3, $all['total']);
        self::assertSame('all', $all['range']);

        $filtered = $controller->journalData(['category' => 'ai', 'from' => '2024-01-02', 'to' => '2024-01-02'], 'first');
        self::assertSame(1, $filtered['total']);
        self::assertSame('bot.run', $filtered['rows'][0]['action']);
        self::assertSame('Запрос в ИИ', $filtered['rows'][0]['category']);
        self::assertSame('Запуск выполнен вручную', $filtered['rows'][0]['title']);

        $html = $twig->getEnvironment()->render('bots/journal.twig', [
            'journal' => $filtered,
            'bot' => ['id' => 'first'],
            'active_tab' => 'journal',
        ]);
        self::assertStringContainsString('02.01.2024 12:00:00', $html);
        self::assertStringContainsString('Запрос в ИИ', $html);
        self::assertStringNotContainsString('Сообщение отправлено вручную', $html);
        self::assertStringContainsString('#journal', $html);

        $sent = $controller->journalData(['category' => 'send', 'range' => 'all'], 'first');
        self::assertSame(2, $sent['total']);
        self::assertSame('Сообщение отправлено автоматически', $sent['rows'][0]['title']);
        self::assertSame('Сообщение отправлено вручную', $sent['rows'][1]['title']);
    }
}
