<?php

declare(strict_types=1);

namespace App\Domain;

use App\Infrastructure\FileEventStore;

/**
 * Агрегат «Лид»: состояние восстанавливается («складывается») из потока событий.
 * Поддерживаемые события: LeadCreated, LeadStatusUpdated.
 */
final class LeadAggregate
{
    public const STATUS_NEW       = 'NEW';
    public const STATUS_PROCESSED = 'PROCESSED';
    public const STATUS_REJECTED  = 'REJECTED';
    public const STATUS_SPAM      = 'SPAM';

    public const STATUSES = [self::STATUS_NEW, self::STATUS_PROCESSED, self::STATUS_REJECTED, self::STATUS_SPAM];

    public string $id;
    public string $status = self::STATUS_NEW;
    public array  $data = [];

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /**
     * Восстанавливает агрегат из списка событий конкретного агрегата.
     *
     * @param DomainEvent[] $events
     */
    public static function fromEvents(string $aggregateId, array $events): self
    {
        $agg = new self($aggregateId);
        foreach ($events as $e) {
            $agg->apply($e);
        }
        return $agg;
    }

    /** Читает все события агрегата из хранилища и восстанавливает состояние. */
    public static function load(FileEventStore $events, string $aggregateId): self
    {
        return self::fromEvents($aggregateId, $events->byAggregate($aggregateId));
    }

    public function apply(DomainEvent $e): void
    {
        switch ($e->eventType) {
            case 'LeadCreated':
                $this->data = array_merge($this->data, $e->payload);
                $this->data['id'] = $this->id;
                $this->data['created_at'] = $e->occurredAt;
                $this->status = self::STATUS_NEW;
                break;

            case 'LeadStatusUpdated':
                $this->status = (string)($e->payload['status'] ?? $this->status);
                $this->data['status'] = $this->status;
                $this->data['updated_at'] = $e->occurredAt;
                break;
        }
    }

    public function toArray(): array
    {
        return array_merge($this->data, [
            'id'     => $this->id,
            'status' => $this->status,
        ]);
    }
}
