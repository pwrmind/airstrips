<?php
// index.php — airstrips: мультидоменный агрегатор лендингов.
// Каркас: SingleFileApproach (ADR, один файл, --run-ci).
// Домен:  DataGator (Event Sourcing: DomainEvent, FileEventStore, LeadAggregate).
// UI:     DataGatorV2 (Alpine.js + Bootstrap 5).

declare(strict_types=1);

if (php_sapi_name() === 'cli-server') {
    $__uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    if ($__uri !== '/' && strpos($__uri, '..') === false) {
        $__file = __DIR__ . rawurldecode($__uri);
        if (is_file($__file)) return false;
    }
}

define('IS_CLI', php_sapi_name() === 'cli');
define('TEST_MODE', false);

$configPath = is_file(__DIR__ . '/config.local.php')
    ? __DIR__ . '/config.local.php'
    : __DIR__ . '/config.example.php';

if (!is_file($configPath)) {
    http_response_code(500);
    exit('Config not found. Copy config.example.php to config.local.php');
}
$CONFIG = require $configPath;

if (!IS_CLI && session_status() === PHP_SESSION_NONE) {
    session_start();
}

// =========================================================================
// 1. ИНФРАСТРУКТУРА: Event Sourcing + Strip Store + View Engine
// =========================================================================

final class DomainEvent
{
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $aggregateId,
        public array  $payload,
        public string $occurredAt,
        public int    $version = 1
    ) {}

    public function toArray(): array
    {
        return [
            'event_id'     => $this->eventId,
            'event_type'   => $this->eventType,
            'aggregate_id' => $this->aggregateId,
            'payload'      => $this->payload,
            'occurred_at'  => $this->occurredAt,
            'version'      => $this->version,
        ];
    }

    public static function fromArray(array $d): self
    {
        return new self(
            (string)($d['event_id'] ?? ''),
            (string)($d['event_type'] ?? ''),
            (string)($d['aggregate_id'] ?? ''),
            is_array($d['payload'] ?? null) ? $d['payload'] : [],
            (string)($d['occurred_at'] ?? ''),
            (int)($d['version'] ?? 1)
        );
    }
}

final class FileEventStore
{
    private string $path;

    public function __construct(string $dataDir)
    {
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0775, true);
        }
        $this->path = rtrim($dataDir, '/\\') . '/events.jsonl';
    }

    public function append(DomainEvent $event): void
    {
        $line = json_encode($event->toArray(), JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }

    /** @return DomainEvent[] */
    public function all(): array
    {
        if (!is_file($this->path)) return [];
        $lines = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $events = [];
        foreach ($lines as $line) {
            $d = json_decode($line, true);
            if (is_array($d)) $events[] = DomainEvent::fromArray($d);
        }
        return $events;
    }

    /** @return DomainEvent[] */
    public function byAggregate(string $aggregateId): array
    {
        return array_values(array_filter(
            $this->all(),
            fn(DomainEvent $e) => $e->aggregateId === $aggregateId
        ));
    }
}

final class LeadAggregate
{
    public string $id;
    public string $status = 'NEW';
    public array  $data = [];

    private function __construct(string $id)
    {
        $this->id = $id;
    }

    /** @param DomainEvent[] $events */
    public static function fromEvents(string $aggregateId, array $events): self
    {
        $agg = new self($aggregateId);
        foreach ($events as $e) {
            $agg->apply($e);
        }
        return $agg;
    }

    public function apply(DomainEvent $e): void
    {
        if ($e->eventType === 'LeadCreated') {
            $this->data = array_merge($this->data, $e->payload);
            $this->data['id'] = $this->id;
            $this->data['created_at'] = $e->occurredAt;
            $this->status = 'NEW';
        } elseif ($e->eventType === 'LeadStatusUpdated') {
            $this->status = (string)($e->payload['status'] ?? $this->status);
            $this->data['status'] = $this->status;
            $this->data['updated_at'] = $e->occurredAt;
        }
    }

    public function toArray(): array
    {
        return array_merge($this->data, [
            'id'     => $this->id,
            'status' => $this->status,
        ]);
    }
}

final class StripStore
{
    private string $path;

