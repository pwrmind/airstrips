<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\CrmAuth;
use App\Support\DomainResult;
use App\Support\Json;

/**
 * Удаление полосы из CRM.
 */
final class StripDeleteSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return Json::error('Unauthorized', 401);
        }
        if (!$this->verifyCsrf($request)) {
            return Json::error('CSRF', 403);
        }

        $id = (string)($request['post']['id'] ?? '');
        if ($id !== '') {
            $strips->delete($id);
        }

        return DomainResult::success(Json::render(['ok' => true]));
    }
}
