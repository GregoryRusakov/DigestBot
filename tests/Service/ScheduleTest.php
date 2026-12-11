<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

use DateTimeImmutable;
use DigestBot\Http\Controller\AuditController;
use DigestBot\Http\Controller\BotController;
use DigestBot\Http\Controller\HomeController;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Support\Session;
use DigestBot\Service\Schedule\Schedule;
use DigestBot\Service\Schedule\ScheduleCalculator;
use DigestBot\Service\Schedule\Scheduler;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\Views\Twig;

final class ScheduleTest extends TestCase
{
    public function testFormConversionAndInvalidInputs(): void
    {
        self::assertSame('3 9 * * 0,1,5', Schedule::expression('09', '03', ['1', '5', '0']));
        self::assertSame(['hour' => '9', 'minute' => '3', 'days' => ['1', '2', '3', '4', '5']], Schedule::fromExpression('3 9 * * 1-5'));
        self::assertNull(Schedule::fromExpression('0 */2 * * *'));
        self::assertNull(Schedule::expression('24', '0', ['1']));
        self::assertNull(Schedule::expression('12', '60', ['1']));
        self::assertNull(Schedule::expression('12', '0', []));
        self::assertNull(Schedule::expression('12', '0', ['8']));
    }

    public function testIntervalsAreWholeMinutesAtLeastFive(): void
    {
        self::assertSame(300, Schedule::intervalSeconds('5'));
        self::assertSame(300, Schedule::intervalSeconds('05'));
        self::assertSame(3600, Schedule::intervalSeconds('60'));
        self::assertNull(Schedule::intervalSeconds('4'));
        self::assertNull(Schedule::intervalSeconds('5.5'));
        self::assertNull(Schedule::intervalSeconds('-5'));
        self::assertNull(Schedule::intervalSeconds(''));
        self::assertNull(Schedule::intervalSeconds('99999999999999999999999999'));
    }