    public function __construct(string $dataDir)
    {
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0775, true);
        }
        $this->path = rtrim($dataDir, '/\\') . '/strips.json';
    }

    public static function normalizeDomain(string $raw): string
    {
        $d = strtolower(trim($raw));
        $d = explode(':', $d)[0];
        $d = (string)preg_replace('/^www\./', '', $d);
        return trim($d);
    }

    public function all(): array
    {
        if (!is_file($this->path)) return [];
        $raw = file_get_contents($this->path);
        $data = json_decode((string)$raw, true);
        return is_array($data) ? $data : [];
    }

    public function saveAll(array $strips): void
    {
        file_put_contents(
            $this->path,
            json_encode(array_values($strips), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $s) {
            if (($s['id'] ?? '') === $id) return $s;
        }
        return null;
    }

    public function findByDomain(string $rawHost): ?array
    {
        $domain = self::normalizeDomain($rawHost);
        if ($domain === '') return null;
        foreach ($this->all() as $s) {
            if (($s['domain'] ?? '') === $domain && ($s['status'] ?? 'ACTIVE') === 'ACTIVE') {
                return $s;
            }
        }
        return null;
    }

    public function upsert(array $strip): array
    {
        $strips = $this->all();
        $id = $strip['id'] ?? ('strip_' . bin2hex(random_bytes(4)));
        $strip['id'] = $id;
        $strip['updated_at'] = date('Y-m-d H:i:s');

        $found = false;
        foreach ($strips as &$s) {
            if (($s['id'] ?? '') === $id) {
                $s = array_merge($s, $strip);
                $found = true;
                break;
            }
        }
        unset($s);

        if (!$found) {
            $strip['created_at'] = date('Y-m-d H:i:s');
            $strips[] = $strip;
        }

        $this->saveAll($strips);
        return $strip;
    }

    public function delete(string $id): void
    {
        $strips = array_values(array_filter(
            $this->all(),
            fn(array $s) => ($s['id'] ?? '') !== $id
        ));
        $this->saveAll($strips);
    }
}

final class Engine
{
    public static function view(string $template, array $data = []): string
    {
        $__path = __DIR__ . '/views/' . $template . '.phtml';
        if (!is_file($__path)) {
            throw new RuntimeException("View not found: {$template}");
        }
        $__level = ob_get_level();
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $__path;
            return (string)ob_get_clean();
        } finally {
            while (ob_get_level() > $__level) ob_end_clean();
        }
    }
}

final class Layout
{
    public static function render(string $layout, string $title, string $contentHtml, array $extra = []): string
    {
        return Engine::view('_layout.' . $layout, array_merge([
            'title'       => $title,
            'contentHtml' => $contentHtml,
            'csrf'        => Csrf::token(),
        ], $extra));
    }

    public static function error(int $code, string $title, string $message, string $layout = 'public'): string
    {
        if (!headers_sent()) http_response_code($code);
        $inner = Engine::view('error', ['title' => $title, 'message' => $message]);
        return self::render($layout, $title, $inner);
    }
}

final class Json
{
    public static function render(mixed $data, int $status = 200): string
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}

final class DomainResult
{
    private function __construct(
        private bool   $ok,
        private mixed  $data = null,
        private string $error = ''
    ) {}

    public static function success(mixed $data = null): self { return new self(true, $data); }
    public static function failure(string $error): self { return new self(false, null, $error); }
    public function isSuccess(): bool { return $this->ok; }
    public function isFailure(): bool { return !$this->ok; }
    public function getData(): mixed { return $this->data; }
    public function getError(): string { return $this->error; }
}

final class Csrf
{
    private static ?string $mock = null;
    public static function setMock(?string $t): void { self::$mock = $t; }

    public static function token(): string
    {
        if (self::$mock !== null) return self::$mock;
        if (!isset($_SESSION)) $_SESSION = [];
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
        }
        return (string)$_SESSION['csrf_token'];
    }

    public static function verify(?string $token): bool
    {
        if (self::$mock !== null) return $token !== null && hash_equals(self::$mock, $token);
        return $token !== null && isset($_SESSION['csrf_token'])
            && hash_equals((string)$_SESSION['csrf_token'], $token);
    }
}

final class CrmAuth
{
    private static ?array $mock = null;
    public static function setMock(?array $d): void { self::$mock = $d; }

    public static function login(): void
    {
        if (self::$mock !== null) { self::$mock['auth'] = true; return; }
        $_SESSION['crm_auth'] = true;
    }

    public static function logout(): void
    {
        if (self::$mock !== null) { self::$mock['auth'] = false; return; }
        unset($_SESSION['crm_auth']);
    }

    public static function isAuthenticated(): bool
    {
        if (self::$mock !== null) return !empty(self::$mock['auth']);
        return !empty($_SESSION['crm_auth']);
    }
}

