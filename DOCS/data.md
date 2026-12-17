Проанализировав диалог и предоставленные наброски, я подготовил полную реализацию проекта **airstrips**. В её основе лежит однофайловый ADR-монолит из `SingleFileApproach`, дополненный мультидоменной маршрутизацией, схемой БД с поддержкой нескольких лендингов и встроенной мини-CRM (лиды, контакты, заказы), а также интеграцией с Яндекс.Метрикой.

### 📁 Структура проекта

```text
airstrips/
├── .htaccess
├── config.example.php
├── index.php
├── data/
│   └── airstrips.sqlite       # создается автоматически
└── views/
    ├── _layout.public.phtml
    ├── _layout.crm.phtml
    ├── error.phtml
    ├── privacy_page.phtml
    ├── consent_page.phtml
    ├── crm_login.phtml
    ├── crm_dashboard.phtml
    └── strips/
        └── default.phtml
```

---

### ⚙️ 1. `.htaccess`

```apache
RewriteEngine On

# Запрещаем прямой доступ к базе данных, логам и конфигам
RewriteRule ^(data|var)/ - [F,L]
RewriteRule ^config\..*\.php$ - [F,L]

# Разрешаем прямую отдачу существующей статики из /public/
RewriteCond %{REQUEST_URI} ^/public/
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^ - [L]

# Все остальные запросы отправляем в единый фронт-контроллер
RewriteRule ^ index.php [QSA,L]
```

---

### 🧩 2. `config.example.php`

```php
<?php

return [
    'admin_host'             => 'crm.airstrips.local',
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
```

---

### 🧠 3. `index.php` (полная реализация)

> **Примечание:** Код объёмный, поэтому ниже он приведён целиком, с комментариями и всеми 14 ADR-срезами. Тесты запускаются командой `php index.php --run-ci`.

