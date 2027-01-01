<?php
declare(strict_types=1);

// Every /api/... address comes here. The code itself lives in /app, outside the public folder.
require __DIR__ . '/../../app/bootstrap.php';

use App\{Account, Admin, ApiError, Request};

$routes = [
    'GET site' => [Account::class, 'site'],
    'POST register' => [Account::class, 'register'],
    'POST verify' => [Account::class, 'verify'],
    'POST login' => [Account::class, 'login'],
    'POST logout' => [Account::class, 'logout'],
    'POST forgot' => [Account::class, 'forgot'],
    'POST reset' => [Account::class, 'reset'],
    'POST password' => [Account::class, 'changePassword'],
    'GET admin/overview' => [Admin::class, 'overview'],
    'GET admin/users' => [Admin::class, 'users'],
    'POST admin/users/role' => [Admin::class, 'setRole'],
    'POST admin/users/ban' => [Admin::class, 'banUser'],
    'GET admin/bans' => [Admin::class, 'bans'],
    'POST admin/bans' => [Admin::class, 'addBan'],
    'POST admin/bans/remove' => [Admin::class, 'removeBan'],
    'POST admin/settings' => [Admin::class, 'saveSettings'],
];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $path = trim(preg_replace('#^/api(/|$)#', '', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), '/');
    $handler = $routes[Request::method() . ' ' . $path] ?? throw new ApiError(404, 'Not found.');
    if (Request::method() !== 'GET') {
        Request::assertSameSite();
    }
    $result = $handler();
    echo json_encode($result ?: new stdClass(), JSON_THROW_ON_ERROR);
} catch (ApiError $e) {
    http_response_code($e->status);
    echo json_encode(['error' => $e->getMessage(), 'field' => $e->field]);
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    echo json_encode(['error' => 'Something went wrong on our side. Please try again.', 'field' => null]);
}