    public function testFormShowsIntervalInMinutesAndCronInstructions(): void
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $html = $twig->getEnvironment()->render('bots/form.twig', [
            'bot' => ['schedule_mode' => 'interval', 'interval_seconds' => 3600, 'enabled' => 1],
            'schedule' => null,
            'is_new' => true,
            'can_edit' => true,
            'active_tab' => 'schedule',
            'journal' => null,
        ]);
        self::assertStringContainsString('name="interval_minutes" value="60" min="5"', $html);
        self::assertStringContainsString('*/5 * * * *', $html);
        self::assertStringContainsString('По расписанию', $html);
        self::assertStringContainsString('кнопкой «Выполнить сейчас» (закладка «Промпт»)', $html);
    }

    public function testControllerValidatesIntervalInMinutes(): void
    {
        $controller = (new \ReflectionClass(BotController::class))->newInstanceWithoutConstructor();
        $map = new \ReflectionMethod(BotController::class, 'mapInput');
        $validate = new \ReflectionMethod(BotController::class, 'validate');
        $body = ['name' => 'Тест', 'slug' => 'test', 'timezone' => 'UTC', 'schedule_mode' => 'interval'];

        $valid = $map->invoke($controller, $body + ['interval_minutes' => '5']);
        self::assertSame(300, $valid['interval_seconds']);
        self::assertSame([], $validate->invoke($controller, $valid));

        $invalid = $map->invoke($controller, $body + ['interval_minutes' => '4']);
        self::assertNull($invalid['interval_seconds']);
        self::assertContains('Укажите интервал целым числом минут, не меньше пяти.', $validate->invoke($controller, $invalid));
    }

    public function testScheduleFormDisplaysMidnightAndSelectedDays(): void
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $html = $twig->getEnvironment()->render('bots/form.twig', [
            'bot' => ['schedule_mode' => 'cron', 'enabled' => 1],
            'schedule' => ['hour' => '0', 'minute' => '0', 'days' => ['1', '0']],
            'is_new' => true,
            'can_edit' => true,
            'active_tab' => 'schedule',
            'journal' => null,
        ]);
        self::assertStringContainsString('name="schedule_hour" value="0"', $html);
        self::assertStringContainsString('name="schedule_minute" value="0"', $html);
        self::assertStringContainsString('name="schedule_days[]" value="0" aria-label="Воскресенье" checked', $html);
        self::assertStringContainsString('<span>Пн.</span>', $html);
        self::assertStringContainsString('<span>Вс.</span>', $html);
        self::assertStringNotContainsString('name="cron_expr"', $html);
    }

    public function testChecksTimezoneFiveMinuteWindowAndDuplicates(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO bots VALUES ('a', 'бот', 1, NULL, 'cron', '2 0 * * 1', NULL, 'Asia/Yekaterinburg', 0, NULL)");
        $scheduler = new Scheduler($pdo, sys_get_temp_dir());
        $calls = 0;
        $execute = static function (array $bot) use (&$calls): void { $calls++; };

        // В Екатеринбурге понедельник 00:05, хотя в UTC ещё воскресенье.
        $now = new DateTimeImmutable('2026-12-06T19:05:00+00:00');
        self::assertSame(1, $scheduler->tick($now, $execute));
        self::assertSame(0, $scheduler->tick($now, $execute));
        self::assertSame(1, $calls);
        self::assertSame('success', $pdo->query('SELECT status FROM runs')->fetchColumn());
        self::assertSame(0, $scheduler->tick(new DateTimeImmutable('2026-12-06T19:07:00+00:00'), $execute));
    }

    public function testFailureDoesNotRepeatOrMarkSuccess(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO bots VALUES ('b', 'бот', 1, NULL, 'cron', '0 12 * * *', NULL, 'UTC', 0, NULL)");
        $scheduler = new Scheduler($pdo, sys_get_temp_dir());
        $now = new DateTimeImmutable('2026-12-07T12:00:00+00:00');
        $fail = static function (): void { throw new RuntimeException('проверка ошибки'); };
        self::assertSame(1, $scheduler->tick($now, $fail));
        self::assertSame(0, $scheduler->tick($now, $fail));
        self::assertSame('failed', $pdo->query('SELECT status FROM runs')->fetchColumn());
        self::assertNull($pdo->query('SELECT last_run_at FROM bots')->fetchColumn());
        $audit = $pdo->query('SELECT action, entity_id, payload FROM audit_log')->fetch();
        self::assertSame('run.failed', $audit['action']);
        self::assertSame('b', $audit['entity_id']);
        self::assertSame('проверка ошибки', json_decode($audit['payload'], true)['error']);
        $controller = new AuditController(new AuditRepository($pdo), new UserRepository($pdo), Twig::create(dirname(__DIR__, 2) . '/templates'));
        $journal = $controller->journalData(['range' => 'all'], 'b');
        self::assertSame('Ошибка запуска по расписанию', $journal['rows'][0]['title']);
        self::assertSame('проверка ошибки', $journal['rows'][0]['description']);
        self::assertTrue($journal['rows'][0]['is_error']);
        $html = Twig::create(dirname(__DIR__, 2) . '/templates')->getEnvironment()->render('bots/journal.twig', [
            'journal' => $journal, 'bot' => ['id' => 'b'], 'active_tab' => 'journal',
        ]);
        self::assertStringContainsString('проверка ошибки', $html);
        self::assertStringContainsString('class="journal-error"', $html);
        $html = Twig::create(dirname(__DIR__, 2) . '/templates')->getEnvironment()->render('journal/index.twig', $journal);
        self::assertStringContainsString('class="journal-error"', $html);
    }

    public function testIntervalStartsAfterPreviousRun(): void
    {
        $pdo = $this->database();
        $base = (new DateTimeImmutable('2026-12-07T12:00:00+00:00'))->getTimestamp();
        $pdo->prepare("INSERT INTO bots VALUES ('c', 'бот', 1, NULL, 'interval', NULL, 3600, 'UTC', ?, NULL)")->execute([$base * 1000]);
        $scheduler = new Scheduler($pdo, sys_get_temp_dir());
        self::assertSame(0, $scheduler->tick(new DateTimeImmutable('2026-12-07T12:55:00+00:00'), static function (): void {}));
        self::assertSame(1, $scheduler->tick(new DateTimeImmutable('2026-12-07T13:00:00+00:00'), static function (): void {}));
        self::assertSame(0, $scheduler->tick(new DateTimeImmutable('2026-12-07T13:05:00+00:00'), static function (): void {}));
    }

    public function testNextScheduledTimeUsesBotTimezoneAndRecognizesClaimedRuns(): void
    {
        $pdo = $this->database();
        $bot = ['id' => 'a', 'schedule_mode' => 'cron', 'cron_expr' => '2 0 * * 1', 'timezone' => 'Asia/Yekaterinburg'];
        $calculator = new ScheduleCalculator($pdo);
        $scheduled = (new DateTimeImmutable('2026-12-06T19:02:00+00:00'))->getTimestamp();

        self::assertSame($scheduled, $calculator->nextAt($bot, new DateTimeImmutable('2026-12-06T18:00:00+00:00')));
        self::assertSame($scheduled, $calculator->nextAt($bot, new DateTimeImmutable('2026-12-06T19:05:00+00:00')));
        self::assertSame($scheduled + 7 * 86400, $calculator->nextAt($bot, new DateTimeImmutable('2026-12-06T19:07:00+00:00')));
        $pdo->prepare('INSERT INTO schedule_claims (bot_id, scheduled_at) VALUES (?, ?)')->execute(['a', $scheduled * 1000]);
        self::assertSame($scheduled + 7 * 86400, $calculator->nextAt($bot, new DateTimeImmutable('2026-12-06T19:05:00+00:00')));
    }

    public function testNextIntervalUsesCreationAndLatestFinishedRun(): void
    {
        $pdo = $this->database();
        $created = (new DateTimeImmutable('2026-12-07T12:00:00+00:00'))->getTimestamp();
        $bot = ['id' => 'c', 'schedule_mode' => 'interval', 'interval_seconds' => 3600, 'created_at' => $created * 1000];
        $calculator = new ScheduleCalculator($pdo);
        $now = new DateTimeImmutable('2026-12-07T12:30:00+00:00');

        self::assertSame($created + 3600, $calculator->nextAt($bot, $now));
        $pdo->prepare("INSERT INTO runs (id, bot_id, trigger, status, started_at, finished_at) VALUES (?, ?, 'schedule', 'success', ?, ?)")
            ->execute(['r', 'c', ($created + 3600) * 1000, ($created + 3700) * 1000]);
        self::assertSame($created + 7300, $calculator->nextAt($bot, $now));
    }

    public function testOverviewShowsNearestEnabledBotInItsTimezone(): void
    {
        $pdo = $this->database();
        $pdo->exec('CREATE TABLE credentials (id TEXT, type TEXT)');
        $created = time();
        $insert = $pdo->prepare('INSERT INTO bots VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)');
        $insert->execute(['enabled', 'активный', 1, null, 'interval', null, 3600, 'Asia/Yekaterinburg', $created * 1000]);
        $insert->execute(['disabled', 'отключённый', 0, null, 'interval', null, 60, 'UTC', $created * 1000]);
        $insert->execute(['manual', 'вручную', 1, null, 'manual', null, null, 'UTC', $created * 1000]);
        $insert->execute(['invalid', 'ошибка', 1, null, 'cron', '0 7 * * *', null, 'Invalid/Timezone', $created * 1000]);
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), new AuditRepository($pdo), $session);
        $previousSession = $_SESSION ?? [];
        $auth->login(['id' => 'admin', 'role' => 'admin']);
        $_SESSION = $previousSession;
        $controller = new HomeController($pdo, $twig, $auth);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/');
        $response = $controller($request, new \Slim\Psr7\Response());
        $html = (string) $response->getBody();

        self::assertStringContainsString('href="/bots/enabled#schedule"', $html);
        self::assertStringContainsString('data-timestamp="' . ($created + 3600) . '"', $html);
        self::assertStringContainsString('Asia/Yekaterinburg', $html);
        $expected = (new DateTimeImmutable('@' . ($created + 3600)))
            ->setTimezone(new \DateTimeZone('Asia/Yekaterinburg'))->format('d.m.Y H:i');
        self::assertStringContainsString($expected, $html);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE bots (id TEXT PRIMARY KEY, name TEXT, enabled INTEGER, deleted_at INTEGER, schedule_mode TEXT, cron_expr TEXT, interval_seconds INTEGER, timezone TEXT, created_at INTEGER, last_run_at INTEGER)');
        $pdo->exec('CREATE TABLE runs (id TEXT PRIMARY KEY, bot_id TEXT, trigger TEXT, status TEXT, scheduled_at INTEGER, started_at INTEGER, created_at INTEGER, finished_at INTEGER, duration_ms INTEGER, error_message TEXT)');
        $pdo->exec('CREATE TABLE schedule_claims (bot_id TEXT, scheduled_at INTEGER, PRIMARY KEY (bot_id, scheduled_at))');
        $pdo->exec('CREATE TABLE audit_log (id TEXT, user_id TEXT, action TEXT, entity TEXT, entity_id TEXT, payload TEXT, ip TEXT, created_at INTEGER)');
        $pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, username TEXT)');
        $pdo->exec('CREATE TABLE usage_events (id INTEGER PRIMARY KEY, type TEXT, created_at INTEGER)');
        return $pdo;
    }
}
