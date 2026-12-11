<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Views\Twig;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\UserRepository;

final class AuditController
{
    private const PER_PAGE = 50;

    /** @var array<string, string> */
    private const TITLES = [
        'auth.login' => 'Вход',
        'auth.logout' => 'Выход',
        'auth.login_failed' => 'Неудачный вход',
        'auth.login_denied' => 'Вход запрещён',
        'bot.created' => 'Бот создан',
        'bot.updated' => 'Бот изменён',
        'bot.deleted' => 'Бот удалён',
        'bot.enabled' => 'Бот включён',
        'bot.disabled' => 'Бот выключен',
        'bot.duplicated' => 'Бот скопирован',
        'bot.run' => 'Запуск выполнен вручную',
        'run.failed' => 'Ошибка запуска по расписанию',
        'bot.digest_sent' => 'Сообщение отправлено вручную',
        'bot.telegram_test_sent' => 'Сообщение отправлено вручную',
        'credential.created' => 'Подключение создано',
        'credential.updated' => 'Подключение изменено',
        'credential.deleted' => 'Подключение удалено',
        'credential.tested' => 'Подключение проверено',
        'user.created' => 'Пользователь создан',
        'user.updated' => 'Пользователь изменён',
    ];

    public function __construct(
        private readonly AuditRepository $audit,
        private readonly UserRepository $users,
        private readonly Twig $twig,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'journal/index.twig', $this->journalData($request->getQueryParams()));
    }

    public function clear(Request $request, Response $response, array $args = []): Response
    {
        $body = (array) $request->getParsedBody();
        $userId = trim((string) ($body['user'] ?? ''));
        $category = (string) ($body['category'] ?? '');

        if (!in_array($category, ['all', 'login', 'change', 'ai', 'send'], true)) {
            throw new HttpBadRequestException($request, 'Неизвестный вид события.');
        }

        $botId = isset($args['id']) ? (string) $args['id'] : null;
        $this->audit->deleteFiltered($userId === '' ? null : $userId, $category, $botId);

        $query = ['user' => $userId, 'category' => $category];
        foreach (['from', 'to', 'range'] as $key) {
            if (isset($body[$key]) && is_string($body[$key])) {
                $query[$key] = $body[$key];
            }
        }

        $path = $botId === null ? '/journal' : '/bots/' . rawurlencode($botId);
        $url = $path . '?' . http_build_query($query) . ($botId === null ? '' : '#journal');

        return $response->withHeader('Location', $url)->withStatus(302);
    }

    /** @param array<string, mixed> $query
     *  @return array<string, mixed>
     */
    public function journalData(array $query, ?string $botId = null): array
    {
        $userId = trim((string) ($query['user'] ?? ''));
        $category = (string) ($query['category'] ?? 'all');
        $category = in_array($category, ['all', 'login', 'change', 'ai', 'send'], true) ? $category : 'all';
        $page = max(1, (int) ($query['page'] ?? 1));

        $dateFrom = trim((string) ($query['from'] ?? ''));
        $dateTo = trim((string) ($query['to'] ?? ''));

        // По умолчанию — сегодня. «Все» приходит с range=all и снимает ограничение.
        $showAll = (string) ($query['range'] ?? '') === 'all';

        if (!$showAll && $dateFrom === '' && $dateTo === '') {
            $dateFrom = $dateTo = (new \DateTimeImmutable('today'))->format('Y-m-d');
        }

        if ($dateFrom === '' && $dateTo !== '') {
            $dateFrom = $dateTo;
        }
        if ($dateTo === '' && $dateFrom !== '') {
            $dateTo = $dateFrom;
        }

        $from = null;
        $to = null;

        if ($dateFrom !== '') {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);

            if ($start === false || $end === false) {
                $dateFrom = '';
                $dateTo = '';
            } else {
                if ($end < $start) {
                    [$start, $end] = [$end, $start];
                }

                $dateFrom = $start->format('Y-m-d');
                $dateTo = $end->format('Y-m-d');
                $from = $start->getTimestamp() * 1000;
                $to = ($end->getTimestamp() + 86_400) * 1000;
            }
        }

        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');
        $weekStart = (new \DateTimeImmutable('monday this week'))->format('Y-m-d');
        $monthStart = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');

        // Какая кнопка периода выбрана — подсвечиваем её в интерфейсе.
        $range = match (true) {
            $from === null => 'all',
            $dateFrom === $today && $dateTo === $today => 'today',
            $dateFrom === $yesterday && $dateTo === $yesterday => 'yesterday',
            $dateFrom === $weekStart && $dateTo === $today => 'week',
            $dateFrom === $monthStart && $dateTo === $today => 'month',
            default => 'custom',
        };

        $total = $this->audit->countFiltered($userId === '' ? null : $userId, $category, $from, $to, $botId);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);

        $rows = $this->audit->search(
            $userId === '' ? null : $userId,
            $category,
            $from,
            $to,
            self::PER_PAGE,
            ($page - 1) * self::PER_PAGE,
            $botId,
        );

        foreach ($rows as &$row) {
            $row['title'] = self::TITLES[(string) $row['action']] ?? (string) $row['action'];
            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            $row['is_error'] = in_array($row['action'], ['run.failed', 'auth.login_failed', 'auth.login_denied'], true)
                || (is_array($payload) && !empty($payload['error']));
            $row['description'] = $row['action'] === 'run.failed' && is_array($payload)
                ? (string) ($payload['error'] ?? '') : '';
            if ($row['action'] === 'bot.run' && is_array($payload) && ($payload['trigger'] ?? null) === 'schedule') {
                $row['title'] = 'Запрос в ИИ выполнен автоматически';
            }
            if ($row['action'] === 'bot.digest_sent') {
                $payload = json_decode((string) ($row['payload'] ?? ''), true);
                if (is_array($payload) && ($payload['trigger'] ?? null) === 'schedule') {
                    $row['title'] = 'Сообщение отправлено автоматически';
                }
            }
            $row['category'] = match (AuditRepository::category((string) $row['action'])) {
                'login' => 'Вход',
                'ai' => 'Запрос в ИИ',
                'send' => 'Отправка в TG',
                default => 'Изменение',
            };
        }
        unset($row);

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'users' => $this->users->all(),
            'filter_user' => $userId,
            'filter_category' => $category,
            'filter_from' => $dateFrom,
            'filter_to' => $dateTo,
            'range' => $range,
            'today' => $today,
            'yesterday' => $yesterday,
            'week_start' => $weekStart,
            'month_start' => $monthStart,
        ];
    }
}