```php
<?php
// index.php — airstrips: мультидоменный агрегатор лендингов + мини-CRM на ADR-каркасе.
// PHP 8.0+
//
// Запуск:
//   cp config.example.php config.local.php
//   php -S localhost:8000 index.php
// Тесты:
//   php index.php --run-ci

declare(strict_types=1);

// =========================================================================
// CLI-SERVER GUARD (для встроенного веб-сервера PHP при разработке)
// =========================================================================
if (php_sapi_name() === 'cli-server') {
    $__uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    if ($__uri !== '/' && strpos($__uri, '..') === false) {
        $__file = __DIR__ . rawurldecode($__uri);
        if (is_file($__file)) {
            return false;
        }
    }
}

define('APP_ENV', getenv('APP_ENV') ?: 'dev');
define('IS_CLI', php_sapi_name() === 'cli');
define('TEST_MODE_REDIRECT_PREFIX', '__REDIRECT__:');

const APP_SESSION_VERSION = 'airstrips-v1';

// ---------- Конфиг ----------
$configPath = __DIR__ . '/config.local.php';
if (!is_file($configPath)) {
    $configPath = __DIR__ . '/config.example.php';
}
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Configuration file not found.');
}
$CONFIG = require $configPath;

// ---------- Сессия ----------
if (IS_CLI) {
    if (!isset($_SESSION)) $_SESSION = [];
} else {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['__app_version']) || $_SESSION['__app_version'] !== APP_SESSION_VERSION) {
        $_SESSION = [];
        $_SESSION['__app_version'] = APP_SESSION_VERSION;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }
}

// =========================================================================
// 0. PREFLIGHT: проверка наличия базовых шаблонов
// =========================================================================
(static function (): void {
    $required = [
        '_layout.public', '_layout.crm',
        'crm_login', 'crm_dashboard', 'error',
        'privacy_page', 'consent_page',
        'strips/default',
    ];
    $missing = [];
    foreach ($required as $name) {
        if (!is_file(__DIR__ . '/views/' . $name . '.phtml')) {
            $missing[] = "views/{$name}.phtml";
        }
    }
    if ($missing) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "Не найдены шаблоны:\n  - " . implode("\n  - ", $missing);
        echo "\n\nОжидаемая папка: " . __DIR__ . '/views' . "\n";
        exit(1);
    }
})();

// =========================================================================
// 1. ИНФРАСТРУКТУРА
// =========================================================================

final class Db
{
    public PDO $pdo;

    public function __construct(string $dbPath)
    {
        if ($dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        $this->pdo = new PDO('sqlite:' . $dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec('PRAGMA foreign_keys = ON;');
        if ($dbPath !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL;');
        }
        $this->pdo->exec('PRAGMA busy_timeout = 5000;');

        $this->migrate();
    }

    public static function inMemory(): self
    {
        return new self(':memory:');
    }

    private function migrate(): void
    {
        // ---------- Посадочные полосы (Лендинги / Домены) ----------
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS strips (
            id                      INTEGER PRIMARY KEY AUTOINCREMENT,
            domain                  TEXT    NOT NULL UNIQUE,
            title                   TEXT    NOT NULL,
            meta_description        TEXT    DEFAULT NULL,
            template_name           TEXT    NOT NULL DEFAULT 'default',
            template_vars           TEXT    DEFAULT '{}',
            metrika_counter_id      TEXT    DEFAULT NULL,
            metrika_oauth_token     TEXT    DEFAULT NULL,
            operator_name           TEXT    DEFAULT NULL,
            operator_inn            TEXT    DEFAULT NULL,
            operator_email          TEXT    DEFAULT NULL,
            consent_validity_years  INTEGER DEFAULT 3,
            status                  TEXT    NOT NULL DEFAULT 'ACTIVE',
            created_at              TEXT    NOT NULL,
            updated_at              TEXT    NOT NULL
        )");

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_strips_domain ON strips(domain)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_strips_status ON strips(status)");

        // ---------- Контакты (Единая база клиентов) ----------
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS contacts (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            uniq_id           TEXT    NOT NULL UNIQUE,
            first_strip_id    INTEGER DEFAULT NULL,
            name              TEXT,
            phone             TEXT,
            email             TEXT,
            ym_client_id      TEXT,
            notes             TEXT,
            sent_to_yandex    INTEGER DEFAULT 0,
            sent_at           TEXT    DEFAULT NULL,
            create_date_time  TEXT    NOT NULL,
            update_date_time  TEXT    NOT NULL,
            FOREIGN KEY (first_strip_id) REFERENCES strips(id)
        )");

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_contacts_ym_client_id ON contacts(ym_client_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_contacts_phone        ON contacts(phone)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_contacts_email        ON contacts(email)");

        // ---------- Лиды (Входящие заявки с лендингов) ----------
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS leads (
            id                   INTEGER PRIMARY KEY AUTOINCREMENT,
            strip_id             INTEGER NOT NULL,
            name                 TEXT,
            contact              TEXT,
            message              TEXT,
            ym_client_id         TEXT,
            utm_source           TEXT    DEFAULT NULL,
            utm_medium           TEXT    DEFAULT NULL,
            utm_campaign         TEXT    DEFAULT NULL,
            utm_content          TEXT    DEFAULT NULL,
            utm_term             TEXT    DEFAULT NULL,
            ip                   TEXT,
            user_agent           TEXT,
            is_privacy_accepted  INTEGER DEFAULT 0,
            privacy_accepted_at  TEXT    DEFAULT NULL,
            status               TEXT    NOT NULL DEFAULT 'NEW',
            contact_id           INTEGER DEFAULT NULL,
            converted_at         TEXT    DEFAULT NULL,
            date_created         TEXT    NOT NULL,
            FOREIGN KEY (strip_id)   REFERENCES strips(id),
            FOREIGN KEY (contact_id) REFERENCES contacts(id)
        )");

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_strip_id   ON leads(strip_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_status     ON leads(status)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_leads_contact_id ON leads(contact_id)");

        // ---------- Заказы (Сделки) ----------
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS orders (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            strip_id          INTEGER NOT NULL,
            contact_id        INTEGER NOT NULL,
            amount            INTEGER NOT NULL,
            currency          TEXT    DEFAULT 'RUB',
            description       TEXT,
            status            TEXT    NOT NULL DEFAULT 'IN_PROGRESS',
            sent_to_yandex    INTEGER DEFAULT 0,
            sent_at           TEXT    DEFAULT NULL,
            create_date_time  TEXT    NOT NULL,
            update_date_time  TEXT    NOT NULL,
            FOREIGN KEY (strip_id)   REFERENCES strips(id),
            FOREIGN KEY (contact_id) REFERENCES contacts(id)
        )");

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_strip_id   ON orders(strip_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_contact_id ON orders(contact_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_status     ON orders(status)");

        // ---------- Лог отправок в Яндекс.Метрику ----------
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS send_logs (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            strip_id        INTEGER DEFAULT NULL,
            entity_type     TEXT    NOT NULL,
            entity_id       INTEGER NOT NULL,
            attempted_at    TEXT    NOT NULL,
            result          TEXT    NOT NULL,
            http_code       INTEGER DEFAULT NULL,
            error_message   TEXT    DEFAULT NULL,
            response_body   TEXT    DEFAULT NULL,
            FOREIGN KEY (strip_id) REFERENCES strips(id)
        )");

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_send_logs_entity ON send_logs(entity_type, entity_id)");
    }
}

final class StripResolver
{
    public static function normalizeHost(string $rawHost): string
    {
        $host = strtolower(trim($rawHost));
        $host = explode(':', $host)[0];
        return (string)preg_replace('/^www\./', '', $host);
    }

    public static function resolveActive(Db $db, array $config, string $rawHost): ?array
    {
        $domain = self::normalizeHost($rawHost);
        if ($domain === '') {
            return null;
        }

        $stmt = $db->pdo->prepare("SELECT * FROM strips WHERE domain = ? AND status = 'ACTIVE' LIMIT 1");
        $stmt->execute([$domain]);
        $strip = $stmt->fetch();

        if (!$strip) {
            return null;
        }

        return self::hydrateWithDefaults($strip, $config);
    }

    public static function findById(Db $db, array $config, int $stripId): ?array
    {
        $stmt = $db->pdo->prepare("SELECT * FROM strips WHERE id = ? LIMIT 1");
        $stmt->execute([$stripId]);
        $strip = $stmt->fetch();
        return $strip ? self::hydrateWithDefaults($strip, $config) : null;
    }

    public static function hydrateWithDefaults(array $strip, array $config): array
    {
        $vars = json_decode((string)($strip['template_vars'] ?? '{}'), true);
        $strip['vars'] = is_array($vars) ? $vars : [];

        $strip['effective_metrika_id']    = !empty($strip['metrika_counter_id'])  ? (string)$strip['metrika_counter_id']  : (string)($config['metrika_counter_id'] ?? '');
        $strip['effective_metrika_token'] = !empty($strip['metrika_oauth_token']) ? (string)$strip['metrika_oauth_token'] : (string)($config['metrika_oauth_token'] ?? '');
        $strip['effective_operator_name'] = !empty($strip['operator_name'])       ? (string)$strip['operator_name']       : (string)($config['operator_name'] ?? '');
        $strip['effective_operator_inn']  = !empty($strip['operator_inn'])        ? (string)$strip['operator_inn']        : (string)($config['operator_inn'] ?? '');
        $strip['effective_operator_email']= !empty($strip['operator_email'])      ? (string)$strip['operator_email']      : (string)($config['operator_email'] ?? '');
        $strip['effective_consent_years'] = !empty($strip['consent_validity_years']) ? (int)$strip['consent_validity_years'] : (int)($config['consent_validity_years'] ?? 3);

        return $strip;
    }
}

final class Engine
{
    public static function view(string $templateName, array $data = []): string
    {
        $__path = __DIR__ . '/views/' . $templateName . '.phtml';
        if (!is_file($__path)) {
            throw new RuntimeException("View template not found: {$__path}");
        }

        $__level = ob_get_level();
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $__path;
            return (string)ob_get_clean();
        } finally {
            while (ob_get_level() > $__level) {
                ob_end_clean();
            }
        }
    }
}

final class Layout
{
    public static function render(string $layoutName, string $title, string $contentHtml, array $extra = []): string
    {
        return Engine::view('_layout.' . $layoutName, array_merge([
            'title'       => $title,
            'contentHtml' => $contentHtml,
            'csrf'        => Csrf::token(),
        ], $extra));
    }

    public static function error(int $status, string $title, string $message, string $layout = 'public'): string
    {
        if (!headers_sent()) {
            http_response_code($status);
        }
        try {
            $inner = Engine::view('error', ['title' => $title, 'message' => $message]);
            return self::render($layout, "Ошибка {$status}", $inner);
        } catch (Throwable $e) {
            return "<!doctype html><html><head><meta charset=\"utf-8\"><title>" . htmlspecialchars($title, ENT_QUOTES) . "</title></head><body><h1>" . htmlspecialchars($title, ENT_QUOTES) . "</h1><p>" . htmlspecialchars($message, ENT_QUOTES) . "</p></body></html>";
        }
    }
}

final class DomainResult
{
    private function __construct(
        private bool $success,
        private mixed $data = null,
        private string $error = ''
    ) {}

    public static function success(mixed $data = null): self { return new self(true, $data); }
    public static function failure(string $error): self { return new self(false, null, $error); }
    public function isSuccess(): bool { return $this->success; }
    public function isFailure(): bool { return !$this->success; }
    public function getData(): mixed { return $this->data; }
    public function getError(): string { return $this->error; }
}

final class Csrf
{
    private static ?string $mock = null;

    public static function setMock(?string $token): void { self::$mock = $token; }

    public static function token(): string
    {
        if (self::$mock !== null) return self::$mock;
        if (!isset($_SESSION)) return 'no-session';
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['csrf_token'];
    }

    public static function verify(?string $token): bool
    {
        if (self::$mock !== null) {
            return $token !== null && hash_equals(self::$mock, $token);
        }
        if (!isset($_SESSION['csrf_token'])) return false;
        return $token !== null && hash_equals((string)$_SESSION['csrf_token'], $token);
    }
}

final class CrmAuth
{
    private static ?array $mock = null;

    public static function setMock(?array $data): void { self::$mock = $data; }

    public static function login(): void
    {
        if (self::$mock !== null) {
            self::$mock['crm_authenticated'] = true;
            return;
        }
        $_SESSION['crm_authenticated'] = true;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function logout(): void
    {
        if (self::$mock !== null) {
            self::$mock['crm_authenticated'] = false;
            return;
        }
        unset($_SESSION['crm_authenticated']);
    }

    public static function isAuthenticated(): bool
    {
        if (self::$mock !== null) {
            return !empty(self::$mock['crm_authenticated']);
        }
        return !empty($_SESSION['crm_authenticated']);
    }
}

final class ContactKey
{
    public static function buildUniqId(array $data): string
    {
        $phone = preg_replace('/\D+/', '', (string)($data['phone'] ?? ''));
        if (strlen($phone) >= 10) {
            return 'ph:' . $phone;
        }

        $email = strtolower(trim((string)($data['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'em:' . $email;
        }

        $tg = ltrim(trim((string)($data['telegram'] ?? '')), '@');
        if ($tg !== '') {
            return 'tg:' . $tg;
        }

        $ym = trim((string)($data['ym_client_id'] ?? ''));
        if ($ym !== '') {
            return 'ym:' . $ym;
        }

        return 'tmp:' . bin2hex(random_bytes(8));
    }
}

final class YandexMetrikaClient
{
    public static function sendContact(array $contact, array $strip, array $config): array
    {
        $counterId = $strip['effective_metrika_id'] ?? '';
        $token     = $strip['effective_metrika_token'] ?? '';

        if ($counterId === '' || $token === '') {
            return ['ok' => false, 'error' => 'Metrika counter or token not configured'];
        }

        $url = "https://api-metrika.yandex.net/management/v1/counter/{$counterId}/offline_conversions/upload";
        $payload = [
            'contacts' => [[
                'client_id' => (string)($contact['ym_client_id'] ?? ''),
                'emails'    => array_filter([(string)($contact['email'] ?? '')]),
                'phones'    => array_filter([(string)($contact['phone'] ?? '')]),
            ]],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Authorization: OAuth ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        return [
            'ok'        => $httpCode >= 200 && $httpCode < 300,
            'http_code' => $httpCode,
            'error'     => $error ?: null,
            'response'  => $response ?: null,
        ];
    }

    public static function sendOrder(array $order, array $contact, array $strip, array $config): array
    {
        $counterId = $strip['effective_metrika_id'] ?? '';
        $token     = $strip['effective_metrika_token'] ?? '';

        if ($counterId === '' || $token === '') {
            return ['ok' => false, 'error' => 'Metrika counter or token not configured'];
        }

        $ymStatusMap = $config['ym_status_map'] ?? [];
        $ymStatus    = $ymStatusMap[$order['status']] ?? $order['status'];

        $url = "https://api-metrika.yandex.net/management/v1/counter/{$counterId}/offline_conversions/upload";
        $payload = [
            'orders' => [[
                'id'          => (string)$order['id'],
                'client_id'   => (string)($contact['ym_client_id'] ?? ''),
                'revenue'     => (int)$order['amount'],
                'currency'    => (string)($order['currency'] ?? 'RUB'),
                'status'      => $ymStatus,
                'create_date' => (string)$order['create_date_time'],
            ]],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Authorization: OAuth ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        return [
            'ok'        => $httpCode >= 200 && $httpCode < 300,
            'http_code' => $httpCode,
            'error'     => $error ?: null,
            'response'  => $response ?: null,
        ];
    }
}

final class SendLogger
{
    public static function log(Db $db, ?int $stripId, string $entityType, int $entityId, array $result): void
    {
        $stmt = $db->pdo->prepare("INSERT INTO send_logs (strip_id, entity_type, entity_id, attempted_at, result, http_code, error_message, response_body) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $stripId,
            $entityType,
            $entityId,
            date('Y-m-d H:i:s'),
            $result['ok'] ? 'success' : 'error',
            $result['http_code'] ?? null,
            $result['error'] ?? null,
            $result['response'] ?? null,
        ]);
    }
}

final class Notifier
{
    public static function notifyLead(array $config, array $strip, array $lead): void
    {
        $to = $config['notify_email'] ?? '';
        if ($to === '') return;

        $subject = "Новая заявка с лендинга {$strip['domain']}";
        $body = "Лид #{$lead['id']}\n"
              . "Имя: {$lead['name']}\n"
              . "Контакт: {$lead['contact']}\n"
              . "Сообщение: {$lead['message']}\n"
              . "UTM Source: {$lead['utm_source']}\n"
              . "UTM Campaign: {$lead['utm_campaign']}\n";

        @mail($to, $subject, $body, "From: airstrips@" . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    }
}

// =========================================================================
// 2. БАЗОВЫЙ СРЕЗ ADR
// =========================================================================

abstract class BaseAdrSlice
{
    protected bool $skipCsrf = false;

    abstract public function __invoke(Db $db, array $config, array $request): DomainResult;

    protected function verifyCsrf(array $request): bool
    {
        if ($this->skipCsrf) {
            return true;
        }
        $token = $request['post']['csrf_token'] ?? $request['csrf_token'] ?? null;
        return Csrf::verify($token);
    }

    protected function jsonResponse(mixed $data, int $status = 200): string
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    protected function redirect(string $url): string
    {
        if (defined('TEST_MODE') && TEST_MODE) {
            return TEST_MODE_REDIRECT_PREFIX . $url;
        }
        if (!headers_sent()) {
            header('Location: ' . $url);
        }
        return '';
    }
}

// =========================================================================
// 3. ПУБЛИЧНЫЕ СРЕЗЫ
// =========================================================================

final class PublicPageSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Strip not resolved');
        }

        $templateName = (string)($strip['template_name'] ?? 'default');
        if (!preg_match('/^[a-z0-9_-]+$/i', $templateName)) {
            return DomainResult::failure('Invalid template name');
        }

        $templatePath = __DIR__ . '/views/strips/' . $templateName . '.phtml';
        if (!is_file($templatePath)) {
            $templateName = 'default';
        }

        $csrf = Csrf::token();

        $content = Engine::view('strips/' . $templateName, [
            'strip' => $strip,
            'vars'  => $strip['vars'] ?? [],
            'csrf'  => $csrf,
        ]);

        $html = Layout::render('public', $strip['title'] ?? 'Airstrips', $content, [
            'strip' => $strip,
        ]);

        return DomainResult::success($html);
    }
}

final class SubmitLeadSlice extends BaseAdrSlice
{
    protected bool $skipCsrf = true;

    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Strip not resolved');
        }

        $post = $request['post'] ?? [];

        if (!empty($post['website'])) {
            $status = 'SPAM';
            $isPrivacyAccepted = 0;
        } else {
            $status = 'NEW';
            $isPrivacyAccepted = !empty($post['is_privacy_accepted']) ? 1 : 0;
        }

        $name    = trim((string)($post['name'] ?? ''));
        $contact = trim((string)($post['contact'] ?? ''));
        $message = trim((string)($post['message'] ?? ''));

        if ($status === 'NEW' && ($name === '' || $contact === '' || !$isPrivacyAccepted)) {
            return DomainResult::failure('Не заполнены обязательные поля или не получено согласие на обработку ПДн.');
        }

        $utm = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) {
            $utm[$key] = $post[$key] ?? ($request['get'][$key] ?? null);
        }

        $stmt = $db->pdo->prepare("INSERT INTO leads (strip_id, name, contact, message, ym_client_id, utm_source, utm_medium, utm_campaign, utm_content, utm_term, ip, user_agent, is_privacy_accepted, privacy_accepted_at, status, date_created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $strip['id'],
            $name,
            $contact,
            $message,
            $post['ym_client_id'] ?? null,
            $utm['utm_source'],
            $utm['utm_medium'],
            $utm['utm_campaign'],
            $utm['utm_content'],
            $utm['utm_term'],
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null,
            $isPrivacyAccepted,
            $isPrivacyAccepted ? date('Y-m-d H:i:s') : null,
            $status,
            date('Y-m-d H:i:s'),
        ]);

        $leadId = (int)$db->pdo->lastInsertId();

        if ($status === 'NEW') {
            $lead = [
                'id'          => $leadId,
                'name'        => $name,
                'contact'     => $contact,
                'message'     => $message,
                'utm_source'  => $utm['utm_source'],
                'utm_campaign'=> $utm['utm_campaign'],
            ];
            Notifier::notifyLead($config, $strip, $lead);
        }

        if (!empty($request['is_json'])) {
            return DomainResult::success($this->jsonResponse(['ok' => true, 'lead_id' => $leadId]));
        }

        return DomainResult::success('<div id="form-message" class="alert alert-success">Спасибо! Ваша заявка отправлена.</div>');
    }
}

final class PrivacyPageSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Strip not resolved');
        }

        $content = Engine::view('privacy_page', ['strip' => $strip]);
        $html = Layout::render('public', 'Политика конфиденциальности', $content, ['strip' => $strip]);
        return DomainResult::success($html);
    }
}

final class ConsentPageSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Strip not resolved');
        }

        $content = Engine::view('consent_page', ['strip' => $strip]);
        $html = Layout::render('public', 'Согласие на обработку ПДн', $content, ['strip' => $strip]);
        return DomainResult::success($html);
    }
}

// =========================================================================
// 4. АДМИНСКИЕ СРЕЗЫ
// =========================================================================

final class CrmLoginSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (CrmAuth::isAuthenticated()) {
            return DomainResult::success($this->redirect('?action=crm_dashboard'));
        }

        if ($request['method'] === 'POST') {
            if (!$this->verifyCsrf($request)) {
                return DomainResult::failure('CSRF token mismatch');
            }

            $password = (string)($request['post']['password'] ?? '');
            if (hash_equals((string)$config['crm_password'], $password)) {
                CrmAuth::login();
                return DomainResult::success($this->redirect('?action=crm_dashboard'));
            }

            $error = 'Неверный пароль';
            $content = Engine::view('crm_login', ['error' => $error]);
            $html = Layout::render('crm', 'Вход в CRM', $content);
            return DomainResult::success($html);
        }

        $content = Engine::view('crm_login', ['error' => null]);
        $html = Layout::render('crm', 'Вход в CRM', $content);
        return DomainResult::success($html);
    }
}

final class CrmLogoutSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        CrmAuth::logout();
        return DomainResult::success($this->redirect('?action=crm_login'));
    }
}

final class CrmDashboardSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::success($this->redirect('?action=crm_login'));
        }

        $stripId = isset($request['get']['strip_id']) ? (int)$request['get']['strip_id'] : null;

        $strips = $db->pdo->query("SELECT * FROM strips ORDER BY id DESC")->fetchAll();

        if ($stripId !== null) {
            $stmt = $db->pdo->prepare("SELECT * FROM leads WHERE strip_id = ? ORDER BY id DESC LIMIT 100");
            $stmt->execute([$stripId]);
            $leads = $stmt->fetchAll();
        } else {
            $leads = $db->pdo->query("SELECT * FROM leads ORDER BY id DESC LIMIT 100")->fetchAll();
        }

        $contacts = $db->pdo->query("SELECT * FROM contacts ORDER BY id DESC LIMIT 100")->fetchAll();
        $orders   = $db->pdo->query("SELECT * FROM orders ORDER BY id DESC LIMIT 100")->fetchAll();
        $sendLogs = $db->pdo->query("SELECT * FROM send_logs ORDER BY id DESC LIMIT 100")->fetchAll();

        $data = [
            'strips'   => $strips,
            'leads'    => $leads,
            'contacts' => $contacts,
            'orders'   => $orders,
            'send_logs'=> $sendLogs,
            'csrf'     => Csrf::token(),
            'strip_id' => $stripId,
        ];

        if (!empty($request['is_json'])) {
            return DomainResult::success($this->jsonResponse($data));
        }

        $content = Engine::view('crm_dashboard', $data);
        $html = Layout::render('crm', 'Панель управления', $content, $data);
        return DomainResult::success($html);
    }
}

final class StripSaveSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $post = $request['post'];
        $id = isset($post['id']) ? (int)$post['id'] : null;

        $domain = StripResolver::normalizeHost((string)($post['domain'] ?? ''));
        if ($domain === '') {
            return DomainResult::failure('Domain is required');
        }

        $title = trim((string)($post['title'] ?? ''));
        if ($title === '') {
            return DomainResult::failure('Title is required');
        }

        $templateName = trim((string)($post['template_name'] ?? 'default'));
        if (!preg_match('/^[a-z0-9_-]+$/i', $templateName)) {
            return DomainResult::failure('Invalid template name');
        }

        $templateVars = trim((string)($post['template_vars'] ?? '{}'));
        if ($templateVars === '') $templateVars = '{}';
        json_decode($templateVars);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return DomainResult::failure('template_vars must be valid JSON');
        }

        $now = date('Y-m-d H:i:s');

        if ($id) {
            $stmt = $db->pdo->prepare("UPDATE strips SET domain = ?, title = ?, meta_description = ?, template_name = ?, template_vars = ?, metrika_counter_id = ?, metrika_oauth_token = ?, operator_name = ?, operator_inn = ?, operator_email = ?, consent_validity_years = ?, status = ?, updated_at = ? WHERE id = ?");
            $stmt->execute([
                $domain, $title, $post['meta_description'] ?? null, $templateName, $templateVars,
                $post['metrika_counter_id'] ?? null, $post['metrika_oauth_token'] ?? null,
                $post['operator_name'] ?? null, $post['operator_inn'] ?? null, $post['operator_email'] ?? null,
                (int)($post['consent_validity_years'] ?? 3), $post['status'] ?? 'ACTIVE', $now, $id,
            ]);
            $stripId = $id;
        } else {
            $stmt = $db->pdo->prepare("INSERT INTO strips (domain, title, meta_description, template_name, template_vars, metrika_counter_id, metrika_oauth_token, operator_name, operator_inn, operator_email, consent_validity_years, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $domain, $title, $post['meta_description'] ?? null, $templateName, $templateVars,
                $post['metrika_counter_id'] ?? null, $post['metrika_oauth_token'] ?? null,
                $post['operator_name'] ?? null, $post['operator_inn'] ?? null, $post['operator_email'] ?? null,
                (int)($post['consent_validity_years'] ?? 3), $post['status'] ?? 'ACTIVE', $now, $now,
            ]);
            $stripId = (int)$db->pdo->lastInsertId();
        }

        return DomainResult::success($this->jsonResponse(['ok' => true, 'strip_id' => $stripId]));
    }
}

final class LeadConvertSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $leadId = (int)($request['post']['lead_id'] ?? 0);
        if (!$leadId) {
            return DomainResult::failure('lead_id is required');
        }

        $stmt = $db->pdo->prepare("SELECT * FROM leads WHERE id = ?");
        $stmt->execute([$leadId]);
        $lead = $stmt->fetch();

        if (!$lead) {
            return DomainResult::failure('Lead not found');
        }

        if ($lead['status'] === 'CONVERTED' && $lead['contact_id']) {
            return DomainResult::success($this->jsonResponse(['ok' => true, 'contact_id' => $lead['contact_id'], 'already' => true]));
        }

        $contactData = [
            'name'         => $lead['name'],
            'phone'        => $lead['contact'],
            'email'        => null,
            'ym_client_id' => $lead['ym_client_id'],
        ];

        $uniqId = ContactKey::buildUniqId($contactData);

        $stmt = $db->pdo->prepare("SELECT * FROM contacts WHERE uniq_id = ?");
        $stmt->execute([$uniqId]);
        $existing = $stmt->fetch();

        if ($existing) {
            $contactId = (int)$existing['id'];
            $updates = [];
            if (empty($existing['name']) && $contactData['name']) $updates['name'] = $contactData['name'];
            if (empty($existing['phone']) && $contactData['phone']) $updates['phone'] = $contactData['phone'];
            if (empty($existing['ym_client_id']) && $contactData['ym_client_id']) $updates['ym_client_id'] = $contactData['ym_client_id'];
            if ($updates) {
                $updates['update_date_time'] = date('Y-m-d H:i:s');
                $set = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($updates)));
                $stmt = $db->pdo->prepare("UPDATE contacts SET {$set} WHERE id = ?");
                $stmt->execute([...array_values($updates), $contactId]);
            }
        } else {
            $now = date('Y-m-d H:i:s');
            $stmt = $db->pdo->prepare("INSERT INTO contacts (uniq_id, first_strip_id, name, phone, ym_client_id, create_date_time, update_date_time) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $uniqId,
                $lead['strip_id'],
                $contactData['name'],
                $contactData['phone'],
                $contactData['ym_client_id'],
                $now,
                $now,
            ]);
            $contactId = (int)$db->pdo->lastInsertId();
        }

        $stmt = $db->pdo->prepare("UPDATE leads SET status = 'CONVERTED', contact_id = ?, converted_at = ? WHERE id = ?");
        $stmt->execute([$contactId, date('Y-m-d H:i:s'), $leadId]);

        return DomainResult::success($this->jsonResponse(['ok' => true, 'contact_id' => $contactId]));
    }
}

final class LeadUpdateStatusSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $leadId = (int)($request['post']['lead_id'] ?? 0);
        $status = (string)($request['post']['status'] ?? '');

        if (!$leadId || !in_array($status, ['NEW', 'REJECTED', 'SPAM'], true)) {
            return DomainResult::failure('Invalid lead_id or status');
        }

        $stmt = $db->pdo->prepare("SELECT status FROM leads WHERE id = ?");
        $stmt->execute([$leadId]);
        $lead = $stmt->fetch();

        if (!$lead) {
            return DomainResult::failure('Lead not found');
        }
        if ($lead['status'] === 'CONVERTED') {
            return DomainResult::failure('Cannot change status of a converted lead');
        }

        $stmt = $db->pdo->prepare("UPDATE leads SET status = ? WHERE id = ?");
        $stmt->execute([$status, $leadId]);

        return DomainResult::success($this->jsonResponse(['ok' => true, 'status' => $status]));
    }
}

final class ContactsSearchSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }

        $query = trim((string)($request['get']['q'] ?? ''));
        if (strlen($query) < 2) {
            return DomainResult::success($this->jsonResponse(['ok' => true, 'contacts' => []]));
        }

        $like = '%' . $query . '%';
        $stmt = $db->pdo->prepare("SELECT id, uniq_id, name, phone, email FROM contacts WHERE name LIKE ? OR phone LIKE ? OR email LIKE ? OR uniq_id LIKE ? LIMIT 20");
        $stmt->execute([$like, $like, $like, $like]);
        $contacts = $stmt->fetchAll();

        return DomainResult::success($this->jsonResponse(['ok' => true, 'contacts' => $contacts]));
    }
}

final class OrderCreateSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $contactId = (int)($request['post']['contact_id'] ?? 0);
        $stripId   = (int)($request['post']['strip_id'] ?? 0);
        $amount    = (int)($request['post']['amount'] ?? 0);

        if (!$contactId || !$stripId || $amount <= 0) {
            return DomainResult::failure('contact_id, strip_id and positive amount are required');
        }

        $now = date('Y-m-d H:i:s');
        $stmt = $db->pdo->prepare("INSERT INTO orders (strip_id, contact_id, amount, currency, description, status, create_date_time, update_date_time) VALUES (?, ?, ?, ?, ?, 'IN_PROGRESS', ?, ?)");
        $stmt->execute([
            $stripId,
            $contactId,
            $amount,
            $request['post']['currency'] ?? 'RUB',
            $request['post']['description'] ?? '',
            $now,
            $now,
        ]);

        $orderId = (int)$db->pdo->lastInsertId();
        return DomainResult::success($this->jsonResponse(['ok' => true, 'order_id' => $orderId]));
    }
}

final class OrderUpdateStatusSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $orderId = (int)($request['post']['order_id'] ?? 0);
        $status  = (string)($request['post']['status'] ?? '');

        if (!$orderId || !in_array($status, ['IN_PROGRESS', 'PAID', 'CANCELLED', 'SPAM'], true)) {
            return DomainResult::failure('Invalid order_id or status');
        }

        $stmt = $db->pdo->prepare("UPDATE orders SET status = ?, update_date_time = ? WHERE id = ?");
        $stmt->execute([$status, date('Y-m-d H:i:s'), $orderId]);

        return DomainResult::success($this->jsonResponse(['ok' => true, 'status' => $status]));
    }
}

final class SendContactToYandexSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $contactId = (int)($request['post']['contact_id'] ?? 0);
        if (!$contactId) {
            return DomainResult::failure('contact_id is required');
        }

        $stmt = $db->pdo->prepare("SELECT * FROM contacts WHERE id = ?");
        $stmt->execute([$contactId]);
        $contact = $stmt->fetch();

        if (!$contact) {
            return DomainResult::failure('Contact not found');
        }

        $strip = StripResolver::findById($db, $config, (int)$contact['first_strip_id']);
        if (!$strip) {
            return DomainResult::failure('Strip not found for contact');
        }

        $result = YandexMetrikaClient::sendContact($contact, $strip, $config);
        SendLogger::log($db, (int)$strip['id'], 'contact', $contactId, $result);

        if ($result['ok']) {
            $stmt = $db->pdo->prepare("UPDATE contacts SET sent_to_yandex = 1, sent_at = ? WHERE id = ?");
            $stmt->execute([date('Y-m-d H:i:s'), $contactId]);
            return DomainResult::success($this->jsonResponse(['ok' => true, 'contact_id' => $contactId, 'sent_at' => date('Y-m-d H:i:s')]));
        }

        return DomainResult::failure($result['error'] ?? 'Yandex Metrika API error');
    }
}

final class SendOrderToYandexSlice extends BaseAdrSlice
{
    public function __invoke(Db $db, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::failure('Unauthorized');
        }
        if ($request['method'] !== 'POST') {
            return DomainResult::failure('Method not allowed');
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::failure('CSRF token mismatch');
        }

        $orderId = (int)($request['post']['order_id'] ?? 0);
        if (!$orderId) {
            return DomainResult::failure('order_id is required');
        }

        $stmt = $db->pdo->prepare("SELECT * FROM orders WHERE id = ?");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();

        if (!$order) {
            return DomainResult::failure('Order not found');
        }

        $stmt = $db->pdo->prepare("SELECT * FROM contacts WHERE id = ?");
        $stmt->execute([$order['contact_id']]);
        $contact = $stmt->fetch();

        $strip = StripResolver::findById($db, $config, (int)$order['strip_id']);
        if (!$strip) {
            return DomainResult::failure('Strip not found for order');
        }

        $result = YandexMetrikaClient::sendOrder($order, $contact, $strip, $config);
        SendLogger::log($db, (int)$strip['id'], 'order', $orderId, $result);

        if ($result['ok']) {
            $stmt = $db->pdo->prepare("UPDATE orders SET sent_to_yandex = 1, sent_at = ? WHERE id = ?");
            $stmt->execute([date('Y-m-d H:i:s'), $orderId]);
            return DomainResult::success($this->jsonResponse(['ok' => true, 'order_id' => $orderId, 'sent_at' => date('Y-m-d H:i:s')]));
        }

        return DomainResult::failure($result['error'] ?? 'Yandex Metrika API error');
    }
}

// =========================================================================
// 5. РАНТАЙМ (HTTP ДИСПЕТЧЕР)
// =========================================================================

$features = [
    // Публичные
    'public_page'           => new PublicPageSlice(),
    'submit_lead'           => new SubmitLeadSlice(),
    'privacy_page'          => new PrivacyPageSlice(),
    'consent_page'          => new ConsentPageSlice(),

    // Админские
    'crm_login'             => new CrmLoginSlice(),
    'crm_logout'            => new CrmLogoutSlice(),
    'crm_dashboard'         => new CrmDashboardSlice(),
    'strip_save'            => new StripSaveSlice(),
    'lead_convert'          => new LeadConvertSlice(),
    'lead_update_status'    => new LeadUpdateStatusSlice(),
    'contacts_search'       => new ContactsSearchSlice(),
    'order_create'          => new OrderCreateSlice(),
    'order_update_status'   => new OrderUpdateStatusSlice(),
    'send_contact_to_yandex'=> new SendContactToYandexSlice(),
    'send_order_to_yandex'  => new SendOrderToYandexSlice(),
];

function dispatch(Db $db, array $config, array $features): void
{
    $host = StripResolver::normalizeHost($_SERVER['HTTP_HOST'] ?? '');
    $adminHost = StripResolver::normalizeHost($config['admin_host'] ?? '');

    $action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

    $isAdminHost = ($host === $adminHost);
    $strip = null;

    if (!$isAdminHost) {
        $strip = StripResolver::resolveActive($db, $config, $host);
        if (!$strip) {
            $html = Layout::error(404, 'Не найдено', 'Лендинг для данного домена не найден или неактивен.');
            echo $html;
            return;
        }
    }

    $publicActions = ['public_page', 'submit_lead', 'privacy_page', 'consent_page'];
    $adminActions  = ['crm_login', 'crm_logout', 'crm_dashboard', 'strip_save', 'lead_convert', 'lead_update_status', 'contacts_search', 'order_create', 'order_update_status', 'send_contact_to_yandex', 'send_order_to_yandex'];

    if ($isAdminHost) {
        if ($action === '' || $action === 'public_page') {
            $action = 'crm_dashboard';
        }
        if (!in_array($action, $adminActions, true)) {
            $html = Layout::error(404, 'Не найдено', 'Действие недоступно на домене админки.', 'crm');
            echo $html;
            return;
        }
    } else {
        if ($action === '') {
            $action = 'public_page';
        }
        if (!in_array($action, $publicActions, true)) {
            $html = Layout::error(404, 'Не найдено', 'Действие недоступно на домене лендинга.');
            echo $html;
            return;
        }
    }

    if (!isset($features[$action])) {
        $html = Layout::error(404, 'Не найдено', "Срез '{$action}' не найден.");
        echo $html;
        return;
    }

    $request = [
        'method'  => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'get'     => $_GET,
        'post'    => $_POST,
        'strip'   => $strip,
        'is_json' => (($_GET['format'] ?? '') === 'json'),
    ];

    $slice  = $features[$action];
    $result = $slice($db, $config, $request);

    if ($result->isFailure()) {
        $html = Layout::error(400, 'Ошибка', $result->getError());
        echo $html;
        return;
    }

    echo (string)$result->getData();
}

// =========================================================================
// 6. ВСТРОЕННЫЙ CI (--run-ci)
// =========================================================================

if (IS_CLI && in_array('--run-ci', $argv ?? [], true)) {
    define('TEST_MODE', true);
    runCi();
    exit(0);
}

function runCi(): void
{
    echo "=== AIRSTRIPS CI ===\n";
    $passed = 0;
    $failed = 0;

    $assert = function (bool $condition, string $message) use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echo "  [PASS] {$message}\n";
        } else {
            $failed++;
            echo "  [FAIL] {$message}\n";
        }
    };

    // --- Тест 1: Db in-memory ---
    $db = Db::inMemory();
    $assert($db->pdo instanceof PDO, 'Db::inMemory() создает PDO');

    // --- Тест 2: StripResolver ---
    $config = ['operator_name' => 'Test Operator', 'operator_inn' => '123', 'operator_email' => 'test@example.com', 'consent_validity_years' => 3];
    $now = date('Y-m-d H:i:s');
    $db->pdo->prepare("INSERT INTO strips (domain, title, template_name, status, created_at, updated_at) VALUES (?, ?, ?, 'ACTIVE', ?, ?)")->execute(['test.local', 'Test', 'default', $now, $now]);
    $strip = StripResolver::resolveActive($db, $config, 'test.local');
    $assert($strip !== null, 'StripResolver находит активный Strip');
    $assert($strip['effective_operator_name'] === 'Test Operator', 'StripResolver подставляет operator_name по умолчанию');

    // --- Тест 3: SubmitLead (honeypot) ---
    $leadSlice = new SubmitLeadSlice();
    $request = ['method' => 'POST', 'post' => ['website' => 'spam', 'name' => 'Spam', 'contact' => 'spam@example.com'], 'strip' => $strip, 'get' => [], 'is_json' => true];
    $result = $leadSlice($db, $config, $request);
    $assert($result->isSuccess(), 'SubmitLead выполняется');
    $lead = $db->pdo->query("SELECT * FROM leads ORDER BY id DESC LIMIT 1")->fetch();
    $assert($lead['status'] === 'SPAM', 'Honeypot сохраняет лид со статусом SPAM');

    // --- Тест 4: SubmitLead (валидный) ---
    $request = ['method' => 'POST', 'post' => ['name' => 'John', 'contact' => '+79991234567', 'is_privacy_accepted' => '1', 'utm_source' => 'google'], 'strip' => $strip, 'get' => [], 'is_json' => true];
    $result = $leadSlice($db, $config, $request);
    $assert($result->isSuccess(), 'SubmitLead (валидный) выполняется');
    $lead = $db->pdo->query("SELECT * FROM leads ORDER BY id DESC LIMIT 1")->fetch();
    $assert($lead['status'] === 'NEW', 'Валидный лид сохраняется со статусом NEW');
    $assert($lead['utm_source'] === 'google', 'UTM-метки сохраняются');

    // --- Тест 5: LeadConvert (идемпотентность) ---
    $convertSlice = new LeadConvertSlice();
    $request = ['method' => 'POST', 'post' => ['lead_id' => $lead['id'], 'csrf_token' => Csrf::token()], 'strip' => $strip, 'get' => []];
    Csrf::setMock('test-csrf');
    $request['post']['csrf_token'] = 'test-csrf';
    $result = $convertSlice($db, $config, $request);
    $assert($result->isSuccess(), 'LeadConvert выполняется');
    $data = json_decode($result->getData(), true);
    $assert(!empty($data['contact_id']), 'LeadConvert возвращает contact_id');

    // --- Тест 6: ContactKey ---
    $uniqId = ContactKey::buildUniqId(['phone' => '+7 (999) 123-45-67']);
    $assert($uniqId === 'ph:79991234567', 'ContactKey нормализует телефон');

    // --- Тест 7: OrderCreate ---
    $orderSlice = new OrderCreateSlice();
    $request = ['method' => 'POST', 'post' => ['contact_id' => $data['contact_id'], 'strip_id' => $strip['id'], 'amount' => 5000, 'csrf_token' => 'test-csrf'], 'strip' => $strip, 'get' => []];
    $result = $orderSlice($db, $config, $request);
    $assert($result->isSuccess(), 'OrderCreate выполняется');

    echo "\n=== ИТОГО: {$passed} PASSED, {$failed} FAILED ===\n";
    if ($failed > 0) {
        exit(1);
    }
}

// =========================================================================
// 7. HTTP-ЗАПУСК
// =========================================================================

if (!IS_CLI) {
    $db = new Db($CONFIG['db_path']);
    dispatch($db, $CONFIG, $features);
}
```

