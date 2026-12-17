<?php

declare(strict_types=1);

namespace App\Slices;

use App\Domain\DomainEvent;
use App\Domain\LeadAggregate;
use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\Csrf;
use App\Support\DomainResult;
use App\Support\Layout;
use App\Support\View;

/**
 * CRM-дашборд: лиды, полосы, события и KPI.
 * Данные собираются через DashboardData — общий источник для HTML- и API-версии.
 */
final class CrmDashboardSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!\App\Support\CrmAuth::isAuthenticated()) {
            return DomainResult::success($this->redirect('?action=crm_login'));
        }

        $initial = DashboardData::build($events, $strips);

        $content = View::render('crm_dashboard', [
            'initialJson' => json_encode($initial, JSON_UNESCAPED_UNICODE),
            'csrf'        => Csrf::token(),
        ]);

        return DomainResult::success(Layout::render('crm', 'Airstrips CRM', $content));
    }

    private function redirect(string $to): string
    {
        if (!headers_sent()) {
            http_response_code(302);
            header('Location: ' . $to);
        }
        return '<script>location.href="' . View::e($to) . '";</script>';
    }
}

/**
 * Сборка данных дашборда из event store и реестра полос.
 */
final class DashboardData
{
    /** @return array{leads: array[], strips: array[], events: array[], stats: array} */
    public static function build(FileEventStore $events, StripStore $strips): array
    {
        $allEvents = $events->all();

        // Группировка событий по агрегатам и «свёртка» лидов.
        $byAggregate = [];
        foreach ($allEvents as $e) {
            $byAggregate[$e->aggregateId][] = $e;
        }

        $leads = [];
        foreach ($byAggregate as $aggId => $aggEvents) {
            if (($aggEvents[0]->eventType ?? '') === 'LeadCreated') {
                $leads[] = LeadAggregate::fromEvents($aggId, $aggEvents)->toArray();
            }
        }
        usort($leads, static fn(array $a, array $b): int => strcmp(
            (string)($b['created_at'] ?? ''),
            (string)($a['created_at'] ?? '')
        ));

        return [
            'leads'  => $leads,
            'strips' => array_reverse($strips->all()),
            'events' => array_map(
                static fn(DomainEvent $e): array => $e->toArray(),
                array_reverse($allEvents)
            ),
            'stats'  => self::stats($leads),
        ];
    }

    private static function stats(array $leads): array
    {
        return [
            'total' => count($leads),
            'new'   => count(array_filter($leads, static fn(array $l): bool => ($l['status'] ?? '') === LeadAggregate::STATUS_NEW)),
            'today' => count(array_filter(
                $leads,
                static fn(array $l): bool => str_starts_with((string)($l['created_at'] ?? ''), date('Y-m-d'))
            )),
        ];
    }

    private function __construct() {}
}
