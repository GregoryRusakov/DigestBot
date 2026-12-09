<?php

declare(strict_types=1);

namespace DigestBot\Service\Gigachat;

use RuntimeException;
use Throwable;

/**
 * Ошибка обмена с GigaChat. Текст пригоден для показа человеку:
 * секреты в сообщение не попадают.
 */
final class GigachatException extends RuntimeException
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
