<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Отправка JSON-ответа (устанавливает заголовки, возвращает тело).
 */
final class Json
{
    public static function render(mixed $data, int $status = 200): string
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        return (string)json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    /** Единый формат JSON-ошибки для CRM/API-срезов. */
    public static function error(string $message, int $status = 400): DomainResult
    {
        return DomainResult::success(self::render(['ok' => false, 'error' => $message], $status));
    }

    private function __construct() {}
}
