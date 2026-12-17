<?php

declare(strict_types=1);

namespace App\Slices;

use App\Domain\DomainEvent;
use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\DomainResult;
use App\Support\Json;

/**
 * Приём заявки с лендинга: валидация, honeypot-защита, запись LeadCreated.
 * Публичный срез — CSRF не требуется (для JSON-формата), honeypot заменяет капчу.
 */
final class SubmitLeadSlice extends BaseSlice
{
    protected bool $skipCsrf = true;

    /** UTM-параметры и метки рекламных систем, сохраняемые вместе с лидом. */
    private const TRACKING_FIELDS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid',
    ];

    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!$this->isPost($request)) {
            return DomainResult::failure('Метод не поддерживается.');
        }

        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Полоса не определена.');
        }

        $post   = $request['post'] ?? [];
        $get    = $request['get'] ?? [];
        $isSpam = !empty($post['website']); // honeypot: заполненное скрытое поле = бот

        $name    = trim((string)($post['name'] ?? ''));
        $contact = trim((string)($post['contact'] ?? ''));

        if (!$isSpam && ($name === '' || $contact === '')) {
            return DomainResult::failure('Заполните имя и контакт.');
        }

        $leadId  = 'lead_' . bin2hex(random_bytes(6));
        $payload = $this->buildPayload($post, $get, $strip, $name, $contact, $isSpam);

        $events->append(DomainEvent::raise('LeadCreated', $leadId, $payload));

        if (!empty($request['is_json'])) {
            return DomainResult::success(Json::render([
                'ok'      => true,
                'lead_id' => $leadId,
                'spam'    => $isSpam,
            ]));
        }

        return DomainResult::success('<div class="alert alert-success">Заявка принята.</div>');
    }

    private function buildPayload(array $post, array $get, array $strip, string $name, string $contact, bool $isSpam): array
    {
        $payload = [
            'name'       => $name,
            'contact'    => $contact,
            'message'    => trim((string)($post['message'] ?? '')),
            'strip_id'   => $strip['id'] ?? null,
            'domain'     => $strip['domain'] ?? null,
            'ip'         => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'is_privacy_accepted' => !empty($post['is_privacy_accepted']),
            'privacy_accepted_at' => !empty($post['is_privacy_accepted']) ? date('Y-m-d H:i:s') : null,
            'is_spam'    => $isSpam,
        ];

        foreach (self::TRACKING_FIELDS as $field) {
            $payload[$field] = $post[$field] ?? $get[$field] ?? null;
        }

        return $payload;
    }
}
