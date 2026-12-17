<?php

return [
    // Домен админ-панели (без http:// и порта)
    'admin_domain'  => 'admin.airstrips.local',
    'password'      => 'secret123',
    'notify_email'  => 'me@example.com',

    // Опционально: Telegram-уведомления о новых заявках
    'telegram_bot_token' => '',
    'telegram_chat_id'   => '',

    // Опционально: OAuth-токен Яндекс.Метрики для офлайн-конверсий при статусе PAID
    'metrika_token' => '',

    // Требовать чекбокс согласия на обработку ПДн (поле name="consent")
    'require_consent' => true,

    // Карта доменов: 'домен' => ['dir' => 'папка_в_sites', 'metrika_id' => 'ID_счетчика']
    'sites' => [
        'demo.local' => [
            'dir'        => 'demo',
            'metrika_id' => '',
        ],
        'psy-help.ru' => ['dir' => 'psy', 'metrika_id' => '12345678'],
    ],
];