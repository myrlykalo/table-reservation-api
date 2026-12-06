<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

use App\Application\BookingService;
use App\Domain\Visit;

$port = 8000;
for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--port' && isset($argv[$i + 1])) {
        $port = (int) $argv[++$i];
    } elseif (str_starts_with($argv[$i], '--port=')) {
        $port = (int) substr($argv[$i], 7);
    }
}
if ($port < 1 || $port > 65535) {
    fwrite(STDERR, "Номер порта должен быть в диапазоне 1–65535.\n");
    exit(1);
}

$base = "http://127.0.0.1:{$port}";

/**
 * @param array<string, mixed>|null $body
 * @param array<string, string|int> $params
 * @return array{0: int, 1: mixed}
 */
function apiRequest(
    string $base,
    string $method,
    string $route,
    ?array $body = null,
    ?string $guestKey = null,
    array $params = [],
    ?string $staffKey = null,
): array {
    $url = $base . $route . ($params !== [] ? '?' . http_build_query($params) : '');
    $headers = ['Accept: application/json'];
    $payload = null;
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    if ($guestKey !== null) {
        $headers[] = 'Authorization: Bearer ' . $guestKey;
    }
    if ($staffKey !== null) {
        $headers[] = 'X-Admin-Key: ' . $staffKey;
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $payload ?? '',
            'ignore_errors' => true,
            'timeout' => 8,
        ],
    ]);

    $raw = @file_get_contents($url, false, $context);
    if ($raw === false) {
        fwrite(STDERR, "Не удалось подключиться к {$url}. Убедитесь, что сервер запущен.\n");
        exit(1);
    }
    $statusLine = $http_response_header[0] ?? 'HTTP/1.1 500';
    preg_match('/\s(\d{3})\b/', $statusLine, $m);
    $status = isset($m[1]) ? (int) $m[1] : 500;
    return [$status, json_decode($raw, true)];
}

$tomorrow = (new \DateTimeImmutable('now', Visit::moscowTimeZone()))
    ->modify('+1 day')
    ->setTime(19, 0, 0);

$visit = [
    'start_at' => $tomorrow->format('Y-m-d\TH:i:sP'),
    'duration_minutes' => 90,
    'party_size' => 8,
];

[$code, $options] = apiRequest($base, 'GET', '/api/availability', params: $visit);
echo 'Свободные столы на завтра в 19:00: ' . $code . ' ' . json_encode($options, JSON_UNESCAPED_UNICODE) . PHP_EOL;
if ($code !== 200 || !is_array($options) || $options === []) {
    fwrite(STDERR, "Для примера нужен свободный стол на восемь. Используйте отдельную демонстрационную базу.\n");
    exit(1);
}

$key = BookingService::uuid4();
$body = [...$visit, 'guest_name' => 'Учебный гость'];
[$code, $booking] = apiRequest($base, 'POST', '/api/reservations', body: $body, guestKey: $key);
if ($code !== 201) {
    fwrite(STDERR, 'Создание не выполнено: ' . $code . ' ' . json_encode($booking, JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}

$route = '/api/reservations/' . $booking['id'];
echo 'Создание: ' . $code . ' ' . $booking['table']['label'] . ' ' . $booking['id'] . PHP_EOL;

try {
    [$code, $repeat] = apiRequest($base, 'POST', '/api/reservations', body: $body, guestKey: $key);
    $sameId = isset($repeat['id']) && $repeat['id'] === $booking['id'];
    echo 'Повтор исходной заявки: ' . $code . ' тот же ID: ' . ($sameId ? 'true' : 'false') . PHP_EOL;

    $moved = [...$visit, 'start_at' => $tomorrow->modify('+15 minutes')->format('Y-m-d\TH:i:sP')];
    [$code, $updated] = apiRequest($base, 'PUT', $route . '/visit', body: $moved, guestKey: $key);
    echo 'Перенос: ' . $code . ' ' . ($updated['start_at'] ?? $updated['detail'] ?? '') . PHP_EOL;

    $adminKey = getenv('BOOKING_ADMIN_KEY');
    if ($adminKey !== false && $adminKey !== '') {
        [$code, $rows] = apiRequest(
            $base,
            'GET',
            '/api/admin/reservations',
            params: ['day' => $tomorrow->format('Y-m-d')],
            staffKey: $adminKey,
        );
        $count = ($code === 200 && is_array($rows)) ? (string) count($rows) : '—';
        echo 'Журнал сотрудника: ' . $code . ' записей: ' . $count . PHP_EOL;
    }
} finally {
    [$code, $closed] = apiRequest($base, 'DELETE', $route, guestKey: $key);
    echo 'Отмена: ' . $code . ' ' . ($closed['status'] ?? '') . PHP_EOL;
    if ($code !== 200) {
        fwrite(STDERR, "Отмена не выполнена.\n");
        exit(1);
    }
}

[$code, $free] = apiRequest($base, 'GET', '/api/availability', params: $visit);
$restored = $code === 200 && is_array($free) && in_array($booking['table'], $free, true);
echo 'Стол снова свободен: ' . ($restored ? 'true' : 'false') . PHP_EOL;
