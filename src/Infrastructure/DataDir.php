<?php

declare(strict_types=1);

namespace App\Infrastructure;

/**
 * Общие утилиты файлового хранилища: нормализация домена и подготовка data-директории.
 */
final class DataDir
{
    /**
     * Приводит Host / домен к каноническому виду:
     * нижний регистр, без порта (:8080) и без ведущего www.
     */
    public static function normalizeDomain(string $raw): string
    {
        $d = strtolower(trim($raw));
        $d = explode(':', $d)[0];
        $d = (string)preg_replace('/^www\./', '', $d);
        return trim($d);
    }

    /** Гарантирует существование data-директории и возвращает путь к файлу в ней. */
    public static function file(string $dataDir, string $filename): string
    {
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0775, true);
        }
        return rtrim($dataDir, '/\\') . '/' . $filename;
    }

    private function __construct() {}
}
