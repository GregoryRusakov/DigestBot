<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

use DI\Container;
use DigestBot\Http\Controller\AuditController;
use DigestBot\Http\Controller\BotController;
use DigestBot\Http\Controller\HomeController;
use DigestBot\Http\Middleware\AdminMiddleware;
use DigestBot\Http\Middleware\AuthMiddleware;
use DigestBot\Http\Middleware\GuestMiddleware;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\BotRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Security\Crypto;
use DigestBot\Service\Catalog\CatalogScanner;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Prompt\PromptRenderer;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Support\Session;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

final class BotAccessTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousSession = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->previousSession;
        parent::tearDown();
    }

    public function testMigrationAssignsExistingBotsToFirstCreatedAdministrator(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $migration) {
            if (basename($migration) === '0013_bot_owner.sql') {
                break;
            }
            $pdo->exec((string) file_get_contents($migration));
        }
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES
            ('later', 'later', 'hash', 'admin', 20, 20), ('first', 'first', 'hash', 'admin', 10, 10),
            ('user', 'user', 'hash', 'user', 1, 1)");
        $pdo->exec("INSERT INTO bots (id, slug, name, created_at, updated_at) VALUES
            ('one', 'one', 'Один', 1, 1), ('two', 'two', 'Два', 1, 1)");
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0013_bot_owner.sql'));

        self::assertSame(['first', 'first'], $pdo->query('SELECT owner_id FROM bots ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testOwnerCanBeChangedOnlyByAdministratorAndAppearsInList(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES ('other', 'owner-two', 'hash', 'user', 2, 2)");
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $body = [
            '_tab' => 'general', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000', 'owner_id' => 'other',
        ];
        $admin = $this->controller($pdo, 'admin');
        $html = (string) $admin->show($factory->createServerRequest('GET', '/bots/bot'), $responses->createResponse(), ['id' => 'bot'])->getBody();
        self::assertStringContainsString('name="owner_id" required', $html);
        self::assertStringNotContainsString('— не выбран —</option>', $html);

        $user = $this->controller($pdo, 'user');
        $html = (string) $user->show($factory->createServerRequest('GET', '/bots/bot'), $responses->createResponse(), ['id' => 'bot'])->getBody();
        self::assertStringContainsString('name="owner_id" disabled', $html);
        self::assertSame(302, $user->update($factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body), $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame('user', $pdo->query("SELECT owner_id FROM bots WHERE id = 'bot'")->fetchColumn());
        self::assertSame(302, $admin->update($factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body), $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame('other', $pdo->query("SELECT owner_id FROM bots WHERE id = 'bot'")->fetchColumn());
        $html = (string) $admin->index($factory->createServerRequest('GET', '/bots'), $responses->createResponse())->getBody();
        self::assertStringContainsString('Мои ИИ боты', $html);
        self::assertStringContainsString('<th>Владелец</th>', $html);
        self::assertStringContainsString('owner-two', $html);

        $body['owner_id'] = 'missing-user';
        $html = (string) $admin->update($factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body), $responses->createResponse(), ['id' => 'bot'])->getBody();
        self::assertStringContainsString('Выберите существующего владельца бота', $html);
        self::assertSame('other', $pdo->query("SELECT owner_id FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testUserSeesOnlyOwnedBotsAndCannotAccessOthersByUrl(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES ('other', 'owner-two', 'hash', 'user', 2, 2)");
        $now = time() * 1000;
        $pdo->exec("UPDATE bots SET name = 'Мой бот', schedule_mode = 'interval', interval_seconds = 3600, created_at = $now WHERE id = 'bot'");
        $pdo->exec("INSERT INTO bots (id, slug, name, created_at, updated_at, owner_id, schedule_mode, interval_seconds) VALUES ('other-bot', 'other-bot', 'Чужой бот', $now, $now, 'other', 'interval', 600)");
        $controller = $this->controller($pdo, 'user');
        $audit = new AuditRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), $audit, $session);
        $auth->login(['id' => 'user', 'username' => 'user', 'role' => 'user']);
        $container = new Container();
        $container->set(GuestMiddleware::class, new GuestMiddleware($auth));
        $container->set(AuthMiddleware::class, new AuthMiddleware($auth, $session));
        $container->set(AdminMiddleware::class, new AdminMiddleware($auth));
        $container->set(BotController::class, $controller);
        $app = AppFactory::createFromContainer($container);
        (require dirname(__DIR__, 2) . '/config/routes.php')($app, $container);
        $app->get('/test-error', function (): void {
            throw new \RuntimeException('private trace detail');
        });
        $app->addRoutingMiddleware();
        $errorTwig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $errorTwig->getEnvironment()->addGlobal('current_user', ['id' => 'user', 'username' => 'user', 'role' => 'user']);
        (require dirname(__DIR__, 2) . '/config/error_middleware.php')($app, $errorTwig, new NullLogger());
        $factory = new ServerRequestFactory();
        $html = (string) $app->handle($factory->createServerRequest('GET', '/bots'))->getBody();
        self::assertStringContainsString('Мой бот', $html);
        self::assertStringNotContainsString('Чужой бот', $html);
        self::assertSame(200, $app->handle($factory->createServerRequest('GET', '/bots/bot'))->getStatusCode());
        $otherBot = $app->handle($factory->createServerRequest('GET', '/bots/other-bot'));
        $missingBot = $app->handle($factory->createServerRequest('GET', '/bots/missing-bot'));
        self::assertSame(404, $otherBot->getStatusCode());
        self::assertSame(404, $missingBot->getStatusCode());
        self::assertSame('no-store', $otherBot->getHeaderLine('Cache-Control'));
        $errorHtml = (string) $otherBot->getBody();
        self::assertSame($errorHtml, (string) $missingBot->getBody());
        self::assertStringContainsString('Страница недоступна', $errorHtml);
        self::assertStringContainsString('Возможно, она не существует или у вас нет к ней доступа.', $errorHtml);
        self::assertStringContainsString('href="/bots"', $errorHtml);
        self::assertStringNotContainsString('Чужой бот', $errorHtml);
        self::assertStringNotContainsString('HttpNotFoundException', $errorHtml);
        self::assertStringNotContainsString('BotController.php', $errorHtml);
        $unexpectedError = $app->handle($factory->createServerRequest('GET', '/test-error'));
        self::assertSame(500, $unexpectedError->getStatusCode());
        self::assertStringNotContainsString('private trace detail', (string) $unexpectedError->getBody());
        self::assertStringNotContainsString('RuntimeException', (string) $unexpectedError->getBody());
        foreach (['', '/check-catalog', '/run', '/check-telegram', '/send-digest'] as $action) {
            self::assertSame(404, $app->handle($factory->createServerRequest('POST', '/bots/other-bot' . $action))->getStatusCode(), $action);
        }

        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $twig->getEnvironment()->addGlobal('current_user', ['id' => 'user', 'username' => 'user', 'role' => 'user']);
        $home = new HomeController($pdo, $twig, $auth);
        $html = (string) $home($factory->createServerRequest('GET', '/'), (new ResponseFactory())->createResponse())->getBody();
        self::assertMatchesRegularExpression('/Мои ИИ боты\s*<\/span>\s*<strong class="card-value">1<\/strong>/u', $html);
        self::assertStringContainsString('href="/bots/bot#schedule"', $html);
        self::assertStringNotContainsString('other-bot', $html);

        $admin = $this->controller($pdo, 'admin');
        $html = (string) $admin->index($factory->createServerRequest('GET', '/bots'), (new ResponseFactory())->createResponse())->getBody();
        self::assertStringContainsString('Мой бот', $html);
        self::assertStringContainsString('Чужой бот', $html);
    }

    public function testOnlyAdministratorCanFilterBotsByOwner(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES ('other', 'owner-two', 'hash', 'user', 2, 2)");
        $pdo->exec("INSERT INTO bots (id, slug, name, created_at, updated_at, owner_id) VALUES ('other-bot', 'other-bot', 'Чужой бот', 1, 1, 'other')");
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $request = $factory->createServerRequest('GET', '/bots')->withQueryParams(['owner' => 'other']);

        $admin = $this->controller($pdo, 'admin');
        $response = $admin->index($request, $responses->createResponse());
        $html = (string) $response->getBody();
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('name="owner"', $html);
        self::assertStringContainsString('value="other" selected', $html);
        self::assertStringContainsString('Чужой бот', $html);
        self::assertStringNotContainsString('digest-test', $html);
        $cookieName = 'bot_owner_' . hash('sha256', 'user');
        self::assertStringContainsString($cookieName . '=other;', $response->getHeaderLine('Set-Cookie'));

        $savedRequest = $factory->createServerRequest('GET', '/bots')->withCookieParams([$cookieName => 'other']);
        $html = (string) $admin->index($savedRequest, $responses->createResponse())->getBody();
        self::assertStringContainsString('Чужой бот', $html);
        self::assertStringNotContainsString('digest-test', $html);
        self::assertStringContainsString('data-migrate-owner-filter="0"', $html);
        $reset = $admin->index($savedRequest->withQueryParams(['owner' => '']), $responses->createResponse());
        self::assertStringContainsString($cookieName . '=;', $reset->getHeaderLine('Set-Cookie'));
        self::assertStringContainsString('digest-test', (string) $reset->getBody());
        self::assertStringContainsString('Чужой бот', (string) $reset->getBody());

        $html = (string) $this->controller($pdo, 'user')->index($request, $responses->createResponse())->getBody();
        self::assertStringNotContainsString('name="owner"', $html);
        self::assertStringContainsString('digest-test', $html);
        self::assertStringNotContainsString('Чужой бот', $html);

        $request = $request->withQueryParams(['owner' => 'missing']);
        $html = (string) $this->controller($pdo, 'admin')->index($request, $responses->createResponse())->getBody();
        self::assertStringContainsString('Ботов не найдено', $html);
        self::assertStringNotContainsString('Чужой бот', $html);
    }

    public function testUserCanSaveAllowedSettingsButCannotChangeProtectedSettings(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET telegram_thread_id = 23 WHERE id = 'bot'");
        $catalogBefore = $pdo->query("SELECT catalog_path, catalog_recursive, catalog_include_glob, catalog_exclude_glob, catalog_zip FROM bots WHERE id = 'bot'")->fetch();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $credentialId = $credentials->create('gigachat', 'ИИ', [], 'GigaChat');
        $telegramId = $credentials->create('telegram', 'Telegram', ['bot_token' => 'token']);
        $controller = $this->controller($pdo, 'user');
        $body = [
            '_tab' => 'schedule', 'name' => 'Новое имя', 'slug' => 'other', 'description' => 'Описание',
            'timezone' => 'Asia/Yekaterinburg', 'disabled' => '1', 'gigachat_credential_id' => $credentialId,
            'system_prompt' => 'новая система', 'prompt_template' => 'новый промпт',
            'catalog_max_chars' => '12345', 'answer_max_chars' => '500',
            'telegram_text_before' => 'до', 'telegram_text_after' => 'после',
            'telegram_credential_id' => $telegramId, 'telegram_chat_id' => '-100500_42',
            'telegram_parse_mode' => 'MarkdownText', 'telegram_send_mode' => 'document', 'answer_dir' => 'changed',
            'catalog_path' => 'changed', 'catalog_recursive' => '1', 'catalog_include_glob' => '*.md',
            'catalog_exclude_glob' => '*.txt', 'catalog_max_files' => '42', 'catalog_sort' => 'name',
            'catalog_new_files_only' => '1', 'catalog_zip' => '1',
            'gigachat_max_tokens' => '99999',
            'schedule_mode' => 'interval', 'interval_minutes' => '5',
        ];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody($body);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/bots/bot#schedule', $response->getHeaderLine('Location'));

        $bot = $pdo->query("SELECT * FROM bots WHERE id = 'bot'")->fetch();
        foreach ($catalogBefore as $field => $value) {
            self::assertSame($value, $bot[$field], $field);
        }
        self::assertSame(42, (int) $bot['catalog_max_files']);
        self::assertSame('name', $bot['catalog_sort']);
        self::assertSame(1, (int) $bot['catalog_new_files_only']);
        self::assertSame('Новое имя', $bot['name']);
        self::assertSame('other', $bot['slug']);
        self::assertSame('Описание', $bot['description']);
        self::assertSame('Asia/Yekaterinburg', $bot['timezone']);
        self::assertSame($credentialId, $bot['gigachat_credential_id']);
        self::assertSame(0, (int) $bot['enabled']);
        self::assertSame($telegramId, $bot['telegram_credential_id']);
        self::assertSame('-100500_42', $bot['telegram_chat_id']);
        self::assertSame(23, (int) $bot['telegram_thread_id']);
        self::assertSame('HTML', $bot['telegram_parse_mode']);
        self::assertSame(1, (int) $bot['telegram_markdown_input']);
        self::assertSame('document', $bot['telegram_send_mode']);
        self::assertSame('старый каталог', $bot['answer_dir']);
        self::assertSame(2000, (int) $bot['gigachat_max_tokens']);
        self::assertSame('interval', $bot['schedule_mode']);
        self::assertSame(300, (int) $bot['interval_seconds']);
        self::assertSame('новая система', $bot['system_prompt']);
        self::assertSame('новый промпт', $bot['prompt_template']);
        self::assertSame(12345, (int) $bot['catalog_max_chars']);
        self::assertSame(500, (int) $bot['answer_max_chars']);
        self::assertSame('до', $bot['telegram_text_before']);
        self::assertSame('после', $bot['telegram_text_after']);
    }

    public function testUserSeesRequestedEditableFieldsAndProtectedCatalogSettings(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'user');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/bots/bot');
        $html = (string) $controller->show($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);

        self::assertCount(0, $xpath->query('//section[@data-panel="general" or @data-panel="schedule"]//fieldset[@disabled]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="general" or @data-panel="schedule"]/p[contains(@class,"field-hint--restricted")]'));
        foreach (['catalog_max_files', 'catalog_sort', 'catalog_new_files_only'] as $field) {
            self::assertCount(1, $xpath->query('//section[@data-panel="catalog"]//*[@name="' . $field . '" and not(@disabled) and not(ancestor::fieldset[@disabled])]'));
        }
        foreach (['catalog_path', 'catalog_include_glob', 'catalog_exclude_glob', 'catalog_recursive', 'catalog_zip'] as $field) {
            self::assertCount(1, $xpath->query('//section[@data-panel="catalog"]//fieldset[@disabled]//*[@name="' . $field . '"]'));
        }
        self::assertCount(1, $xpath->query('//section[@data-panel="catalog"]//label[@for="catalog-max-files" and text()="Обрабатывать файлы"]'));
        self::assertCount(1, $xpath->query('//button[@data-tab-only="prompt" and @formaction="/bots/bot/run" and not(@disabled)]'));
        self::assertCount(1, $xpath->query('//section[@data-panel="catalog"]//button[@formaction="/bots/bot/check-catalog" and not(ancestor::fieldset[@disabled])]'));
        self::assertCount(1, $xpath->query('//section[@data-panel="catalog"]/*[1][self::p[contains(@class,"field-hint--restricted")]]'));
        self::assertCount(1, $xpath->query('//section[@data-panel="gigachat"]/fieldset[@disabled]//input[@name="answer_dir"]'));
        self::assertCount(1, $xpath->query('//section[@data-panel="gigachat"]//select[@name="gigachat_credential_id" and not(ancestor::fieldset[@disabled])]'));
        self::assertCount(1, $xpath->query('//section[@data-panel="gigachat"]/p[contains(@class,"field-hint--restricted")]/following-sibling::fieldset[1]//input[@name="answer_dir"]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="gigachat"]//input[@name="gigachat_max_tokens"]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="telegram"]/fieldset[@disabled]//textarea[@name="telegram_text_before" or @name="telegram_text_after"]'));
        self::assertCount(2, $xpath->query('//section[@data-panel="telegram"]/textarea | //section[@data-panel="telegram"]/label/textarea'));
        self::assertCount(0, $xpath->query('//section[@data-panel="telegram"]//fieldset[@disabled] | //section[@data-panel="telegram"]//*[@disabled]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="telegram"]/p[contains(@class,"field-hint--restricted")]'));
        self::assertCount(2, $xpath->query('//section[@data-panel]/p[contains(@class,"field-hint--restricted") and contains(text(),"Для изменения параметров обратитесь к администратору")]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="prompt"]//fieldset[@disabled]'));
        foreach (['check-telegram', 'send-digest', 'run'] as $action) {
            $button = '//section[@data-panel="telegram"]//button[@formaction="/bots/bot/' . $action . '"]';
            self::assertCount(1, $xpath->query($button));
            self::assertCount(0, $xpath->query('//section[@data-panel="telegram"]//fieldset[@disabled]//button[@formaction="/bots/bot/' . $action . '"]'));
        }
    }

    public function testTabOrderMatchesAdministratorExceptJournal(): void
    {
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $tabsByRole = [];
        foreach (['user', 'admin'] as $role) {
            $controller = $this->controller($this->database(), $role);
            $html = (string) $controller->show($factory->createServerRequest('GET', '/bots/bot'), $responses->createResponse(), ['id' => 'bot'])->getBody();
            $document = new DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new DOMXPath($document);
            $tabsByRole[$role] = array_map(static fn ($tab): string => $tab->getAttribute('data-tab'), iterator_to_array($xpath->query('//nav[@role="tablist"]/button')));
            self::assertStringContainsString('Обрабатывать файлы', $html);
            self::assertStringNotContainsString('Обрабатывать файлов', $html);
        }
        self::assertSame(['general', 'catalog', 'prompt', 'gigachat', 'telegram', 'schedule'], $tabsByRole['user']);
        self::assertSame([...$tabsByRole['user'], 'journal'], $tabsByRole['admin']);
    }

    public function testUserCanSaveCatalogControlsAndStayOnCatalogTab(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET catalog_path = 'tests/fixtures/digests', catalog_new_files_only = 1 WHERE id = 'bot'");
        $controller = $this->controller($pdo, 'user');
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $body = [
            '_tab' => 'catalog', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000',
            'catalog_max_files' => '1', 'catalog_sort' => 'name', 'catalog_path' => 'invalid/path',
        ];
        $response = $controller->update($factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body), $responses->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/bots/bot#catalog', $response->getHeaderLine('Location'));
        $bot = $pdo->query("SELECT catalog_path, catalog_max_files, catalog_sort, catalog_new_files_only FROM bots WHERE id = 'bot'")->fetch();
        self::assertSame('tests/fixtures/digests', $bot['catalog_path']);
        self::assertSame(1, (int) $bot['catalog_max_files']);
        self::assertSame('name', $bot['catalog_sort']);
        self::assertSame(0, (int) $bot['catalog_new_files_only']);
        $body['catalog_new_files_only'] = '1';
        self::assertSame(302, $controller->update($factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body), $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame(1, (int) $pdo->query("SELECT catalog_new_files_only FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testTelegramTextLabelsAreTheSameForBothRoles(): void
    {
        foreach (['user', 'admin'] as $role) {
            $controller = $this->controller($this->database(), $role);
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/bots/bot');
            $html = (string) $controller->show($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();

            self::assertStringContainsString('Текст до ответа ИИ', $html);
            self::assertStringContainsString('Текст после ответа ИИ', $html);
            self::assertStringNotContainsString('Текст до ответа провайдера ИИ', $html);
            self::assertStringNotContainsString('Текст после ответа провайдера ИИ', $html);

            if ($role === 'admin') {
                $document = new DOMDocument();
                @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
                $xpath = new DOMXPath($document);
                self::assertCount(0, $xpath->query('//section[@data-panel="catalog" or @data-panel="gigachat"]//fieldset[@disabled]'));
            }
        }
    }

    public function testAdminCanSaveAndSeeOrdinaryMarkdownFormat(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'admin');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'telegram', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'catalog_max_chars' => '60000', 'schedule_mode' => 'manual', 'telegram_parse_mode' => 'MarkdownText',
        ]);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        $bot = $pdo->query("SELECT telegram_parse_mode, telegram_markdown_input FROM bots WHERE id = 'bot'")->fetch();
        self::assertSame('HTML', $bot['telegram_parse_mode']);
        self::assertSame(1, (int) $bot['telegram_markdown_input']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/bots/bot');
        $html = (string) $controller->show($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//select[@name="telegram_parse_mode"]/option[@value="MarkdownText" and @selected]'));
    }

    public function testNewBotsDefaultToMarkdownWithoutChangingExistingBots(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'admin');
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();

        $html = (string) $controller->create($factory->createServerRequest('GET', '/bots/new'), $responses->createResponse())->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//select[@name="telegram_parse_mode"]/option[@value="MarkdownText" and @selected and text()="Markdown"]'));

        $request = $factory->createServerRequest('POST', '/bots')->withParsedBody([
            'name' => 'Новый бот', 'slug' => 'new-bot', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000',
        ]);
        self::assertSame(302, $controller->store($request, $responses->createResponse())->getStatusCode());
        self::assertSame('user', $pdo->query("SELECT owner_id FROM bots WHERE slug = 'new-bot'")->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT telegram_markdown_input FROM bots WHERE slug = 'new-bot'")->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT telegram_markdown_input FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testUserTelegramActionsUseSelectedRecipientAndConnection(): void
    {
        $pdo = $this->database();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('telegram', 'Telegram', ['bot_token' => 'saved-token']);
        $selectedId = $credentials->create('telegram', 'Другой Telegram', ['bot_token' => 'selected-token']);
        $statement = $pdo->prepare("UPDATE bots SET telegram_credential_id = ?, telegram_chat_id = 'safe-chat', answer_dir = 'tests/fixtures/digests', telegram_send_mode = 'text' WHERE id = 'bot'");
        $statement->execute([$id]);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"ok":true,"result":{"id":1,"username":"bot"}}'),
            new Response(200, [], '{"ok":true,"result":{"message_id":1}}'),
            new Response(200, [], '{"ok":true,"result":{"message_id":2}}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'user', new TelegramClient('https://telegram.example', new Client(['handler' => $stack])));
        $body = [
            '_tab' => 'telegram', 'telegram_credential_id' => $selectedId, 'telegram_chat_id' => '-100500_42',
            'answer_dir' => 'invalid/path', 'telegram_send_mode' => 'text', 'telegram_thread_id' => '99',
            'telegram_parse_mode' => 'HTML',
            'telegram_text_before' => 'before', 'telegram_text_after' => 'after',
        ];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/check-telegram')->withParsedBody($body);
        $response = $controller->checkTelegram($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('-100500_42', (string) $response->getBody());
        $response = $controller->sendDigest($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('Дайджест отправлен', (string) $response->getBody());
        self::assertCount(3, $history);
        foreach ([$history[1], $history[2]] as $call) {
            self::assertSame('/botselected-token/sendMessage', $call['request']->getUri()->getPath());
            $payload = json_decode((string) $call['request']->getBody(), true);
            self::assertSame('-100500', $payload['chat_id']);
            self::assertSame(42, $payload['message_thread_id']);
        }
        $digest = json_decode((string) $history[2]['request']->getBody(), true);
        self::assertStringContainsString('before', $digest['text']);
        self::assertStringContainsString('after', $digest['text']);
    }

    public function testUserCanFindRecipientWhenChatIdIsEmpty(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET telegram_chat_id = '' WHERE id = 'bot'");
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('telegram', 'Telegram', ['bot_token' => 'token']);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"ok":true,"result":{"id":1,"username":"bot"}}'),
            new Response(200, [], '{"ok":true,"result":[{"message":{"chat":{"id":12345,"first_name":"Пользователь","type":"private"}}}]}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'user', new TelegramClient('https://telegram.example', new Client(['handler' => $stack])));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/check-telegram')->withParsedBody([
            'telegram_credential_id' => $id, 'telegram_chat_id' => '',
        ]);
        $response = $controller->checkTelegram($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('name="telegram_chat_id" value="12345"', (string) $response->getBody());
        self::assertCount(2, $history);
        self::assertSame('/bottoken/getUpdates', $history[1]['request']->getUri()->getPath());
    }

    public function testUserRunUsesSelectedGigaChatConnectionAndSavedCatalog(): void
    {
        $pdo = $this->database();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('gigachat', 'GigaChat', [
            'client_id' => 'client', 'client_secret' => 'secret', 'auth_url' => 'https://auth.example/token',
            'api_url' => 'https://gigachat.example',
        ], 'Trusted-Model');
        $statement = $pdo->prepare("UPDATE bots SET gigachat_credential_id = ?, catalog_path = 'tests/fixtures/digests', answer_dir = '', gigachat_temperature = 0.3 WHERE id = 'bot'");
        $statement->execute([$id]);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"access_token":"access"}'),
            new Response(200, [], '{"model":"Trusted-Model","choices":[{"message":{"content":"Ответ модели"}}]}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'user', null, new GigachatClient(null, new Client(['handler' => $stack])));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/run')->withParsedBody([
            '_tab' => 'prompt', 'gigachat_credential_id' => $id, 'catalog_path' => 'invalid/path',
            'answer_dir' => 'tests/fixtures/digests', 'gigachat_temperature' => '2', 'prompt_template' => 'Промпт',
            'catalog_max_chars' => '60000', 'system_prompt' => 'Системная инструкция',
        ]);
        $response = $controller->run($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('Ответ модели', (string) $response->getBody());
        self::assertStringContainsString('data-active-tab="prompt"', (string) $response->getBody());
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . (string) $response->getBody());
        $xpath = new DOMXPath($document);
        self::assertCount(2, $xpath->query('//section[@data-panel="prompt"]//details[not(@open)]/pre'));
        self::assertCount(1, $xpath->query('//section[@data-panel="prompt"]//pre[text()="Ответ модели" and not(ancestor::details)]'));
        self::assertCount(2, $history);
        self::assertSame('gigachat.example', $history[1]['request']->getUri()->getHost());
        $payload = json_decode((string) $history[1]['request']->getBody(), true);
        self::assertSame('Trusted-Model', $payload['model']);
        self::assertSame(0.3, $payload['temperature']);
    }

    public function testUserValidationErrorKeepsExistingFormAndSchedule(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'user');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'prompt', 'catalog_max_chars' => '1', 'prompt_template' => 'проверка',
            'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'cron', 'schedule_hour' => '9', 'schedule_minute' => '30', 'schedule_days' => ['1', '2'],
            'telegram_text_before' => 'до', 'telegram_text_after' => 'после',
        ]);
        $html = (string) $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();

        self::assertStringContainsString('Максимум символов в запросе должен быть не меньше 1000', $html);
        self::assertStringContainsString('action="/bots/bot"', $html);
        self::assertStringContainsString('name="schedule_hour" value="9"', $html);
        self::assertStringContainsString('name="schedule_minute" value="30"', $html);
    }

    public function testAdministratorCanStillEditSchedule(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'admin');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'schedule', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'interval', 'interval_minutes' => '15', 'catalog_max_chars' => '60000',
        ]);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        $bot = $pdo->query("SELECT schedule_mode, interval_seconds FROM bots WHERE id = 'bot'")->fetch();
        self::assertSame('interval', $bot['schedule_mode']);
        self::assertSame(900, (int) $bot['interval_seconds']);
    }

    public function testUserCanSaveWeeklySchedule(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'user');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'schedule', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'cron', 'schedule_hour' => '14', 'schedule_minute' => '45',
            'schedule_days' => ['1', '3', '5'], 'catalog_max_chars' => '60000',
        ]);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/bots/bot#schedule', $response->getHeaderLine('Location'));
        self::assertSame('45 14 * * 1,3,5', $pdo->query("SELECT cron_expr FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testUserCanCheckSavedCatalogButCannotReplaceItsSettingsInRequest(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET catalog_path = 'tests/fixtures/digests', catalog_include_glob = '*.txt', catalog_max_files = 10 WHERE id = 'bot'");
        $controller = $this->controller($pdo, 'user');
        $audit = new AuditRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), $audit, $session);
        $auth->login(['id' => 'user', 'username' => 'user', 'role' => 'user']);
        $container = new Container();
        $container->set(GuestMiddleware::class, new GuestMiddleware($auth));
        $container->set(AuthMiddleware::class, new AuthMiddleware($auth, $session));
        $container->set(AdminMiddleware::class, new AdminMiddleware($auth));
        $container->set(BotController::class, $controller);
        $app = AppFactory::createFromContainer($container);
        (require dirname(__DIR__, 2) . '/config/routes.php')($app, $container);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/check-catalog')->withParsedBody([
            'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'catalog_path' => 'invalid/path', 'catalog_include_glob' => '*.md', 'catalog_max_chars' => '60000',
            'catalog_max_files' => '1', 'catalog_sort' => 'name',
            'schedule_mode' => 'manual',
        ]);
        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('first.txt', $html);
        self::assertStringNotContainsString('second.txt', $html);
        self::assertStringNotContainsString('invalid/path', $html);
        self::assertSame('tests/fixtures/digests', $pdo->query("SELECT catalog_path FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testConnectionTokenLimitIsUsedForManualAndScheduledRuns(): void
    {
        $pdo = $this->database();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('gigachat', 'ИИ', [
            'provider_type' => 'openai', 'openai_full_url' => true,
            'openai_api_url' => 'https://example.test/chat/completions', 'api_key' => 'key',
            'max_tokens' => 8192,
        ], 'model');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"choices":[{"message":{"content":"ответ"}}]}'),
            new Response(200, [], '{"choices":[{"message":{"content":"ответ"}}]}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'admin', null, new GigachatClient(null, new Client(['handler' => $stack])));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'gigachat', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000', 'gigachat_max_tokens' => '999',
            'gigachat_credential_id' => $id,
        ]);
        self::assertSame(302, $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getStatusCode());
        $bot = (new BotRepository($pdo))->find('bot');
        self::assertSame(2000, (int) $bot['gigachat_max_tokens']);
        foreach (['manual', 'schedule'] as $trigger) {
            $result = $controller->executePrompt(
                $bot, ['error' => null], ['messages' => [['role' => 'user', 'content' => 'тест']]], null, $trigger,
            );
            self::assertTrue($result['ok']);
        }
        foreach ($history as $call) {
            self::assertSame(8192, json_decode((string) $call['request']->getBody(), true)['max_tokens']);
        }
    }

    public function testBotSaveDoesNotChangeLegacyTokenLimit(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET gigachat_max_tokens = 8192 WHERE id = 'bot'");
        $controller = $this->controller($pdo, 'admin');
        $body = [
            '_tab' => 'gigachat', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000',
        ];
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $invalid = $factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body + ['gigachat_max_tokens' => '0']);
        self::assertSame(302, $controller->update($invalid, $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame(8192, (int) $pdo->query("SELECT gigachat_max_tokens FROM bots WHERE id = 'bot'")->fetchColumn());
        $request = $factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body);
        self::assertSame(302, $controller->update($request, $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame(8192, (int) $pdo->query("SELECT gigachat_max_tokens FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testDashboardShowsCredentialLinksToBothRolesAndJournalOnlyToAdmin(): void
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $stats = ['bots' => 1, 'requests_today' => 1, 'sends_today' => 2, 'telegram' => 1, 'gigachat' => 1, 'next_run' => null];
        $context = ['stats' => $stats, 'migrated' => true, 'today' => '2026-12-08'];
        $user = $twig->getEnvironment()->render('home.twig', $context + ['current_user' => ['role' => 'user']]);
        $admin = $twig->getEnvironment()->render('home.twig', $context + ['current_user' => ['role' => 'admin']]);

        foreach (['/credentials#telegram', '/credentials#gigachat'] as $link) {
            self::assertStringContainsString('href="' . $link, $user);
            self::assertStringContainsString('href="' . $link, $admin);
        }
        self::assertStringNotContainsString('href="/journal?category=send', $user);
        self::assertStringContainsString('href="/journal?category=send', $admin);
        self::assertStringContainsString('href="/bots"', $user);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $migration) {
            $pdo->exec((string) file_get_contents($migration));
        }
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES ('user', 'user', 'hash', 'user', 1, 1)");
        $pdo->exec("INSERT INTO bots (id, slug, name, created_at, updated_at, schedule_mode, cron_expr, interval_seconds, telegram_chat_id, answer_dir, owner_id)
            VALUES ('bot', 'digest-test', 'Бот', 1, 1, 'cron', '30 9 * * 1,2', 3600, 'старый чат', 'старый каталог', 'user')");
        return $pdo;
    }

    private function controller(PDO $pdo, string $role, ?TelegramClient $telegram = null, ?GigachatClient $gigachat = null): BotController
    {
        $audit = new AuditRepository($pdo);
        $users = new UserRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth($users, $audit, $session);
        $auth->login(['id' => 'user', 'username' => 'user', 'role' => $role]);
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $twig->getEnvironment()->addGlobal('current_user', ['id' => 'user', 'username' => 'user', 'role' => $role]);
        return new BotController(
            new BotRepository($pdo), new CredentialRepository($pdo, new Crypto(str_repeat('a', 32))),
            $audit, new AuditController($audit, $users, $twig), new CatalogScanner(['*'], dirname(__DIR__, 2)), new PromptRenderer(),
            $telegram ?? new TelegramClient(), $gigachat ?? new GigachatClient(), $auth, $session, $twig, $users,
        );
    }
}