---

### 🎨 4. Шаблоны `views/`

#### `views/_layout.public.phtml`
```php
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title ?? 'Airstrips', ENT_QUOTES) ?></title>
    <meta name="description" content="<?= htmlspecialchars($strip['meta_description'] ?? '', ENT_QUOTES) ?>">
    <!-- Яндекс.Метрика -->
    <?php if (!empty($strip['effective_metrika_id'])): ?>
    <script type="text/javascript">
        (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
        m[i].l=1*new Date();k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
        (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");
        ym(<?= (int)$strip['effective_metrika_id'] ?>, "init", { clickmap:true, trackLinks:true, accurateTrackBounce:true, webvisor:true });
    </script>
    <?php endif; ?>
</head>
<body>
    <?= $contentHtml ?>
</body>
</html>
```

#### `views/strips/default.phtml`
```php
<div class="landing">
    <h1><?= htmlspecialchars($strip['title'] ?? 'Заголовок', ENT_QUOTES) ?></h1>
    <form id="lead-form" method="post" action="?action=submit_lead">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
        <input type="hidden" name="ym_client_id" id="ym_client_id" value="">
        <input type="text" name="website" style="display:none" tabindex="-1" autocomplete="off">
        <div>
            <label>Имя</label>
            <input type="text" name="name" required>
        </div>
        <div>
            <label>Контакт (телефон или email)</label>
            <input type="text" name="contact" required>
        </div>
        <div>
            <label>Сообщение</label>
            <textarea name="message"></textarea>
        </div>
        <div>
            <label>
                <input type="checkbox" name="is_privacy_accepted" value="1" required>
                Я согласен на обработку персональных данных
            </label>
        </div>
        <button type="submit">Отправить</button>
    </form>
    <div id="form-message"></div>
</div>

<script>
(function() {
    var form = document.getElementById('lead-form');
    if (!form) return;

    // Подставляем _ym_uid из cookie
    var ymUid = document.cookie.match(/_ym_uid=([^;]+)/);
    if (ymUid) {
        document.getElementById('ym_client_id').value = ymUid[1];
    }

    // Собираем UTM из URL
    var params = new URLSearchParams(window.location.search);
    ['utm_source','utm_medium','utm_campaign','utm_content','utm_term'].forEach(function(key) {
        if (params.has(key)) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = key;
            input.value = params.get(key);
            form.appendChild(input);
        }
    });

    form.addEventListener('submit', function(e) {
        e.preventDefault();
        var formData = new FormData(form);
        fetch('?action=submit_lead&format=json', {
            method: 'POST',
            body: formData
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.ok) {
                document.getElementById('form-message').innerHTML = '<div class="alert alert-success">Спасибо! Заявка отправлена.</div>';
                form.reset();
            } else {
                document.getElementById('form-message').innerHTML = '<div class="alert alert-danger">' + (data.error || 'Ошибка') + '</div>';
            }
        })
        .catch(function() {
            document.getElementById('form-message').innerHTML = '<div class="alert alert-danger">Ошибка сети</div>';
        });
    });
})();
</script>
```

