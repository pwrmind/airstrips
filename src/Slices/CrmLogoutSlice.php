<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\CrmAuth;
use App\Support\DomainResult;
use App\Support\View;

/**
 * Выход из CRM.
 */
final class CrmLogoutSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        CrmAuth::logout();

        $to = '?action=crm_login';
        if (!headers_sent()) {
            http_response_code(302);
            header('Location: ' . $to);
        }
        return DomainResult::success('<script>location.href="' . View::e($to) . '";</script>');
    }
}
