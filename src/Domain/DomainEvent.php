<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Событие предметной области (Event Sourcing).
 * Неизменяемая запись о факте, произошедшем с агрегатом.
 */
final class DomainEvent
{
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $aggregateId,
        public array  $payload,
        public string $occurredAt,
        public int    $version = 1
    ) {}

    /** Фабрика: создаёт событие со сгенерированным id и текущим временем. */
    public static function raise(string $eventType, string $aggregateId, array $payload): self
    {
        return new self(
            'evt_' . bin2hex(random_bytes(6)),
            $eventType,
            $aggregateId,
            $payload,
            date('Y-m-d H:i:s')
        );
    }

    /** @return array Серализованное представление для журнала событий. */
    public function toArray(): array
    {
        return [
            'event_id'     => $this->eventId,
            'event_type'   => $this->eventType,
            'aggregate_id' => $this->aggregateId,
            'payload'      => $this->payload,
            'occurred_at'  => $this->occurredAt,
            'version'      => $this->version,
        ];
    }

    public static function fromArray(array $d): self
    {
        return new self(
            (string)($d['event_id'] ?? ''),
            (string)($d['event_type'] ?? ''),
            (string)($d['aggregate_id'] ?? ''),
            is_array($d['payload'] ?? null) ? $d['payload'] : [],
            (string)($d['occurred_at'] ?? ''),
            (int)($d['version'] ?? 1)
        );
    }
}
