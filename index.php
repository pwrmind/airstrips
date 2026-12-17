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

        if (!is_file(__DIR__ . '/views/strips/' . $templateName . '.phtml')) {
            $templateName = 'default';
        }

        $csrf = Csrf::token();

        // В preview-режиме форма должна помнить strip_id (иначе POST уйдёт без резолва)
        $previewStripId = isset($request['get']['strip_id']) ? (int)$request['get']['strip_id'] : null;
        $formAction = '?action=submit_lead' . ($previewStripId ? '&strip_id=' . $previewStripId : '');

        $content = Engine::view('strips/' . $templateName, [
            'strip'      => $strip,
            'vars'       => $strip['vars'] ?? [],
            'csrf'       => $csrf,
            'formAction' => $formAction,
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

    // Список админских хостов: основной + dev_hosts
    $adminHosts = array_merge(
        [StripResolver::normalizeHost((string)($config['admin_host'] ?? ''))],
        array_map([StripResolver::class, 'normalizeHost'], $config['dev_hosts'] ?? ['localhost', '127.0.0.1', '::1'])
    );
    $isAdminHost = in_array($host, $adminHosts, true);

    $action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
    $previewStripId = isset($_GET['strip_id']) ? (int)$_GET['strip_id'] : null;

    $publicActions = ['public_page', 'submit_lead', 'privacy_page', 'consent_page'];
    $adminActions  = [
        'crm_login', 'crm_logout', 'crm_dashboard', 'strip_save',
        'lead_convert', 'lead_update_status', 'contacts_search',
        'order_create', 'order_update_status',
        'send_contact_to_yandex', 'send_order_to_yandex',
    ];

    $strip = null;

    // Preview: любой хост может посмотреть любой Strip по ?strip_id=N
    // (работает только для публичных действий — админские срезы так не вызвать)
    if ($previewStripId !== null && in_array($action, $publicActions, true)) {
        $strip = StripResolver::findById($db, $config, $previewStripId);
        if (!$strip) {
            echo Layout::error(404, 'Не найдено', "Strip #{$previewStripId} не найден.");
            return;
        }
        $isAdminHost = false; // роутим как лендинг
    } elseif (!$isAdminHost) {
        // Обычный резолв по домену
        $strip = StripResolver::resolveActive($db, $config, $host);
        if (!$strip) {
            echo Layout::error(404, 'Не найдено', 'Лендинг для домена ' . htmlspecialchars($host, ENT_QUOTES) . ' не найден.');
            return;
        }
    }

    // Проверка допустимости действия
    if ($isAdminHost) {
        if ($action === '' || $action === 'public_page') {
            $action = 'crm_dashboard';
        }
        if (!in_array($action, $adminActions, true)) {
            echo Layout::error(404, 'Не найдено', 'Действие недоступно на домене админки.', 'crm');
            return;
        }
    } else {
        if ($action === '') {
            $action = 'public_page';
        }
        if (!in_array($action, $publicActions, true)) {
            echo Layout::error(404, 'Не найдено', 'Действие недоступно на домене лендинга.');
            return;
        }
    }

    if (!isset($features[$action])) {
        echo Layout::error(404, 'Не найдено', "Срез '{$action}' не найден.");
        return;
    }

    $request = [
        'method'  => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'get'     => $_GET,
        'post'    => $_POST,
        'strip'   => $strip,
        'is_json' => (($_GET['format'] ?? '') === 'json'),
    ];

    $result = $features[$action]($db, $config, $request);

    if ($result->isFailure()) {
        echo Layout::error(400, 'Ошибка', $result->getError());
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

    // Хелпер для читаемой диагностики failure-ов
    $assertResult = function (DomainResult $result, string $message) use ($assert): void {
        $suffix = $result->isFailure() ? ' [' . $result->getError() . ']' : '';
        $assert($result->isSuccess(), $message . $suffix);
    };

    // --- Тест 1: Db in-memory ---
    $db = Db::inMemory();
    $assert($db->pdo instanceof PDO, 'Db::inMemory() создает PDO');

    // --- Тест 2: StripResolver ---
    $config = [
        'operator_name'          => 'Test Operator',
        'operator_inn'           => '123',
        'operator_email'         => 'test@example.com',
        'consent_validity_years' => 3,
        'metrika_counter_id'     => '',
        'metrika_oauth_token'    => '',
        'ym_status_map'          => ['IN_PROGRESS' => 'IN_PROGRESS', 'PAID' => 'PAID', 'CANCELLED' => 'CANCELLED', 'SPAM' => 'SPAM'],
        'crm_password'           => 'admin123',
        'admin_host'             => 'admin.test',
        'notify_email'           => '',
    ];
    $now = date('Y-m-d H:i:s');
    $db->pdo->prepare("INSERT INTO strips (domain, title, template_name, status, created_at, updated_at) VALUES (?, ?, ?, 'ACTIVE', ?, ?)")->execute(['test.local', 'Test', 'default', $now, $now]);
    $strip = StripResolver::resolveActive($db, $config, 'test.local');
    $assert($strip !== null, 'StripResolver находит активный Strip');
    $assert($strip['effective_operator_name'] === 'Test Operator', 'StripResolver подставляет operator_name по умолчанию');

    // --- Тест 3: SubmitLead (honeypot) ---
    $leadSlice = new SubmitLeadSlice();
    $request = [
        'method'  => 'POST',
        'post'    => ['website' => 'spam', 'name' => 'Spam', 'contact' => 'spam@example.com'],
        'strip'   => $strip,
        'get'     => [],
        'is_json' => true,
    ];
    $result = $leadSlice($db, $config, $request);
    $assertResult($result, 'SubmitLead выполняется');
    $lead = $db->pdo->query("SELECT * FROM leads ORDER BY id DESC LIMIT 1")->fetch();
    $assert($lead['status'] === 'SPAM', 'Honeypot сохраняет лид со статусом SPAM');

    // --- Тест 4: SubmitLead (валидный) ---
    $request = [
        'method'  => 'POST',
        'post'    => [
            'name'                => 'John',
            'contact'             => '+79991234567',
            'is_privacy_accepted' => '1',
            'utm_source'          => 'google',
        ],
        'strip'   => $strip,
        'get'     => [],
        'is_json' => true,
    ];
    $result = $leadSlice($db, $config, $request);
    $assertResult($result, 'SubmitLead (валидный) выполняется');
    $lead = $db->pdo->query("SELECT * FROM leads ORDER BY id DESC LIMIT 1")->fetch();
    $assert($lead['status'] === 'NEW', 'Валидный лид сохраняется со статусом NEW');
    $assert($lead['utm_source'] === 'google', 'UTM-метки сохраняются');

    // =====================================================================
    // АДМИНСКИЕ ТЕСТЫ: требуется замокать CrmAuth + CSRF
    // =====================================================================
    CrmAuth::setMock(['crm_authenticated' => true]);
    Csrf::setMock('test-csrf');

    // --- Тест 5: LeadConvert ---
    $convertSlice = new LeadConvertSlice();
    $request = [
        'method' => 'POST',
        'post'   => ['lead_id' => $lead['id'], 'csrf_token' => 'test-csrf'],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $convertSlice($db, $config, $request);
    $assertResult($result, 'LeadConvert выполняется');
    $data = json_decode((string)$result->getData(), true);
    $contactId = $data['contact_id'] ?? null;
    $assert(!empty($contactId), 'LeadConvert возвращает contact_id');

    // --- Тест 5b: LeadConvert (идемпотентность) ---
    $request = [
        'method' => 'POST',
        'post'   => ['lead_id' => $lead['id'], 'csrf_token' => 'test-csrf'],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $convertSlice($db, $config, $request);
    $assertResult($result, 'LeadConvert (повторный вызов) выполняется');
    $data2 = json_decode((string)$result->getData(), true);
    $assert(!empty($data2['already']) && ($data2['contact_id'] ?? null) === $contactId, 'LeadConvert идемпотентен (already=true, тот же contact_id)');

    // --- Тест 5c: LeadUpdateStatus запрещает менять CONVERTED ---
    $updateLeadSlice = new LeadUpdateStatusSlice();
    $request = [
        'method' => 'POST',
        'post'   => ['lead_id' => $lead['id'], 'status' => 'REJECTED', 'csrf_token' => 'test-csrf'],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $updateLeadSlice($db, $config, $request);
    $assert($result->isFailure(), 'LeadUpdateStatus запрещает смену статуса у CONVERTED-лида');

    // --- Тест 6: ContactKey ---
    $uniqId = ContactKey::buildUniqId(['phone' => '+7 (999) 123-45-67']);
    $assert($uniqId === 'ph:79991234567', 'ContactKey нормализует телефон');

    // --- Тест 7: OrderCreate ---
    $orderSlice = new OrderCreateSlice();
    $request = [
        'method' => 'POST',
        'post'   => [
            'contact_id' => $contactId,
            'strip_id'   => $strip['id'],
            'amount'     => 5000,
            'csrf_token' => 'test-csrf',
        ],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $orderSlice($db, $config, $request);
    $assertResult($result, 'OrderCreate выполняется');
    $orderData = json_decode((string)$result->getData(), true);
    $orderId = $orderData['order_id'] ?? null;
    $assert(!empty($orderId), 'OrderCreate возвращает order_id');

    // --- Тест 8: OrderUpdateStatus (IN_PROGRESS -> PAID) ---
    $orderStatusSlice = new OrderUpdateStatusSlice();
    $request = [
        'method' => 'POST',
        'post'   => ['order_id' => $orderId, 'status' => 'PAID', 'csrf_token' => 'test-csrf'],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $orderStatusSlice($db, $config, $request);
    $assertResult($result, 'OrderUpdateStatus (PAID) выполняется');
    $order = $db->pdo->query("SELECT status FROM orders WHERE id = " . (int)$orderId)->fetch();
    $assert($order['status'] === 'PAID', 'OrderUpdateStatus изменил статус на PAID');

    // --- Тест 9: Неактивный Strip не резолвится ---
    $db->pdo->prepare("INSERT INTO strips (domain, title, template_name, status, created_at, updated_at) VALUES (?, ?, ?, 'DRAFT', ?, ?)")->execute(['draft.local', 'Draft', 'default', $now, $now]);
    $draftStrip = StripResolver::resolveActive($db, $config, 'draft.local');
    $assert($draftStrip === null, 'StripResolver не отдаёт неактивный Strip (status=DRAFT)');

    // --- Тест 10: StripSave — нормализация домена и валидация JSON ---
    $stripSaveSlice = new StripSaveSlice();
    $request = [
        'method' => 'POST',
        'post'   => [
            'domain'        => 'WWW.Promo.RU:8080',
            'title'         => 'Promo',
            'template_name' => 'default',
            'template_vars' => '{"offer":"-50%"}',
            'csrf_token'    => 'test-csrf',
        ],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $stripSaveSlice($db, $config, $request);
    $assertResult($result, 'StripSave выполняется');
    $saveData = json_decode((string)$result->getData(), true);
    $newStripId = $saveData['strip_id'] ?? null;
    $saved = $db->pdo->query("SELECT domain FROM strips WHERE id = " . (int)$newStripId)->fetch();
    $assert(($saved['domain'] ?? '') === 'promo.ru', 'StripSave нормализует домен (WWW.Promo.RU:8080 -> promo.ru)');

    // --- Тест 11: StripSave — невалидный JSON в template_vars ---
    $request = [
        'method' => 'POST',
        'post'   => [
            'domain'        => 'another.local',
            'title'         => 'Another',
            'template_name' => 'default',
            'template_vars' => '{not-a-json}',
            'csrf_token'    => 'test-csrf',
        ],
        'strip'  => $strip,
        'get'    => [],
    ];
    $result = $stripSaveSlice($db, $config, $request);
    $assert($result->isFailure(), 'StripSave отклоняет невалидный JSON в template_vars');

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