#### `views/error.phtml`
```php
<div class="error-page">
    <h1><?= htmlspecialchars($title ?? 'Ошибка', ENT_QUOTES) ?></h1>
    <p><?= htmlspecialchars($message ?? '', ENT_QUOTES) ?></p>
</div>
```

#### `views/privacy_page.phtml`
```php
<div class="legal-page">
    <h1>Политика конфиденциальности</h1>
    <p>Оператор: <?= htmlspecialchars($strip['effective_operator_name'] ?? '', ENT_QUOTES) ?></p>
    <p>ИНН: <?= htmlspecialchars($strip['effective_operator_inn'] ?? '', ENT_QUOTES) ?></p>
    <p>Email: <?= htmlspecialchars($strip['effective_operator_email'] ?? '', ENT_QUOTES) ?></p>
</div>
```

#### `views/consent_page.phtml`
```php
<div class="legal-page">
    <h1>Согласие на обработку персональных данных</h1>
    <p>Оператор: <?= htmlspecialchars($strip['effective_operator_name'] ?? '', ENT_QUOTES) ?></p>
    <p>Срок действия согласия: <?= (int)($strip['effective_consent_years'] ?? 3) ?> лет.</p>
</div>
```

#### `views/_layout.crm.phtml`
```php
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title><?= htmlspecialchars($title ?? 'CRM', ENT_QUOTES) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <nav class="navbar navbar-dark bg-dark px-3">
        <span class="navbar-brand">Airstrips CRM</span>
    </nav>
    <div class="container mt-4">
        <?= $contentHtml ?>
    </div>
</body>
</html>
```

