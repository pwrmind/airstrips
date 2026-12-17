<?php

declare(strict_types=1);

/**
 * Автозагрузчик классов App\* (PSR-4 без composer).
 */

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen('App\\')));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});