abstract class BaseAdrSlice
{
    protected bool $skipCsrf = false;

    abstract public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult;

    protected function verifyCsrf(array $request): bool
    {
        if ($this->skipCsrf) return true;
        $token = $request['post']['csrf_token'] ?? null;
        return Csrf::verify($token);
    }
}

// =========================================================================
// 2. ПУБЛИЧНЫЕ СРЕЗЫ (лендинги)
// =========================================================================

final class LandingPageSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Strip не найден для этого домена.');
        }

        $template = (string)($strip['template'] ?? $config['default_template'] ?? 'default');
        if (!preg_match('/^[a-z0-9_-]+$/i', $template)) $template = 'default';
        $file = __DIR__ . '/views/landing_' . $template . '.phtml';
        if (!is_file($file)) $file = __DIR__ . '/views/landing_default.phtml';
        $viewName = basename($file, '.phtml');

        $previewId = $strip['_preview'] ? $strip['id'] : null;
        $formAction = '?action=submit_lead' . ($previewId ? '&preview_id=' . urlencode($previewId) : '');

        $content = Engine::view($viewName, [
            'strip'      => $strip,
            'csrf'       => Csrf::token(),
            'formAction' => $formAction,
            'isPreview'  => (bool)$previewId,
        ]);

        return DomainResult::success(Layout::render('public', $strip['title'] ?? 'Airstrips', $content, [
            'strip' => $strip,
        ]));
    }
}

final class SubmitLeadSlice extends BaseAdrSlice
{
    protected bool $skipCsrf = true;

    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        $strip = $request['strip'] ?? null;
        if (!$strip) {
            return DomainResult::failure('Strip не определён.');
        }

        $post = $request['post'] ?? [];
        $isSpam = !empty($post['website']);

        $name    = trim((string)($post['name'] ?? ''));
        $contact = trim((string)($post['contact'] ?? ''));

        if (!$isSpam && ($name === '' || $contact === '')) {
            return DomainResult::failure('Заполните имя и контакт.');
        }

        $leadId = 'lead_' . bin2hex(random_bytes(6));

        $payload = [
            'name'        => $name,
            'contact'     => $contact,
            'message'     => trim((string)($post['message'] ?? '')),
            'strip_id'    => $strip['id'] ?? null,
            'domain'      => $strip['domain'] ?? null,
            'utm_source'  => $post['utm_source']  ?? ($request['get']['utm_source'] ?? null),
            'utm_medium'  => $post['utm_medium']  ?? ($request['get']['utm_medium'] ?? null),
            'utm_campaign'=> $post['utm_campaign']?? ($request['get']['utm_campaign'] ?? null),
            'utm_content' => $post['utm_content'] ?? ($request['get']['utm_content'] ?? null),
            'utm_term'    => $post['utm_term']    ?? ($request['get']['utm_term'] ?? null),
            'yclid'       => $post['yclid']       ?? ($request['get']['yclid'] ?? null),
            'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent'  => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'is_spam'     => $isSpam,
        ];

        $event = new DomainEvent(
            'evt_' . bin2hex(random_bytes(6)),
            'LeadCreated',
            $leadId,
            $payload,
            date('Y-m-d H:i:s')
        );
        $events->append($event);

        if (!empty($request['is_json'])) {
            return DomainResult::success(Json::render([
                'ok'      => true,
                'lead_id' => $leadId,
                'spam'    => $isSpam,
            ]));
        }

        return DomainResult::success('<div class="alert alert-success">Заявка принята.</div>');
    }
}

// =========================================================================
// 3. АДМИНСКИЕ СРЕЗЫ (CRM + API)
// =========================================================================

final class CrmLoginSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (CrmAuth::isAuthenticated()) {
            return DomainResult::success('<script>location.href="?action=crm_dashboard";</script>');
        }

        $error = null;
        if (($request['method'] ?? 'GET') === 'POST') {
            if (!$this->verifyCsrf($request)) {
                return DomainResult::failure('CSRF token mismatch');
            }
            $pass = (string)($request['post']['password'] ?? '');
            if (hash_equals((string)$config['crm_password'], $pass)) {
                CrmAuth::login();
                return DomainResult::success('<script>location.href="?action=crm_dashboard";</script>');
            }
            $error = 'Неверный пароль';
        }

        $content = Engine::view('crm_login', ['error' => $error]);
        return DomainResult::success(Layout::render('crm', 'Вход в CRM', $content));
    }
}