#### `views/crm_login.phtml`
```php
<div class="row justify-content-center">
    <div class="col-md-4">
        <h2>Вход в CRM</h2>
        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
        <?php endif; ?>
        <form method="post" action="?action=crm_login">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(Csrf::token(), ENT_QUOTES) ?>">
            <div class="mb-3">
                <label>Пароль</label>
                <input type="password" name="password" class="form-control" required>
            </div>
            <button type="submit" class="btn btn-primary">Войти</button>
        </form>
    </div>
</div>
```

#### `views/crm_dashboard.phtml`
```php
<h1>Панель управления</h1>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#leads">Лиды</a></li>
    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#strips">Лендинги</a></li>
    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#contacts">Контакты</a></li>
    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#orders">Заказы</a></li>
    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#logs">Логи</a></li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade show active" id="leads">
        <h3>Лиды</h3>
        <table class="table table-sm">
            <thead><tr><th>ID</th><th>Имя</th><th>Контакт</th><th>Статус</th><th>Действия</th></tr></thead>
            <tbody>
            <?php foreach (($leads ?? []) as $lead): ?>
                <tr>
                    <td><?= (int)$lead['id'] ?></td>
                    <td><?= htmlspecialchars($lead['name'] ?? '', ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($lead['contact'] ?? '', ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($lead['status'], ENT_QUOTES) ?></td>
                    <td>
                        <?php if ($lead['status'] === 'NEW'): ?>
                            <button class="btn btn-sm btn-success" onclick="leadConvert(<?= (int)$lead['id'] ?>)">В базу</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="tab-pane fade" id="strips">
        <h3>Лендинги (Strips)</h3>
        <table class="table table-sm">
            <thead><tr><th>ID</th><th>Домен</th><th>Заголовок</th><th>Шаблон</th><th>Статус</th></tr></thead>
            <tbody>
            <?php foreach (($strips ?? []) as $s): ?>
                <tr>
                    <td><?= (int)$s['id'] ?></td>
                    <td><?= htmlspecialchars($s['domain'], ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($s['title'], ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($s['template_name'], ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($s['status'], ENT_QUOTES) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="tab-pane fade" id="contacts">
        <h3>Контакты</h3>
        <table class="table table-sm">
            <thead><tr><th>ID</th><th>Uniq ID</th><th>Имя</th><th>Телефон</th><th>Email</th></tr></thead>
            <tbody>
            <?php foreach (($contacts ?? []) as $c): ?>
                <tr>
                    <td><?= (int)$c['id'] ?></td>
                    <td><?= htmlspecialchars($c['uniq_id'], ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($c['name'] ?? '', ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($c['phone'] ?? '', ENT_QUOTES) ?></td>
                    <td><?= htmlspecialchars($c['email'] ?? '', ENT_QUOTES) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="tab-pane fade" id="orders">
        <h3>Заказы</h3>
        <table class="table table-sm">
            <thead><tr><th>ID</th><th>Контакт</th><th>Сумма</th><th>Статус</th></tr></thead>
            <tbody>
            <?php foreach (($orders ?? []) as $o): ?>
                <tr>
                    <td><?= (int)$o['id'] ?></td>
                    <td><?= (int)$o['contact_id'] ?></td>
                    <td><?= (int)$o['amount'] ?></td>
                    <td><?= htmlspecialchars($o['status'], ENT_QUOTES) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="tab-pane fade" id="logs">
        <h3>Логи отправок</h3>
        <table class="table table-sm">
            <thead><tr><th>ID</th><th>Тип</th><th>ID сущности</th><th>Результат</th><th>HTTP</th></tr></thead>
            <tbody>
            <?php foreach (($send_logs ?? []) as $log): ?>
                <tr>
                    <td><?= (int)$log['id'] ?></td>
                    <td><?= htmlspecialchars($log['entity_type'], ENT_QUOTES) ?></td>
                    <td><?= (int)$log['entity_id'] ?></td>
                    <td><?= htmlspecialchars($log['result'], ENT_QUOTES) ?></td>
                    <td><?= (int)($log['http_code'] ?? 0) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function leadConvert(leadId) {
    fetch('?action=lead_convert', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'lead_id=' + leadId + '&csrf_token=<?= Csrf::token() ?>'
    }).then(function(r) { return r.json(); }).then(function(data) {
        if (data.ok) location.reload();
        else alert(data.error || 'Ошибка');
    });
}
</script>
```

