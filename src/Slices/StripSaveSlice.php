<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\CrmAuth;
use App\Support\DomainResult;
use App\Support\Json;

/**
 * Создание/обновление полосы из CRM. Валидация: обязательные поля,
 * уникальность домена, whitelist статуса, нормализация домена в StripStore.
 */
final class StripSaveSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!$this->authorize($request)) {
            return $this->authFailure($request);
        }

        $post   = $request['post'] ?? [];
        $domain = StripStore::normalizeDomain((string)($post['domain'] ?? ''));
        $title  = trim((string)($post['title'] ?? ''));

        if ($domain === '' || $title === '') {
            return Json::error('Домен и заголовок обязательны', 422);
        }

        $id = isset($post['id']) && $post['id'] !== '' ? (string)$post['id'] : null;
        if ($strips->domainTaken($domain, $id)) {
            return Json::error('Домен уже занят другой полосой', 422);
        }

        $strip = $strips->upsert([
            'id'       => $id,
            'domain'   => $domain,
            'title'    => $title,
            'template' => trim((string)($post['template'] ?? '')) ?: (string)($config['default_template'] ?? 'default'),
            'status'   => in_array($post['status'] ?? '', StripStore::STATUSES, true)
                ? (string)$post['status']
                : StripStore::STATUS_ACTIVE,
            'operator_name'          => trim((string)($post['operator_name'] ?? '')) ?: null,
            'operator_inn'           => trim((string)($post['operator_inn'] ?? '')) ?: null,
            'operator_email'         => trim((string)($post['operator_email'] ?? '')) ?: null,
            'consent_validity_years' => ($post['consent_validity_years'] ?? '') !== ''
                ? max(1, (int)$post['consent_validity_years'])
                : null,
        ]);

        return DomainResult::success(Json::render(['ok' => true, 'strip' => $strip]));
    }

    private function authorize(array $request): bool
    {
        return CrmAuth::isAuthenticated() && $this->verifyCsrf($request);
    }

    private function authFailure(array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return Json::error('Unauthorized', 401);
        }
        return Json::error('CSRF', 403);
    }
}
