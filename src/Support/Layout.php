<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Оборачивание контента в макет (_layout.<name>.phtml) и страницы ошибок.
 */
final class Layout
{
    public static function render(string $layout, string $title, string $contentHtml, array $extra = []): string
    {
        return View::render('_layout.' . $layout, array_merge([
            'title'       => $title,
            'contentHtml' => $contentHtml,
            'csrf'        => Csrf::token(),
        ], $extra));
    }

    /** Страница ошибки с корректным HTTP-кодом. */
    public static function error(int $code, string $title, string $message, string $layout = 'public'): string
    {
        if (!headers_sent()) {
            http_response_code($code);
        }
        $inner = View::render('error', ['title' => $title, 'message' => $message]);
        return self::render($layout, $title, $inner);
    }

    /** Ответ «страница недоступна здесь» — редирект на админский хост. */
    public static function redirectToAdmin(array $config): string
    {
        $firstHost = $config['admin_hosts'][0] ?? 'localhost';
        if (!headers_sent()) {
            http_response_code(302);
            header('Location: http://' . $firstHost . '/?action=crm_login');
        }
        return '<script>location.href="http://' . View::e($firstHost) . '/?action=crm_login";</script>';
    }

    private function __construct() {}
}
