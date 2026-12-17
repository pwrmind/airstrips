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
 * Публичный лендинг полосы: рендерит шаблон views/landing_<template>.phtml
 * внутри публичного макета. Работает и в preview-режиме (?preview_id=...).
 */
final class LandingPageSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Полоса не найдена для этого домена.');
        }

        $strip = StripRules::withEffective($strip, $config);
        $template = StripRules::resolveTemplate((string)($strip['template'] ?? $config['default_template'] ?? 'default'));

        $isPreview = !empty($strip['_preview']);
        $formAction = '?action=submit_lead'
            . ($isPreview ? '&preview_id=' . urlencode((string)$strip['id']) : '');

        $content = View::render('landing_' . $template, [
            'strip'      => $strip,
            'csrf'       => \App\Support\Csrf::token(),
            'formAction' => $formAction,
            'isPreview'  => $isPreview,
        ]);

        return DomainResult::success(Layout::render('public', (string)($strip['title'] ?? 'Airstrips'), $content, [
            'strip' => $strip,
        ]));
    }
}