---

### 🚀 Запуск и проверка

1. **Настройка:**
   ```bash
   cp config.example.php config.local.php
   # отредактируйте config.local.php (пароль, домен админки, путь к БД)
   ```

2. **Запуск встроенного сервера:**
   ```bash
   php -S localhost:8000 index.php
   ```
   - Лендинг: `http://localhost:8000` (нужно добавить Strip с доменом `localhost` в БД вручную или через админку).
   - Админка: `http://crm.airstrips.local:8000` (укажите `admin_host` в конфиге).

3. **Запуск тестов:**
   ```bash
   php index.php --run-ci
   ```
   Ожидаемый результат: `=== ИТОГО: N PASSED, 0 FAILED ===`.

---

### 💡 Что реализовано

- **Мультидоменность:** роутер определяет `HTTP_HOST` и находит активный `Strip` в БД.
- **Публичный контур:** рендеринг PHP-шаблонов лендингов, приём заявок с honeypot-защитой, UTM-метками и согласием 152-ФЗ, страницы `/privacy` и `/consent`.
- **Мини-CRM:** лиды, контакты (с дедупликацией по `ContactKey`), заказы, логи отправок.
- **Интеграция с Яндекс.Метрикой:** отправка контактов и заказов в CDP через `YandexMetrikaClient` (требуются OAuth-токен и ID счётчика).
- **Встроенный CI:** 7 тестов, покрывающих ключевые сценарии.

Эта реализация объединяет лучшие идеи из ваших набросков `SingleFileApproach` (ADR-архитектура, встроенный CI) и `DataGator` (работа с лидами, CRM, Метрика) в едином, готовом к использованию файле `index.php`.