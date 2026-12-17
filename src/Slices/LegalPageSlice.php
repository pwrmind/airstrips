<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\DomainResult;
use App\Support\Layout;
use App\Support\StripRules;
use App\Support\View;

/**
 * Правовые страницы лендинга (152-ФЗ): /privacy и /consent.
 * Реквизиты оператора берутся из полосы с наследованием значений из конфига.
 */
final class LegalPageSlice extends BaseSlice
{
    private const TITLES = [
        'privacy_page' => 'Политика конфиденциальности',
        'consent_page' => 'Согласие на обработку персональных данных',
    ];

    public function __construct(private string $page) {}

    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Страница недоступна для этого домена.');
        }

        $strip = StripRules::withEffective($strip, $config);
        $title = self::TITLES[$this->page] ?? 'Документ';

        $content = View::render($this->page, ['strip' => $strip]);

        return DomainResult::success(Layout::render('public', $title, $content, [
            'strip' => $strip,
        ]));
    }
}
