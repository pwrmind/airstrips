<?php

declare(strict_types=1);

namespace App\Support;

/**
 * CSRF-защита на основе сессии. Поддержка mock-режима для тестов.
 */
final class Csrf
{
    private const SESSION_KEY = 'csrf_token';

    private static ?string $mock = null;

    /** Только для тестов: подменить токен без сессии. */
    public static function setMock(?string $token): void
    {
        self::$mock = $token;
    }

    public static function token(): string
    {
        if (self::$mock !== null) {
            return self::$mock;
        }
        if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
            session_start();
        }
        if (empty($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(16));
        }
        return (string)$_SESSION[self::SESSION_KEY];
    }

    public static function verify(?string $token): bool
    {
        if ($token === null) {
            return false;
        }
        if (self::$mock !== null) {
            return hash_equals(self::$mock, $token);
        }
        return isset($_SESSION[self::SESSION_KEY])
            && hash_equals((string)$_SESSION[self::SESSION_KEY], $token);
    }

    private function __construct() {}
}
