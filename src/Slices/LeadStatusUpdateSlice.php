<?php

declare(strict_types=1);

namespace App\Slices;

use App\Domain\DomainEvent;
use App\Domain\LeadAggregate;
use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\CrmAuth;
use App\Support\DomainResult;
use App\Support\Json;

/**
 * Изменение статуса лида: дописывает событие LeadStatusUpdated в журнал.
 */
final class LeadStatusUpdateSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return Json::error('Unauthorized', 401);
        }
        if (!$this->verifyCsrf($request)) {
            return Json::error('CSRF', 403);
        }

        $leadId = (string)($request['post']['lead_id'] ?? '');
        $status = (string)($request['post']['status'] ?? '');

        if ($leadId === '' || !in_array($status, LeadAggregate::STATUSES, true)) {
            return Json::error('Неверные параметры', 422);
        }

        $events->append(DomainEvent::raise('LeadStatusUpdated', $leadId, ['status' => $status]));

        return DomainResult::success(Json::render([
            'ok'      => true,
            'lead_id' => $leadId,
            'status'  => $status,
        ]));
    }
}
