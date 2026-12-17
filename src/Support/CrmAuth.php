<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Простейшая сессионная авторизация CRM по паролю из конфига.
 * Поддержка mock-режима для тестов.
 */
final class CrmAuth
{
    private const SESSION_KEY = 'crm_auth';

    private static ?array $mock = null;

    /** Только для тестов: подменить состояние авторизации. */
    public static function setMock(?array $state): void
    {
        self::$mock = $state;
    }

    public static function login(): void
    {
        if (self::$mock !== null) {
            self::$mock['auth'] = true;
            return;
        }
        // Защита от session fixation.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION[self::SESSION_KEY] = true;
    }

    public static function logout(): void
    {
        if (self::$mock !== null) {
            self::$mock['auth'] = false;
            return;
        }
        unset($_SESSION[self::SESSION_KEY]);
    }

    public static function isAuthenticated(): bool
    {
        if (self::$mock !== null) {
            return !empty(self::$mock['auth']);
        }
        return !empty($_SESSION[self::SESSION_KEY]);
    }

    /** Проверка пароля из config ('crm_password'). */
    public static function checkPassword(array $config, string $password): bool
    {
        $expected = (string)($config['crm_password'] ?? '');
        return $expected !== '' && hash_equals($expected, $password);
    }

    private function __construct() {}
}
