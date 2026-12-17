<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Результат работы ADR-среза: успех с payload (HTML/JSON-строка) либо ошибка.
 */
final class DomainResult
{
    private function __construct(
        private bool   $ok,
        private mixed  $data = null,
        private string $error = ''
    ) {}

    public static function success(mixed $data = null): self
    {
        return new self(true, $data);
    }

    public static function failure(string $error): self
    {
        return new self(false, null, $error);
    }

    public function isSuccess(): bool
    {
        return $this->ok;
    }

    public function isFailure(): bool
    {
        return !$this->ok;
    }

    public function getData(): mixed
    {
        return $this->data;
    }

    public function getError(): string
    {
        return $this->error;
    }
}