final class CrmLogoutSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        CrmAuth::logout();
        return DomainResult::success('<script>location.href="?action=crm_login";</script>');
    }
}

final class CrmDashboardSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::success('<script>location.href="?action=crm_login";</script>');
        }

        $initial = $this->buildDashboardData($events, $strips);

        $content = Engine::view('crm_dashboard', [
            'initialJson' => json_encode($initial, JSON_UNESCAPED_UNICODE),
            'csrf'        => Csrf::token(),
        ]);

        return DomainResult::success(Layout::render('crm', 'Airstrips CRM', $content));
    }

    private function buildDashboardData(FileEventStore $events, StripStore $strips): array
    {
        $allEvents = $events->all();

        // Fold events into leads
        $byAgg = [];
        foreach ($allEvents as $e) {
            $byAgg[$e->aggregateId][] = $e;
        }

        $leads = [];
        foreach ($byAgg as $aggId => $aggEvents) {
            $first = $aggEvents[0]->eventType ?? '';
            if ($first === 'LeadCreated') {
                $leads[] = LeadAggregate::fromEvents($aggId, $aggEvents)->toArray();
            }
        }

        usort($leads, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

        $stats = [
            'total'    => count($leads),
            'new'      => count(array_filter($leads, fn($l) => ($l['status'] ?? '') === 'NEW')),
            'today'    => count(array_filter($leads, fn($l) => str_starts_with((string)($l['created_at'] ?? ''), date('Y-m-d')))),
        ];

        $stripList = array_reverse($strips->all());

        return [
            'leads'  => $leads,
            'strips' => $stripList,
            'events' => array_map(fn(DomainEvent $e) => $e->toArray(), array_reverse($allEvents)),
            'stats'  => $stats,
        ];
    }
}

final class ApiDashboardSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'Unauthorized'], 401));
        }
        $dash = new CrmDashboardSlice();
        $ref = new ReflectionMethod($dash, 'buildDashboardData');
        $ref->setAccessible(true);
        $data = $ref->invoke($dash, $events, $strips);
        return DomainResult::success(Json::render(['ok' => true] + $data));
    }
}

final class StripSaveSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'Unauthorized'], 401));
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'CSRF'], 403));
        }

        $post = $request['post'] ?? [];
        $domain = StripStore::normalizeDomain((string)($post['domain'] ?? ''));
        $title  = trim((string)($post['title'] ?? ''));

        if ($domain === '' || $title === '') {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'Домен и заголовок обязательны'], 422));
        }

        $existing = $strips->all();
        foreach ($existing as $s) {
            if (($s['domain'] ?? '') === $domain && ($s['id'] ?? '') !== ($post['id'] ?? '')) {
                return DomainResult::success(Json::render(['ok' => false, 'error' => 'Домен уже занят другой полосой'], 422));
            }
        }

        $strip = $strips->upsert([
            'id'       => $post['id'] ?? null,
            'domain'   => $domain,
            'title'    => $title,
            'template' => trim((string)($post['template'] ?? $config['default_template'] ?? 'default')) ?: 'default',
            'status'   => in_array($post['status'] ?? 'ACTIVE', ['ACTIVE', 'DRAFT'], true) ? $post['status'] : 'ACTIVE',
            'vars'     => [],
        ]);

        return DomainResult::success(Json::render(['ok' => true, 'strip' => $strip]));
    }
}

final class StripDeleteSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'Unauthorized'], 401));
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'CSRF'], 403));
        }
        $id = (string)($request['post']['id'] ?? '');
        if ($id !== '') $strips->delete($id);
        return DomainResult::success(Json::render(['ok' => true]));
    }
}

final class LeadStatusUpdateSlice extends BaseAdrSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (!CrmAuth::isAuthenticated()) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'Unauthorized'], 401));
        }
        if (!$this->verifyCsrf($request)) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'CSRF'], 403));
        }

        $leadId = (string)($request['post']['lead_id'] ?? '');
        $status = (string)($request['post']['status'] ?? '');
        if ($leadId === '' || !in_array($status, ['NEW', 'PROCESSED', 'REJECTED', 'SPAM'], true)) {
            return DomainResult::success(Json::render(['ok' => false, 'error' => 'Неверные параметры'], 422));
        }

        $events->append(new DomainEvent(
            'evt_' . bin2hex(random_bytes(6)),
            'LeadStatusUpdated',
            $leadId,
            ['status' => $status],
            date('Y-m-d H:i:s')
        ));

        return DomainResult::success(Json::render(['ok' => true, 'lead_id' => $leadId, 'status' => $status]));
    }
}

