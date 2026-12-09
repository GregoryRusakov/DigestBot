<?php

declare(strict_types=1);

namespace DigestBot\Security;

use RuntimeException;

/**
 * Симметричное шифрование секретов (client_secret, токены Telegram) ключом приложения.
 * Ключ берётся из APP_KEY либо из файла data/app.key, который создаётся при первом запуске.
 */
final class Crypto
{
    private const CIPHER = 'secretbox';

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Ключ шифрования должен быть длиной 32 байта.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function encrypt(array $data): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE),
            $nonce,
            $this->key
        );

        return base64_encode($nonce . $cipher);
    }

    /**
     * @return array<string, mixed>
     */
    public function decrypt(string $payload): array
    {
        $raw = base64_decode($payload, true);

        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Не удалось прочитать секрет: повреждённые данные.');
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);

        if ($plain === false) {
            throw new RuntimeException('Не удалось расшифровать секрет: неверный ключ приложения.');
        }

        $data = json_decode($plain, true);

        if (!is_array($data)) {
            throw new RuntimeException('Секрет повреждён.');
        }

        return $data;
    }

    public static function algorithm(): string
    {
        return self::CIPHER;
    }
}
