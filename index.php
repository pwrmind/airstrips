<?php
declare(strict_types=1);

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

// ---------- 2. Домен, URI, метод ----------
$host   = strtolower(preg_replace('/^www\./', '', explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]));
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---------- 3. Поиск сайта по домену ----------
$site = $config['sites'][$host] ?? null;
if (!$site) {
    http_response_code(404);
    exit('Site not found for host: ' . htmlspecialchars($host));
}

$siteDir = __DIR__ . '/sites/' . basename((string)$site['dir']);

// ---------- 4. Приём формы POST /submit (только для лендингов) ----------
if ($method === 'POST' && $uri === '/submit') {
    if (!empty($site['is_admin'])) {
        http_response_code(404);
        exit('Not found');
    }

    header('Content-Type: application/json; charset=utf-8');

    // Honeypot
    if (!empty($_POST['website'])) {
        echo json_encode(['ok' => true]);
        exit;
    }

    // Согласие 152-ФЗ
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

    // UTM: сначала из POST, затем из Referer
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

    // Остальные поля — в JSON
    $extra = $_POST;
    unset(
        $extra['name'], $extra['contact'], $extra['phone'], $extra['email'],
        $extra['website'], $extra['ym_client_id'], $extra['consent']
    );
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
            "Имя: {$name}\nКонтакт: {$contact}\nДанные: "
                . json_encode($extra, JSON_UNESCAPED_UNICODE)
                . "\nUTM: " . json_encode($utm, JSON_UNESCAPED_UNICODE)
        );
    }

    // Telegram-уведомление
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

// ---------- 5. Отдача статики (css/js/картинки/шрифты) ----------
if ($uri !== '/' && strpos($uri, '..') === false) {
    $realSiteDir = realpath($siteDir);
    $realAsset   = realpath($siteDir . $uri);

    if (
        $realSiteDir && $realAsset &&
        str_starts_with($realAsset, $realSiteDir . DIRECTORY_SEPARATOR) &&
        is_file($realAsset)
    ) {
        $ext = strtolower(pathinfo($realAsset, PATHINFO_EXTENSION));
        $mimes = [
            'css'   => 'text/css',
            'js'    => 'application/javascript',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'webp'  => 'image/webp',
            'ico'   => 'image/x-icon',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'otf'   => 'font/otf',
            'html'  => 'text/html; charset=utf-8',
            'htm'   => 'text/html; charset=utf-8',
        ];

        // .php никогда не отдаём напрямую; неизвестные расширения тоже пропускаем
        if (isset($mimes[$ext])) {
            header('Content-Type: ' . $mimes[$ext]);
            readfile($realAsset);
            exit;
        }
    }
}

// ---------- 6. Рендер страницы сайта (лендинг или админка) ----------
$metrikaId = (string)($site['metrika_id'] ?? '');

if (is_file($siteDir . '/index.php')) {
    require $siteDir . '/index.php';
} elseif (is_file($siteDir . '/index.html')) {
    readfile($siteDir . '/index.html');
} else {
    http_response_code(404);
    echo 'Page not found';
}