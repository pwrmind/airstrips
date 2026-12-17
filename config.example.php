<?php

return [
    // Основной домен админки
    'admin_host' => 'crm.airstrips.local',

    // Хосты, которые тоже считаются админскими (удобно для локальной разработки).
    // В проде можно оставить как есть — localhost всё равно будет недоступен снаружи.
    'dev_hosts' => ['localhost', '127.0.0.1', '::1'],

    'crm_password'           => 'change_me_strong_password',
    'db_path'                => __DIR__ . '/data/airstrips.sqlite',
    'notify_email'           => 'admin@example.com',

    'metrika_counter_id'     => '',
    'metrika_oauth_token'    => '',
    'ym_status_map'          => [
        'IN_PROGRESS' => 'IN_PROGRESS',
        'PAID'        => 'PAID',
        'CANCELLED'   => 'CANCELLED',
        'SPAM'        => 'SPAM',
    ],

    'operator_name'          => 'ИП Иванов Иван Иванович',
    'operator_inn'           => '000000000000',
    'operator_email'         => 'privacy@example.com',
    'consent_validity_years' => 3,
];