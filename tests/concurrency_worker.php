<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

use App\Domain\Clock;
use App\Domain\Visit;
use App\Presentation\AppFactory;
use App\Presentation\HttpRequest;

$dbPath = $argv[1];
$guestKey = $argv[2];
$barrierFile = $argv[3];
$nowIso = $argv[4];

$clock = new class($nowIso) implements Clock {
    public function __construct(private readonly string $iso) {}
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->iso, Visit::moscowTimeZone());
    }
};

$controller = AppFactory::create($dbPath, 'staff-test-only', $clock, 5000);

// Spin briefly until parent removes the barrier file so all worker processes fire simultaneously.
$deadline = microtime(true) + 10.0;
while (is_file($barrierFile) && microtime(true) < $deadline) {
    usleep(1000);
}

$payload = json_encode([
    'start_at' => '2026-11-25T19:00:00+03:00',
    'duration_minutes' => 90,
    'party_size' => 8,
    'guest_name' => 'Гость',
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

$response = $controller->handle(new HttpRequest(
    'POST',
    '/api/reservations',
    [],
    ['authorization' => 'Bearer ' . $guestKey, 'content-type' => 'application/json'],
    $payload,
));

echo json_encode([
    'status' => $response->status,
    'id' => is_array($response->body) ? ($response->body['id'] ?? null) : null,
], JSON_THROW_ON_ERROR);
