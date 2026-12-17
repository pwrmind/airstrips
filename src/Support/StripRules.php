<?php

declare(strict_types=1);

namespace App\Support;

use App\Infrastructure\DataDir;
use App\Infrastructure\StripStore;

/**
 * Доменные вычисления над полосой: эффективные реквизиты оператора (152-ФЗ)
 * с наследованием значений по умолчанию из config.
 */
final class StripRules
{
    /**
     * Возвращает копию полосы с полями effective_*:
     * если реквизиты не заданы на полосе, берутся значения по умолчанию из конфига.
     */
    public static function withEffective(array $strip, array $config): array
    {
        $defaults = $config['operator_defaults'] ?? [];

        $map = [
            'operator_name'           => 'effective_operator_name',
            'operator_inn'            => 'effective_operator_inn',
            'operator_email'          => 'effective_operator_email',
            'consent_validity_years'  => 'effective_consent_years',
        ];

        foreach ($map as $field => $effectiveField) {
            $value = $strip[$field] ?? $defaults[$field] ?? null;
            $strip[$effectiveField] = $value;
        }

        if (($strip['effective_consent_years'] ?? null) === null || $strip['effective_consent_years'] === '') {
            $strip['effective_consent_years'] = 3;
        }
        $strip['effective_consent_years'] = max(1, (int)$strip['effective_consent_years']);

        return $strip;
    }

    /** Активна ли полоса? */
    public static function isActive(array $strip): bool
    {
        return ($strip['status'] ?? StripStore::STATUS_ACTIVE) === StripStore::STATUS_ACTIVE;
    }

    /** Валидирует и нормализует имя шаблона; при отсутствии файла — 'default'. */
    public static function resolveTemplate(?string $template): string
    {
        $name = trim((string)$template);
        if ($name === '' || !preg_match('/^[a-z0-9_-]+$/i', $name)) {
            return 'default';
        }
        if (!is_file(DataDir::file(__DIR__ . '/../../views', 'landing_' . $name . '.phtml'))) {
            return 'default';
        }
        return $name;
    }

    private function __construct() {}
}
