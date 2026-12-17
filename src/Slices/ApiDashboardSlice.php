<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\CrmAuth;
use App\Support\DomainResult;
use App\Support\Json;

/**
 * JSON-API дашборда для Alpine.js (обновление без перезагрузки страницы).
 */
final class ApiDashboardSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return Json::error('Unauthorized', 401);
        }

        return DomainResult::success(Json::render(
            ['ok' => true] + DashboardData::build($events, $strips)
        ));
    }
}
