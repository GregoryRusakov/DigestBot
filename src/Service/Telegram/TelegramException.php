<?php

declare(strict_types=1);

namespace DigestBot\Service\Telegram;

use RuntimeException;
use Throwable;

/**
 * Ошибка обмена с Bot API. Сообщение пригодно для показа человеку:
 * токен в текст не попадает.
 */
final class TelegramException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
