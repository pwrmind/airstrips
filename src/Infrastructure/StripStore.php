<?php

declare(strict_types=1);

namespace App\Infrastructure;

/**
 * Реестр «полос» (лендингов) в data/strips.json.
 * Полоса связывает домен с шаблоном лендинга и юридическими реквизитами оператора.
 */
final class StripStore
{
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_DRAFT  = 'DRAFT';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_DRAFT];

    /** Поля полосы, редактируемые из CRM. */
    private const EDITABLE_FIELDS = [
        'domain', 'title', 'template', 'status',
        'operator_name', 'operator_inn', 'operator_email', 'consent_validity_years',
    ];

    private string $path;

    public function __construct(string $dataDir)
    {
        $this->path = DataDir::file($dataDir, 'strips.json');
    }

    /** @deprecated см. DataDir::normalizeDomain(); оставлено для совместимости. */
    public static function normalizeDomain(string $raw): string
    {
        return DataDir::normalizeDomain($raw);
    }

    /** @return array[] Все полосы. */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($this->path), true);
        return is_array($data) ? $data : [];
    }

    public function saveAll(array $strips): void
    {
        file_put_contents(
            $this->path,
            json_encode(array_values($strips), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $s) {
            if (($s['id'] ?? '') === $id) {
                return $s;
            }
        }
        return null;
    }

    /** Возвращает активную полосу по домену (с нормализацией host). */
    public function findByDomain(string $rawHost): ?array
    {
        $domain = DataDir::normalizeDomain($rawHost);
        if ($domain === '') {
            return null;
        }
        foreach ($this->all() as $s) {
            if (($s['domain'] ?? '') === $domain && ($s['status'] ?? self::STATUS_ACTIVE) === self::STATUS_ACTIVE) {
                return $s;
            }
        }
        return null;
    }

    /** Занят ли домен другой полосой? */
    public function domainTaken(string $domain, ?string $exceptId = null): bool
    {
        foreach ($this->all() as $s) {
            if (($s['domain'] ?? '') === $domain && ($s['id'] ?? '') !== (string)$exceptId) {
                return true;
            }
        }
        return false;
    }

    /**
     * Создаёт или обновляет полосу. Домен нормализуется автоматически.
     *
     * @param array $strip Входные поля (может содержать id === null для создания).
     */
    public function upsert(array $strip): array
    {
        if (isset($strip['domain'])) {
            $strip['domain'] = DataDir::normalizeDomain((string)$strip['domain']);
        }

        // Отбрасываем пустые/неизвестные поля, чтобы не затирать существующие значения.
        $strip = array_filter(
            array_intersect_key($strip, array_flip(self::EDITABLE_FIELDS)),
            static fn($v): bool => $v !== null && $v !== ''
        ) + ['id' => $strip['id'] ?? null];

        $strips = $this->all();
        $id     = $strip['id'] ?: ('strip_' . bin2hex(random_bytes(4)));
        $strip['id']         = $id;
        $strip['updated_at'] = date('Y-m-d H:i:s');

        $found = false;
        foreach ($strips as &$s) {
            if (($s['id'] ?? '') === $id) {
                $s = array_merge($s, $strip);
                $found = true;
                break;
            }
        }
        unset($s);

        if (!$found) {
            $strip['created_at'] = date('Y-m-d H:i:s');
            $strips[] = $strip;
        }

        $this->saveAll($strips);
        return $strip;
    }

    public function delete(string $id): void
    {
        $strips = array_values(array_filter(
            $this->all(),
            static fn(array $s): bool => ($s['id'] ?? '') !== $id
        ));
        $this->saveAll($strips);
    }
}
