<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\Csrf;
use App\Support\DomainResult;

/**
 * Базовый ADR-срез: чистая единица поведения приложения.
 * Получает зависимости + нормализованный массив запроса, возвращает DomainResult.
 */
abstract class BaseSlice
{
    /** Срезы публичного контура (лендинги) могут не требовать CSRF. */
    protected bool $skipCsrf = false;

    abstract public function __invoke(
        FileEventStore $events,
        StripStore $strips,
        array $config,
        array $request
    ): DomainResult;

    protected function verifyCsrf(array $request): bool
    {
        if ($this->skipCsrf) {
            return true;
        }
        return Csrf::verify($request['post']['csrf_token'] ?? null);
    }

    /** Метод HTTP-запроса. */
    protected function method(array $request): string
    {
        return strtoupper((string)($request['method'] ?? 'GET'));
    }

    protected function isPost(array $request): bool
    {
        return $this->method($request) === 'POST';
    }
}
