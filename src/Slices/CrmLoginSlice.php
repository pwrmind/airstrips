<?php

declare(strict_types=1);

namespace App\Slices;

use App\Infrastructure\FileEventStore;
use App\Infrastructure\StripStore;
use App\Support\CrmAuth;
use App\Support\DomainResult;
use App\Support\Layout;
use App\Support\View;

/**
 * Страница входа в CRM (только на админских хостах).
 */
final class CrmLoginSlice extends BaseSlice
{
    public function __invoke(FileEventStore $events, StripStore $strips, array $config, array $request): DomainResult
    {
        if (CrmAuth::isAuthenticated()) {
            return DomainResult::success($this->redirect('?action=crm_dashboard'));
        }

        $error = null;
        if ($this->isPost($request)) {
            if (!$this->verifyCsrf($request)) {
                return DomainResult::failure('CSRF token mismatch');
            }
            if (CrmAuth::checkPassword($config, (string)($request['post']['password'] ?? ''))) {
                CrmAuth::login();
                return DomainResult::success($this->redirect('?action=crm_dashboard'));
            }
            $error = 'Неверный пароль';
        }

        $content = View::render('crm_login', ['error' => $error]);
        return DomainResult::success(Layout::render('crm', 'Вход в CRM', $content));
    }

    private function redirect(string $to): string
    {
        if (!headers_sent()) {
            http_response_code(302);
            header('Location: ' . $to);
        }
        return '<script>location.href="' . View::e($to) . '";</script>';
    }
}
