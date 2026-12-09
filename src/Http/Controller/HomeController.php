<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use DateTimeImmutable;
use DateTimeZone;
use DigestBot\Repository\UsageRepository;
use DigestBot\Security\Auth;
use DigestBot\Service\Schedule\ScheduleCalculator;
use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Throwable;

final class HomeController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Twig $twig,
        private readonly Auth $auth,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $stats = [
            'bots' => 0,
            'requests_today' => 0,
            'next_run' => null,
            'next_bot_id' => null,
            'next_timezone' => null,
            'sends_today' => 0,
            'telegram' => 0,
            'gigachat' => 0,
        ];
        $migrated = true;

        $today = new DateTimeImmutable('today');
        $dayStart = $today->getTimestamp() * 1000;
        $dayEnd = $today->modify('+1 day')->getTimestamp() * 1000;

        try {
            $ownerId = $this->auth->isAdmin() ? null : (string) ($this->auth->user()['id'] ?? '');
            $ownerFilter = $ownerId === null ? '' : ' AND owner_id = :owner_id';
            $parameters = $ownerId === null ? [] : ['owner_id' => $ownerId];
            $statement = $this->pdo->prepare('SELECT COUNT(*) FROM bots WHERE deleted_at IS NULL' . $ownerFilter);
            $statement->execute($parameters);
            $stats['bots'] = (int) $statement->fetchColumn();

            $usage = (new UsageRepository($this->pdo))->countBetween($dayStart, $dayEnd);
            $stats['requests_today'] = $usage['gigachat_request'];
            $stats['sends_today'] = $usage['telegram_message'];

            $statement = $this->pdo->prepare("SELECT * FROM bots WHERE enabled = 1 AND deleted_at IS NULL AND schedule_mode IN ('cron', 'interval')" . $ownerFilter);
            $statement->execute($parameters);
            $bots = $statement->fetchAll();
            $calculator = new ScheduleCalculator($this->pdo);
            $now = new DateTimeImmutable();
            foreach ($bots as $bot) {
                try {
                    new DateTimeZone((string) $bot['timezone']);
                    $next = max($now->getTimestamp(), $calculator->nextAt($bot, $now));
                } catch (PDOException $e) {
                    throw $e;
                } catch (Throwable) {
                    continue;
                }

                if ($stats['next_run'] === null || $next < $stats['next_run']) {
                    $stats['next_run'] = $next;
                    $stats['next_bot_id'] = (string) $bot['id'];
                    $stats['next_timezone'] = (string) $bot['timezone'];
                }
            }

            $statement = $this->pdo->prepare('SELECT type, COUNT(*) AS total FROM credentials GROUP BY type');
            $statement->execute();
            foreach ($statement->fetchAll() as $row) {
                if ($row['type'] === 'telegram') {
                    $stats['telegram'] = (int) $row['total'];
                } elseif ($row['type'] === 'gigachat') {
                    $stats['gigachat'] = (int) $row['total'];
                }
            }
        } catch (PDOException) {
            $migrated = false;
        }

        return $this->twig->render($response, 'home.twig', [
            'stats' => $stats,
            'migrated' => $migrated,
            'today' => date('Y-m-d'),
            'now' => time(),
        ]);
    }
}
