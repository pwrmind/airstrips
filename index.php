<?php
declare(strict_types=1);
session_start();

$config = require __DIR__ . '/config.php';

// ---------- 1. SQLite ----------
$db = new PDO('sqlite:' . __DIR__ . '/leads.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec("CREATE TABLE IF NOT EXISTS leads (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    domain       TEXT NOT NULL,
    name         TEXT,
    contact      TEXT,
    payload      TEXT,
    utm          TEXT,
    ym_client_id TEXT,
    amount       INTEGER DEFAULT 0,
    status       TEXT DEFAULT 'NEW',
    created_at   TEXT NOT NULL
)");

// ---------- 2. Домен и URI ----------
$host   = strtolower(preg_replace('/^www\./', '', explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]));
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---------- 3. ВЕТКА А: АДМИН-ПАНЕЛЬ ----------
if ($host === strtolower($config['admin_domain'])) {

    if ($method === 'POST' && isset($_POST['login_pass'])) {
        if (hash_equals($config['password'], (string)$_POST['login_pass'])) {
            $_SESSION['auth'] = true;
            header('Location: /');
            exit;
        }
        $loginError = 'Неверный пароль';
    }

    if (isset($_GET['logout'])) {
        unset($_SESSION['auth']);
        header('Location: /');
        exit;
    }

    if (empty($_SESSION['auth'])) {
        $err = !empty($loginError) ? "<div class='alert alert-danger py-1'>$loginError</div>" : '';
        echo '<!doctype html><meta charset="utf-8"><title>Вход</title>'
           . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
           . '<body class="bg-light d-flex align-items-center vh-100">'
           . '<form method="post" class="card p-4 mx-auto shadow-sm" style="width:320px">'
           . '<h5 class="mb-3">Airstrips Admin</h5>' . $err
           . '<input type="password" name="login_pass" class="form-control mb-3" placeholder="Пароль" required>'
           . '<button class="btn btn-primary w-100">Войти</button></form></body>';
        exit;
    }

    // Обновление статуса / суммы + отправка оплаты в Метрику
    if ($method === 'POST' && isset($_POST['lead_id'], $_POST['status'])) {
        $id     = (int)$_POST['lead_id'];
        $status = (string)$_POST['status'];
        $amount = (int)($_POST['amount'] ?? 0);
        if (!in_array($status, ['NEW', 'WORK', 'PAID', 'SPAM'], true)) {
            $status = 'NEW';
        }

        $db->prepare("UPDATE leads SET status = ?, amount = ? WHERE id = ?")
           ->execute([$status, $amount, $id]);

        if ($status === 'PAID' && !empty($config['metrika_token'])) {
            $lead = $db->query("SELECT * FROM leads WHERE id = $id")->fetch();
            $counterId = $config['sites'][$lead['domain']]['metrika_id'] ?? '';
            if ($counterId && !empty($lead['ym_client_id'])) {
                $url = "https://api-metrika.yandex.net/management/v1/counter/{$counterId}/offline_conversions/upload";
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: OAuth ' . $config['metrika_token'],
                        'Content-Type: application/json',
                    ],
                    CURLOPT_POSTFIELDS => json_encode([
                        'orders' => [[
                            'id'          => (string)$id,
                            'client_id'   => $lead['ym_client_id'],
                            'revenue'     => $amount,
                            'currency'    => 'RUB',
                            'status'      => 'PAID',
                            'create_date' => $lead['created_at'],
                        ]],
                    ]),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 5,
                ]);
                curl_exec($ch);
                curl_close($ch);
            }
        }

        $back = !empty($_GET['domain']) ? '?domain=' . urlencode((string)$_GET['domain']) : '';
        header('Location: /' . $back);
        exit;
    }

    // Экспорт CSV
    if (isset($_GET['export'])) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="leads_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM для Excel
        fputcsv($out, ['ID', 'Домен', 'Имя', 'Контакт', 'Данные', 'UTM', 'Сумма', 'Статус', 'Дата'], ';');
        foreach ($db->query("SELECT * FROM leads ORDER BY id DESC") as $r) {
            fputcsv($out, [
                $r['id'], $r['domain'], $r['name'], $r['contact'],
                $r['payload'], $r['utm'], $r['amount'], $r['status'], $r['created_at'],
            ], ';');
        }
        exit;
    }

    $filterDomain = (string)($_GET['domain'] ?? '');
    if ($filterDomain !== '') {
        $stmt = $db->prepare("SELECT * FROM leads WHERE domain = ? ORDER BY id DESC LIMIT 200");
        $stmt->execute([$filterDomain]);
        $leads = $stmt->fetchAll();
    } else {
        $leads = $db->query("SELECT * FROM leads ORDER BY id DESC LIMIT 200")->fetchAll();
    }
    ?>
    <!doctype html>
    <html lang="ru">
    <head>
        <meta charset="utf-8">
        <title>Airstrips — Заявки</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-light">
    <nav class="navbar navbar-dark bg-dark px-4 mb-4">
        <span class="navbar-brand">Airstrips</span>
        <div class="d-flex gap-2">
            <a href="?export=1" class="btn btn-sm btn-outline-light">CSV</a>
            <a href="?logout=1" class="btn btn-sm btn-outline-danger">Выход</a>
        </div>
    </nav>
    <div class="container-fluid px-4">
        <div class="mb-3 d-flex gap-2 flex-wrap">
            <a href="/" class="btn btn-sm <?= $filterDomain === '' ? 'btn-dark' : 'btn-outline-dark' ?>">Все сайты</a>
            <?php foreach (array_keys($config['sites']) as $d): ?>
                <a href="?domain=<?= urlencode($d) ?>"
                   class="btn btn-sm <?= $filterDomain === $d ? 'btn-dark' : 'btn-outline-dark' ?>">
                    <?= htmlspecialchars($d) ?>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="card shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 bg-white">
                    <thead class="table-light">
                        <tr>
                            <th>ID</th><th>Сайт</th><th>Клиент</th>
                            <th>Поля формы / UTM</th><th>Статус и сумма</th><th>Дата</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($leads as $l): ?>
                        <tr>
                            <td><?= (int)$l['id'] ?></td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($l['domain']) ?></span></td>
                            <td>
                                <strong><?= htmlspecialchars($l['name'] ?? '') ?></strong><br>
                                <?= htmlspecialchars($l['contact'] ?? '') ?>
                            </td>
                            <td class="small">
                                <?php foreach ((json_decode($l['payload'] ?: '[]', true) ?: []) as $k => $v): ?>
                                    <div><span class="text-muted"><?= htmlspecialchars((string)$k) ?>:</span> <?= htmlspecialchars((string)$v) ?></div>
                                <?php endforeach; ?>
                                <?php if ($l['utm'] && $l['utm'] !== '[]'): ?>
                                    <div class="text-primary mt-1"><?= htmlspecialchars($l['utm']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="post" class="d-flex gap-1 align-items-center">
                                    <input type="hidden" name="lead_id" value="<?= (int)$l['id'] ?>">
                                    <select name="status" class="form-select form-select-sm" style="width:120px">
                                        <?php foreach (['NEW' => 'Новый', 'WORK' => 'В работе', 'PAID' => 'Оплачен', 'SPAM' => 'Спам'] as $k => $lbl): ?>
                                            <option value="<?= $k ?>" <?= $l['status'] === $k ? 'selected' : '' ?>><?= $lbl ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="number" name="amount" value="<?= (int)$l['amount'] ?>"
                                           class="form-control form-control-sm" style="width:90px" placeholder="₽">
                                    <button class="btn btn-sm btn-outline-primary">OK</button>
                                </form>
                            </td>
                            <td class="small text-muted"><?= htmlspecialchars($l['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$leads): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">Заявок пока нет</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    </body></html>
    <?php
    exit;
}

// ---------- 4. ВЕТКА Б: ПУБЛИЧНЫЕ ЛЕНДИНГИ ----------
$site = $config['sites'][$host] ?? null;
if (!$site) {
    http_response_code(404);
    exit('Site not found for host: ' . htmlspecialchars($host));
}
$siteDir = __DIR__ . '/sites/' . basename((string)$site['dir']);

// 4.1 Приём формы POST /submit
if ($method === 'POST' && $uri === '/submit') {
    header('Content-Type: application/json; charset=utf-8');

    // Honeypot
    if (!empty($_POST['website'])) {
        echo json_encode(['ok' => true]);
        exit;
    }

    // Согласие 152-ФЗ (если включено в конфиге)
    if (!empty($config['require_consent']) && empty($_POST['consent'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Необходимо согласие на обработку персональных данных']);
        exit;
    }

    $name    = trim((string)($_POST['name'] ?? ''));
    $contact = trim((string)($_POST['contact'] ?? $_POST['phone'] ?? $_POST['email'] ?? ''));

    if ($contact === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Укажите телефон или email']);
        exit;
    }

    // UTM: сначала из POST (если форма передала), затем из Referer
    $utmKeys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
    $utm = [];
    foreach ($utmKeys as $u) {
        if (!empty($_POST[$u])) {
            $utm[$u] = (string)$_POST[$u];
        }
    }
    $refQuery = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_QUERY);
    if ($refQuery) {
        parse_str($refQuery, $refParams);
        foreach ($utmKeys as $u) {
            if (empty($utm[$u]) && !empty($refParams[$u])) {
                $utm[$u] = (string)$refParams[$u];
            }
        }
    }

    // Остальные поля формы складываем в JSON
    $extra = $_POST;
    unset($extra['name'], $extra['contact'], $extra['phone'], $extra['email'], $extra['website'], $extra['ym_client_id'], $extra['consent']);
    foreach ($utmKeys as $u) {
        unset($extra[$u]);
    }

    $ymId = trim((string)($_POST['ym_client_id'] ?? $_COOKIE['_ym_uid'] ?? ''));

    $stmt = $db->prepare("INSERT INTO leads (domain, name, contact, payload, utm, ym_client_id, created_at)
                          VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $host,
        $name,
        $contact,
        json_encode($extra, JSON_UNESCAPED_UNICODE),
        json_encode($utm, JSON_UNESCAPED_UNICODE),
        $ymId,
        date('Y-m-d H:i:s'),
    ]);

    // Email-уведомление
    if (!empty($config['notify_email'])) {
        @mail(
            $config['notify_email'],
            "Заявка с {$host}",
            "Имя: {$name}\nКонтакт: {$contact}\nДанные: " . json_encode($extra, JSON_UNESCAPED_UNICODE) . "\nUTM: " . json_encode($utm, JSON_UNESCAPED_UNICODE)
        );
    }

    // Telegram-уведомление (опционально)
    if (!empty($config['telegram_bot_token']) && !empty($config['telegram_chat_id'])) {
        $tgUrl = 'https://api.telegram.org/bot' . $config['telegram_bot_token'] . '/sendMessage';
        $tgText = "🔔 Заявка с {$host}\nИмя: {$name}\nКонтакт: {$contact}";
        @file_get_contents($tgUrl . '?' . http_build_query([
            'chat_id' => $config['telegram_chat_id'],
            'text'    => $tgText,
        ]));
    }

    echo json_encode(['ok' => true]);
    exit;
}

// 4.2 Отдача статики лендинга (/style.css, /img/logo.png и т.д.)
if ($uri !== '/' && strpos($uri, '..') === false) {
    $realSiteDir = realpath($siteDir);
    $realAsset   = realpath($siteDir . $uri);

    if (
        $realSiteDir && $realAsset &&
        str_starts_with($realAsset, $realSiteDir . DIRECTORY_SEPARATOR) &&
        is_file($realAsset)
    ) {
        $ext = strtolower(pathinfo($realAsset, PATHINFO_EXTENSION));
        if ($ext !== 'php') {
            $mimes = [
                'css'   => 'text/css',
                'js'    => 'application/javascript',
                'png'   => 'image/png',
                'jpg'   => 'image/jpeg',
                'jpeg'  => 'image/jpeg',
                'svg'   => 'image/svg+xml',
                'webp'  => 'image/webp',
                'ico'   => 'image/x-icon',
                'woff2' => 'font/woff2',
            ];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            readfile($realAsset);
            exit;
        }
    }
}

// 4.3 Рендер главной страницы лендинга
$metrikaId = (string)($site['metrika_id'] ?? '');

if (is_file($siteDir . '/index.php')) {
    require $siteDir . '/index.php';
} elseif (is_file($siteDir . '/index.html')) {
    readfile($siteDir . '/index.html');
} else {
    http_response_code(404);
    echo 'Landing page not found';
}