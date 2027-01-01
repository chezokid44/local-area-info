<?php
declare(strict_types=1);

// Every /api/... address comes here. The code itself lives in /app, outside the public folder.
require __DIR__ . '/../../app/bootstrap.php';

use App\{Account, Admin, ApiError, Approvals, Businesses, Checks, Events, Forum, Messages, News, Photos, Reports, Request};

$routes = [
    'GET site' => [Account::class, 'site'],
    'GET home' => [Account::class, 'home'],
    'POST register' => [Account::class, 'register'],
    'POST verify' => [Account::class, 'verify'],
    'POST login' => [Account::class, 'login'],
    'POST logout' => [Account::class, 'logout'],
    'POST forgot' => [Account::class, 'forgot'],
    'POST reset' => [Account::class, 'reset'],
    'POST password' => [Account::class, 'changePassword'],
    'POST account/delete' => [Account::class, 'close'],
    'POST contact' => [Messages::class, 'create'],
    'GET news' => [News::class, 'index'],
    'GET news/item' => [News::class, 'item'],
    'GET events' => [Events::class, 'month'],
    'GET events/item' => [Events::class, 'item'],
    'GET events/mine' => [Events::class, 'mine'],
    'POST events' => [Events::class, 'save'],
    'POST events/delete' => [Events::class, 'delete'],
    'GET businesses' => [Businesses::class, 'index'],
    'GET businesses/options' => [Businesses::class, 'options'],
    'GET businesses/item' => [Businesses::class, 'item'],
    'GET businesses/mine' => [Businesses::class, 'mine'],
    'POST businesses' => [Businesses::class, 'save'],
    'POST businesses/claim' => [Businesses::class, 'claim'],
    'POST businesses/delete' => [Businesses::class, 'delete'],
    'GET forum' => [Forum::class, 'categories'],
    'GET forum/topics' => [Forum::class, 'topics'],
    'GET forum/topic' => [Forum::class, 'topic'],
    'POST forum/topics' => [Forum::class, 'create'],
    'POST forum/posts' => [Forum::class, 'reply'],
    'POST forum/posts/edit' => [Forum::class, 'edit'],
    'POST forum/posts/delete' => [Forum::class, 'delete'],
    'GET photos' => [Photos::class, 'index'],
    'GET photos/item' => [Photos::class, 'item'],
    'GET photos/file' => [Photos::class, 'file'],
    'GET photos/mine' => [Photos::class, 'mine'],
    'POST photos' => [Photos::class, 'save'],
    'POST photos/delete' => [Photos::class, 'delete'],
    'POST reports' => [Reports::class, 'create'],
    'GET admin/overview' => [Admin::class, 'overview'],
    'GET admin/users' => [Admin::class, 'users'],
    'POST admin/users/role' => [Admin::class, 'setRole'],
    'POST admin/users/ban' => [Admin::class, 'banUser'],
    'POST admin/users/delete' => [Admin::class, 'deleteUser'],
    'GET admin/bans' => [Admin::class, 'bans'],
    'POST admin/bans' => [Admin::class, 'addBan'],
    'POST admin/bans/remove' => [Admin::class, 'removeBan'],
    'GET admin/approvals' => [Approvals::class, 'index'],
    'POST admin/approvals' => [Approvals::class, 'decide'],
    'GET admin/news' => [News::class, 'all'],
    'POST admin/news' => [News::class, 'save'],
    'POST admin/news/delete' => [News::class, 'delete'],
    'GET admin/words' => [Approvals::class, 'words'],
    'POST admin/words' => [Approvals::class, 'addWord'],
    'POST admin/words/remove' => [Approvals::class, 'removeWord'],
    'GET admin/businesses/history' => [Businesses::class, 'history'],
    'POST admin/businesses/undo' => [Businesses::class, 'undo'],
    'POST admin/businesses/release' => [Businesses::class, 'release'],
    'POST admin/forum/post' => [Forum::class, 'moderate'],
    'POST admin/forum/topic' => [Forum::class, 'manage'],
    'POST admin/forum/section' => [Forum::class, 'saveCategory'],
    'POST admin/forum/section/delete' => [Forum::class, 'deleteCategory'],
    'GET admin/reports' => [Reports::class, 'index'],
    'POST admin/reports' => [Reports::class, 'resolve'],
    'GET admin/messages' => [Messages::class, 'index'],
    'POST admin/messages/close' => [Messages::class, 'close'],
    'GET admin/checks' => [Checks::class, 'index'],
    'POST admin/checks/email' => [Checks::class, 'email'],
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