// =========================================================================
// 4. РОУТЕР
// =========================================================================

$features = [
    'landing_page'        => new LandingPageSlice(),
    'submit_lead'         => new SubmitLeadSlice(),
    'crm_login'           => new CrmLoginSlice(),
    'crm_logout'          => new CrmLogoutSlice(),
    'crm_dashboard'       => new CrmDashboardSlice(),
    'api_dashboard'       => new ApiDashboardSlice(),
    'strip_save'          => new StripSaveSlice(),
    'strip_delete'        => new StripDeleteSlice(),
    'lead_status_update'  => new LeadStatusUpdateSlice(),
];

function dispatch(FileEventStore $events, StripStore $strips, array $config, array $features): void
{
    $rawHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $host = StripStore::normalizeDomain($rawHost);

    $adminHosts = array_map(
        [StripStore::class, 'normalizeDomain'],
        $config['admin_hosts'] ?? ['localhost', '127.0.0.1']
    );
    $isAdminHost = in_array($host, $adminHosts, true);

    $action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
    $previewId = (string)($_GET['preview_id'] ?? $_POST['preview_id'] ?? '');

    $strip = null;

    // Preview: рендерим конкретный Strip на любом хосте (только для публичных действий)
    if ($previewId !== '' && in_array($action, ['landing_page', 'submit_lead'], true)) {
        $found = $strips->find($previewId);
        if ($found) {
            $found['_preview'] = true;
            $strip = $found;
            $isAdminHost = false;
        }
    } elseif (!$isAdminHost) {
        $strip = $strips->findByDomain($host);
    }

    // Дефолтные действия
    if ($isAdminHost) {
        if ($action === '') $action = CrmAuth::isAuthenticated() ? 'crm_dashboard' : 'crm_login';
    } else {
        if ($action === '') $action = 'landing_page';
    }

    // Публичный контур
    if (!$isAdminHost) {
        if (!in_array($action, ['landing_page', 'submit_lead'], true)) {
            echo Layout::error(404, 'Не найдено', 'Действие недоступно на домене лендинга.');
            return;
        }
        if (!$strip) {
            echo Layout::error(404, 'Домен не привязан', "Для домена <b>{$host}</b> не создана полоса. Добавьте её в CRM (раздел «Полосы») или откройте через Preview.");
            return;
        }
    } else {
        // Админский контур
        if (!in_array($action, ['crm_login', 'crm_logout', 'crm_dashboard', 'api_dashboard', 'strip_save', 'strip_delete', 'lead_status_update', 'landing_page', 'submit_lead'], true)) {
            echo Layout::error(404, 'Не найдено', 'Неизвестное действие.', 'crm');
            return;
        }
    }

    if (!isset($features[$action])) {
        echo Layout::error(404, 'Не найдено', "Срез {$action} не найден.");
        return;
    }

    $request = [
        'method'  => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'get'     => $_GET,
        'post'    => $_POST,
        'strip'   => $strip,
        'is_json' => (($_GET['format'] ?? '') === 'json') || str_starts_with($action, 'api_'),
    ];

    $result = $features[$action]($events, $strips, $config, $request);

    if ($result->isFailure()) {
        if ($request['is_json']) {
            echo Json::render(['ok' => false, 'error' => $result->getError()], 400);
        } else {
            echo Layout::error(400, 'Ошибка', $result->getError());
        }
        return;
    }

    echo (string)$result->getData();
}

// =========================================================================
// 5. ВСТРОЕННЫЙ CI (--run-ci)
// =========================================================================

if (IS_CLI && in_array('--run-ci', $argv ?? [], true)) {
    runCi();
    exit(0);
}

