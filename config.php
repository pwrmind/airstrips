<?php

return [
    'password'      => 'secret123',
    'notify_email'  => 'me@example.com',

    // Опционально: Telegram-уведомления о новых заявках
    'telegram_bot_token' => '',
    'telegram_chat_id'   => '',

    // Опционально: OAuth-токен Яндекс.Метрики для офлайн-конверсий при статусе PAID
    'metrika_token' => '',

    // Требовать чекбокс согласия на обработку ПДн (поле name="consent")
    'require_consent' => true,

    // Карта доменов: 'домен' => ['dir' => 'папка_в_sites', ...]
    'sites' => [
        // Админка — такой же сайт, но с флагом is_admin.
        // Главный роутер не пустит на /submit для этого домена.
        'admin.airstrips.local' => [
            'dir'      => 'admin',
            'is_admin' => true,
        ],

        'demo.local' => [
            'dir'        => 'demo',
            'metrika_id' => '',
        ],

        'psy-help.ru' => [
            'dir'        => 'psy',
            'metrika_id' => '12345678',
        ],
    ],
];