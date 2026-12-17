<?php

return [
    // Хосты, на которых открывается CRM-дашборд.
    // В dev сюда добавлен localhost — чтобы можно было работать без hosts-файла.
    'admin_hosts'      => ['localhost', '127.0.0.1', 'admin.airstrips.local'],

    // Пароль для входа в CRM
    'crm_password'     => 'admin123',

    // Папка для events.jsonl и strips.json (должна быть доступна на запись)
    'data_dir'         => __DIR__ . '/data',

    // Шаблон лендинга по умолчанию (views/landing_{name}.phtml)
    'default_template' => 'default',
];