function runCi(): void
{
    echo "=== AIRSTRIPS CI ===\n";
    $passed = 0;
    $failed = 0;

    $assert = function (bool $cond, string $msg) use (&$passed, &$failed): void {
        if ($cond) { $passed++; echo "  [PASS] {$msg}\n"; }
        else       { $failed++; echo "  [FAIL] {$msg}\n"; }
    };

    $tmpDir = sys_get_temp_dir() . '/airstrips_ci_' . uniqid();
    mkdir($tmpDir, 0775, true);

    $events = new FileEventStore($tmpDir);
    $strips = new StripStore($tmpDir);
    $config = [
        'admin_hosts'      => ['admin.local', 'localhost'],
        'crm_password'     => 'secret',
        'data_dir'         => $tmpDir,
        'default_template' => 'default',
    ];

    // 1. StripStore
    $saved = $strips->upsert([
        'id' => null,
        'domain' => 'WWW.Promo.LOCAL:8080',
        'title' => 'Промо',
        'template' => 'default',
        'status' => 'ACTIVE',
    ]);
    $assert($saved['domain'] === 'promo.local', 'StripStore нормализует домен');
    $found = $strips->findByDomain('promo.local');
    $assert($found !== null && $found['id'] === $saved['id'], 'StripStore находит Strip по домену');

    // 2. Draft не отдается
    $strips->upsert(['id'=>'s_draft','domain'=>'draft.local','title'=>'Draft','template'=>'default','status'=>'DRAFT']);
    $assert($strips->findByDomain('draft.local') === null, 'DRAFT полоса не резолвится по домену');

    // 3. SubmitLead -> LeadCreated
    $submit = new SubmitLeadSlice();
    $req = [
        'method' => 'POST',
        'get' => [],
        'post' => [
            'name' => 'Иван',
            'contact' => '+79990001122',
            'utm_source' => 'yandex',
            'website' => '',
        ],
        'strip' => $found,
        'is_json' => true,
    ];
    $res = $submit($events, $strips, $config, $req);
    $assert($res->isSuccess(), 'SubmitLead выполняется');
    $data = json_decode((string)$res->getData(), true);
    $leadId = $data['lead_id'] ?? '';
    $assert($leadId !== '', 'SubmitLead возвращает lead_id');

    // 4. Honeypot -> SPAM
    $req['post']['website'] = 'spam-bot';
    $req['post']['name'] = '';
    $req['post']['contact'] = '';
    $res2 = $submit($events, $strips, $config, $req);
    $data2 = json_decode((string)$res2->getData(), true);
    $assert(!empty($data2['spam']), 'Honeypot помечает заявку как SPAM');

    // 5. EventStore + LeadAggregate
    $aggEvents = $events->byAggregate($leadId);
    $assert(count($aggEvents) === 1 && $aggEvents[0]->eventType === 'LeadCreated', 'EventStore хранит LeadCreated');
    $agg = LeadAggregate::fromEvents($leadId, $aggEvents);
    $leadArr = $agg->toArray();
    $assert(($leadArr['name'] ?? '') === 'Иван' && ($leadArr['utm_source'] ?? '') === 'yandex', 'LeadAggregate восстанавливает лид из событий');

    // 6. LeadStatusUpdated
    $upd = new LeadStatusUpdateSlice();
    CrmAuth::setMock(['auth' => true]);
    Csrf::setMock('ci_csrf');

    $res3 = $upd($events, $strips, $config, [
        'method' => 'POST',
        'get' => [],
        'post' => ['lead_id' => $leadId, 'status' => 'PROCESSED', 'csrf_token' => 'ci_csrf'],
        'strip' => null,
    ]);
    $agg2 = LeadAggregate::fromEvents($leadId, $events->byAggregate($leadId));
    $assert(($agg2->toArray()['status'] ?? '') === 'PROCESSED', 'LeadStatusUpdated меняет статус лида');

    // 7. StripSave + CSRF
    $saveSlice = new StripSaveSlice();
    $res4 = $saveSlice($events, $strips, $config, [
        'method' => 'POST',
        'get' => [],
        'post' => ['domain' => 'new.local', 'title' => 'New', 'template' => 'default', 'status' => 'ACTIVE', 'csrf_token' => 'ci_csrf'],
        'strip' => null,
    ]);
    $d4 = json_decode((string)$res4->getData(), true);
    $assert(!empty($d4['ok']) && ($d4['strip']['domain'] ?? '') === 'new.local', 'StripSave создаёт новую полосу');

    // Очистка
    array_map('unlink', glob($tmpDir . '/*') ?: []);
    @rmdir($tmpDir);

    echo "\n=== ИТОГО: {$passed} PASSED, {$failed} FAILED ===\n";
    if ($failed > 0) exit(1);
}

// =========================================================================
// 6. HTTP-ЗАПУСК
// =========================================================================

if (!IS_CLI) {
    $events = new FileEventStore($CONFIG['data_dir']);
    $strips = new StripStore($CONFIG['data_dir']);
    dispatch($events, $strips, $CONFIG, $features);
}