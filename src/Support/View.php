<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Простой шаблонизатор: рендерит views/<template>.phtml с изоляцией переменных.
 */
final class View
{
    private const VIEWS_DIR = __DIR__ . '/../../views';

    /** Рендерит шаблон без макета. */
    public static function render(string $template, array $data = []): string
    {
        // Защита от directory traversal в имени шаблона.
        if (!preg_match('#^[a-zA-Z0-9_\-/]+$#', $template)) {
            throw new RuntimeException("Недопустимое имя шаблона: {$template}");
        }

        $path = self::VIEWS_DIR . '/' . $template . '.phtml';
        if (!is_file($path)) {
            throw new RuntimeException("View not found: {$template}");
        }

        $level = ob_get_level();
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $path;
            return (string)ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /** Экранирование для HTML-вывода. */
    public static function e(?string $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    private function __construct() {}
}
