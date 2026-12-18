<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

use App\Domain\StoreBusy;
use App\Presentation\AppFactory;
use App\Presentation\HttpRequest;
use App\Presentation\HttpResponse;

$request = HttpRequest::fromGlobals();
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) && $path !== '' ? $path : '/';

if ($path === '/favicon.ico') {
    http_response_code(204);
    exit;
}

// Serve static assets cleanly under /assets/*
if (str_starts_with($path, '/assets/')) {
    $candidate = realpath(__DIR__ . $path);
    $assetsRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'assets');
    if ($candidate !== false && $assetsRoot !== false && str_starts_with($candidate, $assetsRoot) && is_file($candidate)) {
        return false;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';
    exit;
}

// Multi-page HTML5 routes
$pages = [
    '/' => 'index.html',
    '/index.html' => 'index.html',
    '/manage' => 'manage.html',
    '/manage.html' => 'manage.html',
    '/admin' => 'admin.html',
    '/admin.html' => 'admin.html',
];

if ($request->method === 'GET' && isset($pages[$path])) {
    $file = __DIR__ . DIRECTORY_SEPARATOR . $pages[$path];
    if (is_file($file)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($file);
        exit;
    }
}

// API & health endpoints
try {
    $controller = AppFactory::create();
    $controller->handle($request)->send();
} catch (StoreBusy $exc) {
    HttpResponse::json(
        503,
        ['detail' => $exc->getMessage()],
        ['Retry-After' => '1', 'Cache-Control' => 'no-store'],
    )->send();
}
