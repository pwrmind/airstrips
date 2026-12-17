<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\DomainEvent;

/**
 * Хранилище событий в формате JSON Lines (events.jsonl).
 * Одна строка = одно событие. Запись атомарная (FILE_APPEND | LOCK_EX).
 */
final class FileEventStore
{
    private string $path;

    public function __construct(string $dataDir)
    {
        $this->path = DataDir::file($dataDir, 'events.jsonl');
    }

    public function append(DomainEvent $event): void
    {
        $line = json_encode($event->toArray(), JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }

    /** @return DomainEvent[] Все события журнала в порядке записи. */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $lines  = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $events = [];
        foreach ($lines as $line) {
            $d = json_decode($line, true);
            if (is_array($d)) {
                $events[] = DomainEvent::fromArray($d);
            }
        }
        return $events;
    }

    /** @return DomainEvent[] События одного агрегата. */
    public function byAggregate(string $aggregateId): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn(DomainEvent $e): bool => $e->aggregateId === $aggregateId
        ));
    }
}
