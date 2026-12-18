<?php

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

use App\Application\BookingService;
use App\Domain\Clock;
use App\Domain\StoreBusy;
use App\Domain\Visit;
use App\Infrastructure\SQLiteSession;
use App\Infrastructure\SQLiteStore;
use App\Presentation\ApiController;
use App\Presentation\AppFactory;
use App\Presentation\HttpRequest;
use App\Presentation\HttpResponse;

final class MutableClock implements Clock
{
    public function __construct(public \DateTimeImmutable $current) {}

    public function now(): \DateTimeImmutable
    {
        return $this->current;
    }
}

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private string $dbPath = '';
    private MutableClock $clock;
    private ApiController $app;
    private string $guestKey = '';
    /** @var array<string, mixed> */
    private array $visit = [];
    /** @var array<string, mixed> */
    private array $payload = [];
    private string $staffKey = 'staff-test-only';

    public function run(): int
    {
        $methods = array_values(array_filter(
            get_class_methods($this),
            static fn (string $m): bool => str_starts_with($m, 'test_'),
        ));

        $start = microtime(true);
        foreach ($methods as $method) {
            $this->setUp();
            try {
                $this->$method();
                $this->passed++;
                echo "[OK] {$method}\n";
            } catch (\Throwable $e) {
                $this->failed++;
                echo "[FAIL] {$method}: {$e->getMessage()}\n";
            } finally {
                $this->tearDown();
            }
        }

        $elapsed = number_format(microtime(true) - $start, 3);
        echo str_repeat('-', 70) . "\n";
        echo "Ran " . ($this->passed + $this->failed) . " tests in {$elapsed}s (passed={$this->passed}, failed={$this->failed})\n";
        return $this->failed === 0 ? 0 : 1;
    }

    private function setUp(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'booking-test-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0775, true);
        $this->dbPath = $tmpDir . DIRECTORY_SEPARATOR . 'test.sqlite3';
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-11-24T11:00:00+03:00'));
        $this->app = AppFactory::create($this->dbPath, $this->staffKey, $this->clock);
        $this->visit = [
            'start_at' => '2026-11-25T19:00:00+03:00',
            'duration_minutes' => 90,
            'party_size' => 8,
        ];
        $this->payload = [...$this->visit, 'guest_name' => 'Гость'];
        $this->guestKey = BookingService::uuid4();
    }

    private function tearDown(): void
    {
        $dir = dirname($this->dbPath);
        unset($this->app);
        gc_collect_cycles();
        if (is_dir($dir)) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    private function assertEqual(mixed $actual, mixed $expected, string $msg = ''): void
    {
        if ($actual !== $expected) {
            $a = json_encode($actual, JSON_UNESCAPED_UNICODE);
            $e = json_encode($expected, JSON_UNESCAPED_UNICODE);
            throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . "expected {$e}, got {$a}");
        }
    }

    private function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
    {
        if (!$cond) {
            throw new \RuntimeException($msg);
        }
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function call(
        string $method,
        string $path,
        ?array $json = null,
        array $query = [],
        array $headers = [],
        ?ApiController $app = null,
    ): HttpResponse {
        $raw = $json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : '';
        if ($json !== null) {
            $headers['content-type'] = 'application/json';
        }
        return ($app ?? $this->app)->handle(new HttpRequest($method, $path, $query, $headers, $raw));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function post(?array $body = null, ?string $key = null): HttpResponse
    {
        return $this->call(
            'POST',
            '/api/reservations',
            $body ?? $this->payload,
            [],
            ['authorization' => 'Bearer ' . ($key ?? $this->guestKey)],
        );
    }

    /**
     * @param list<string> $keys
     * @return list<array{status: int, id: ?string}>
     */
    private function runConcurrentWorkers(array $keys): array
    {
        $barrier = dirname($this->dbPath) . DIRECTORY_SEPARATOR . 'barrier.lock';
        file_put_contents($barrier, 'wait');

        $workerScript = __DIR__ . DIRECTORY_SEPARATOR . 'concurrency_worker.php';
        $php = PHP_BINARY;
        $nowIso = $this->clock->now()->format('Y-m-d\TH:i:sP');

        $procs = [];
        $pipesList = [];
        foreach ($keys as $key) {
            $cmd = [$php, $workerScript, $this->dbPath, $key, $barrier, $nowIso];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertTrue(is_resource($proc), 'Failed to launch PHP worker');
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        // Let all processes boot and reach the barrier, then release them simultaneously.
        usleep(180000);
        @unlink($barrier);

        $results = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            $stderr = stream_get_contents($pipesList[$i][2]);
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $exit = proc_close($proc);
            $this->assertEqual($exit, 0, "Worker {$i} failed: {$stderr}");
            $decoded = json_decode((string) $stdout, true, 16, JSON_THROW_ON_ERROR);
            $results[] = $decoded;
        }
        return $results;
    }

    public function test_best_fit_and_tie_break(): void
    {
        $first = $this->post([...$this->payload, 'party_size' => 3])->body;
        $second = $this->post([...$this->payload, 'party_size' => 3], BookingService::uuid4())->body;
        $this->assertEqual([$first['table']['label'], $second['table']['label']], ['T03', 'T04']);
    }

    public function test_public_search_excludes_guest_information(): void
    {
        $rows = $this->call('GET', '/api/availability', null, [
            'start_at' => $this->visit['start_at'],
            'duration_minutes' => '90',
            'party_size' => '8',
        ])->body;
        $this->assertEqual($rows, [['id' => 6, 'label' => 'T06', 'capacity' => 8]]);
        $this->post();
        $after = $this->call('GET', '/api/availability', null, [
            'start_at' => $this->visit['start_at'],
            'duration_minutes' => '90',
            'party_size' => '8',
        ])->body;
        $this->assertEqual($after, []);
    }

    public function test_same_key_and_equivalent_timezone_replay(): void
    {
        $first = $this->post();
        $again = $this->post([...$this->payload, 'start_at' => '2026-11-25T16:00:00Z']);
        $this->assertEqual([$first->status, $again->status], [201, 200]);
        $this->assertEqual($first->body, $again->body);
        $this->assertTrue(str_ends_with($first->headers['Location'] ?? '', $first->body['id']));
    }

    public function test_key_reuse_with_new_content_conflicts(): void
    {
        $this->post();
        $this->assertEqual($this->post([...$this->payload, 'guest_name' => 'Другой'])->status, 409);
    }

    public function test_concurrent_distinct_guests_get_one_table(): void
    {
        $keys = array_map(static fn (): string => BookingService::uuid4(), range(1, 8));
        $results = $this->runConcurrentWorkers($keys);
        $codes = array_map(static fn (array $r): int => $r['status'], $results);
        sort($codes);
        $this->assertEqual($codes, [201, 409, 409, 409, 409, 409, 409, 409]);

        $pdo = (new SQLiteStore($this->dbPath))->connect();
        $slots = (int) $pdo->query('SELECT count(*) FROM occupied_slots')->fetchColumn();
        $this->assertEqual($slots, 6);
    }

    public function test_simultaneous_retries_return_one_id(): void
    {
        $keys = array_fill(0, 4, $this->guestKey);
        $results = $this->runConcurrentWorkers($keys);
        $codes = array_map(static fn (array $r): int => $r['status'], $results);
        sort($codes);
        $ids = array_values(array_unique(array_map(static fn (array $r): ?string => $r['id'], $results)));
        $this->assertEqual($codes, [200, 200, 200, 201]);
        $this->assertEqual(count($ids), 1);
    }

    public function test_end_is_exclusive(): void
    {
        $this->post();
        $overlap = [...$this->payload, 'start_at' => '2026-11-25T20:15:00+03:00'];
        $adjacent = [...$this->payload, 'start_at' => '2026-11-25T20:30:00+03:00'];
        $this->assertEqual($this->post($overlap, BookingService::uuid4())->status, 409);
        $this->assertEqual($this->post($adjacent, BookingService::uuid4())->status, 201);
    }

    public function test_move_reuses_own_overlapping_slots(): void
    {
        $loc = $this->post()->headers['Location'];
        $new = [...$this->visit, 'start_at' => '2026-11-25T19:15:00+03:00'];
        $moved = $this->call('PUT', $loc . '/visit', $new, [], ['authorization' => 'Bearer ' . $this->guestKey]);
        $this->assertEqual($moved->status, 200);
        $this->assertEqual($moved->body['start_at'], $new['start_at']);
        $again = $this->call('PUT', $loc . '/visit', $new, [], ['authorization' => 'Bearer ' . $this->guestKey]);
        $this->assertEqual($again->body, $moved->body);
        $this->assertEqual($this->post()->body, $moved->body);
    }

    public function test_failed_move_preserves_original_slots(): void
    {
        $created = $this->post();
        $this->assertEqual($created->status, 201);
        $loc = $created->headers['Location'];
        $beforeBooking = $created->body;
        $reservationId = $beforeBooking['id'];

        $pdo = (new SQLiteStore($this->dbPath))->connect();
        $slotQuery = $pdo->prepare(
            'SELECT table_id, slot_start, reservation_id FROM occupied_slots WHERE reservation_id = ? ORDER BY slot_start'
        );
        $slotQuery->execute([$reservationId]);
        $beforeSlots = $slotQuery->fetchAll();
        $this->assertEqual(count($beforeSlots), 6);

        $new = [...$this->visit, 'start_at' => '2026-11-25T21:00:00+03:00'];
        $this->post([...$this->payload, ...$new], BookingService::uuid4());
        $failed = $this->call('PUT', $loc . '/visit', $new, [], ['authorization' => 'Bearer ' . $this->guestKey]);
        $this->assertEqual($failed->status, 409);

        $current = $this->call('GET', $loc, null, [], ['authorization' => 'Bearer ' . $this->guestKey]);
        $this->assertEqual($current->status, 200);
        $this->assertEqual($current->body['start_at'], $beforeBooking['start_at']);
        $this->assertEqual($current->body['end_at'], $beforeBooking['end_at']);
        $this->assertEqual($current->body['table'], $beforeBooking['table']);
        $this->assertEqual($current->body, $beforeBooking);

        $slotQuery->execute([$reservationId]);
        $afterSlots = $slotQuery->fetchAll();
        $this->assertEqual($afterSlots, $beforeSlots);
        $this->assertEqual($this->post(null, BookingService::uuid4())->status, 409);
    }

    public function test_cancel_releases_capacity_and_keeps_history(): void
    {
        $loc = $this->post()->headers['Location'];
        for ($i = 0; $i < 2; $i++) {
            $del = $this->call('DELETE', $loc, null, [], ['authorization' => 'Bearer ' . $this->guestKey]);
            $this->assertEqual($del->body['status'], 'cancelled');
        }
        $this->assertEqual($this->post()->body['status'], 'cancelled');
        $moveCancelled = $this->call('PUT', $loc . '/visit', $this->visit, [], ['authorization' => 'Bearer ' . $this->guestKey]);
        $this->assertEqual($moveCancelled->status, 409);
        $this->assertEqual($this->post(null, BookingService::uuid4())->status, 201);

        $book = $this->call('GET', '/api/admin/reservations', null, ['day' => '2026-11-25'], ['x-admin-key' => $this->staffKey])->body;
        $statuses = array_map(static fn (array $r): string => $r['status'], $book);
        sort($statuses);
        $this->assertEqual($statuses, ['cancelled', 'confirmed']);
    }

    public function test_other_guest_cannot_read_change_or_cancel(): void
    {
        $loc = $this->post()->headers['Location'];
        $other = ['authorization' => 'Bearer ' . BookingService::uuid4()];
        $this->assertEqual($this->call('GET', $loc, null, [], $other)->status, 404);
        $this->assertEqual($this->call('PUT', $loc . '/visit', $this->visit, [], $other)->status, 404);
        $this->assertEqual($this->call('DELETE', $loc, null, [], $other)->status, 404);
        $this->assertEqual($this->call('GET', $loc)->status, 401);
    }

    public function test_service_day_boundaries(): void
    {
        $cases = [
            ['11:45', 30, 422],
            ['12:00', 30, 201],
            ['22:30', 30, 201],
            ['22:45', 30, 422],
            ['19:10', 60, 422],
            ['18:00', 35, 422],
        ];
        foreach ($cases as [$time, $duration, $expected]) {
            $res = $this->post([
                ...$this->payload,
                'start_at' => "2026-11-25T{$time}:00+03:00",
                'duration_minutes' => $duration,
            ], BookingService::uuid4());
            $this->assertEqual($res->status, $expected, "boundary {$time} ({$duration}m)");
        }
    }

    public function test_horizon_and_past(): void
    {
        $cases = [[0, 10, 422], [0, 12, 201], [30, 14, 201], [31, 14, 422]];
        foreach ($cases as [$days, $hour, $expected]) {
            $start = $this->clock->now()->modify("+{$days} days")->setTime($hour, 0, 0);
            $res = $this->post([...$this->payload, 'start_at' => $start->format('Y-m-d\TH:i:sP')], BookingService::uuid4());
            $this->assertEqual($res->status, $expected, "horizon +{$days}d {$hour}:00");
        }
    }

    public function test_invalid_input_and_clock_offset(): void
    {
        $patches = [
            ['guest_name' => ' '],
            ['phone' => 'abc'],
            ['party_size' => 9],
            ['duration_minutes' => true],
            ['start_at' => '2026-11-25T19:00:00'],
            ['start_at' => 1795636800],
            ['unknown' => 1],
        ];
        foreach ($patches as $idx => $patch) {
            $res = $this->post([...$this->payload, ...$patch]);
            $this->assertEqual($res->status, 422, "invalid patch #{$idx}");
        }
    }

    public function test_started_visit_immutable_but_post_can_be_replayed(): void
    {
        $loc = $this->post()->headers['Location'];
        $this->clock->current = $this->clock->current->modify('+2 days');
        $this->assertEqual($this->call('DELETE', $loc, null, [], ['authorization' => 'Bearer ' . $this->guestKey])->status, 409);
        $this->assertEqual($this->call('PUT', $loc . '/visit', $this->visit, [], ['authorization' => 'Bearer ' . $this->guestKey])->status, 409);
        $this->assertEqual($this->post()->status, 200);
    }

    public function test_staff_journal_and_extra_table(): void
    {
        $url = '/api/admin/reservations';
        $this->assertEqual($this->call('GET', $url, null, ['day' => '2026-11-25'], ['authorization' => 'Bearer ' . $this->guestKey])->status, 403);
        $this->post();
        $data = ['label' => 'W01', 'capacity' => 8];
        $this->assertEqual($this->call('POST', '/api/admin/tables', $data, [], ['x-admin-key' => $this->staffKey])->status, 201);
        $this->assertEqual($this->call('POST', '/api/admin/tables', ['label' => 'w01', 'capacity' => 8], [], ['x-admin-key' => $this->staffKey])->status, 409);
        $this->assertEqual($this->post(null, BookingService::uuid4())->body['table']['label'], 'W01');
        $this->assertEqual($this->call('GET', $url, null, ['day' => '2026-11-26'], ['x-admin-key' => $this->staffKey])->body, []);
    }

    public function test_restart_preserves_bookings_and_does_not_duplicate_tables(): void
    {
        $loc = $this->post()->headers['Location'];
        $another = AppFactory::create($this->dbPath, $this->staffKey, $this->clock);
        $this->assertEqual($this->call('GET', $loc, null, [], ['authorization' => 'Bearer ' . $this->guestKey], $another)->status, 200);
        $avail = $this->call('GET', '/api/availability', null, [
            'start_at' => $this->visit['start_at'],
            'duration_minutes' => '90',
            'party_size' => '8',
        ], [], $another)->body;
        $this->assertEqual($avail, []);

        $pdo = (new SQLiteStore($this->dbPath))->connect();
        $count = (int) $pdo->query('SELECT count(*) FROM dining_tables')->fetchColumn();
        $this->assertEqual($count, 6);
    }

    public function test_database_key_prevents_duplicate_slot_and_rolls_back(): void
    {
        $loc = $this->post()->headers['Location'];
        $store = new SQLiteStore($this->dbPath);
        $threw = false;
        try {
            $store->transaction(true, static function (SQLiteSession $session): void {
                $pdo = $session->pdo();
                $row = $pdo->query('SELECT table_id, slot_start, reservation_id FROM occupied_slots LIMIT 1')->fetch(\PDO::FETCH_NUM);
                $pdo->exec("UPDATE reservations SET guest_name = 'rollback check'");
                $stmt = $pdo->prepare('INSERT INTO occupied_slots VALUES (?, ?, ?)');
                $stmt->execute($row);
            });
        } catch (\PDOException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Duplicate slot insert must fail with PDOException');
        $res = $this->call('GET', $loc, null, [], ['authorization' => 'Bearer ' . $this->guestKey]);
        $this->assertEqual($res->body['guest_name'], 'Гость');
    }

    public function test_lock_timeout_is_distinct_from_sold_out(): void
    {
        $store1 = new SQLiteStore($this->dbPath);
        $store2 = new SQLiteStore($this->dbPath, 10);
        $threwBusyTx = false;
        $threwBusyInit = false;
        $busyResponse = null;

        $store1->transaction(true, function () use ($store2, &$threwBusyTx, &$threwBusyInit, &$busyResponse): void {
            try {
                $store2->transaction(true, static function (): void {});
            } catch (StoreBusy) {
                $threwBusyTx = true;
            }
            try {
                $store2->initialize();
            } catch (StoreBusy) {
                $threwBusyInit = true;
            }
            $freshApp = AppFactory::create($this->dbPath, $this->staffKey, $this->clock, 10);
            $busyResponse = $this->call(
                'POST',
                '/api/reservations',
                $this->payload,
                [],
                ['authorization' => 'Bearer ' . $this->guestKey],
                $freshApp,
            );
        });

        $this->assertTrue($threwBusyTx, 'Second writer must receive StoreBusy when lock times out');
        $this->assertTrue($threwBusyInit, 'SQLiteStore::initialize must convert lock timeout into StoreBusy');
        $this->assertTrue($busyResponse instanceof HttpResponse, 'Controller must return 503 response on lock timeout');
        $this->assertEqual($busyResponse->status, 503);
        $this->assertEqual($busyResponse->headers['Retry-After'] ?? '', '1');
        $this->assertEqual($busyResponse->headers['Cache-Control'] ?? '', 'no-store');

        // Also verify lock timeout during cold-start schema initialization on a brand-new database.
        $coldPath = dirname($this->dbPath) . DIRECTORY_SEPARATOR . 'cold-locked.sqlite3';
        $locker = (new SQLiteStore($coldPath, 10))->connect();
        $locker->exec('BEGIN EXCLUSIVE');
        try {
            $coldApp = AppFactory::create($coldPath, $this->staffKey, $this->clock, 10);
            $coldRes = $this->call(
                'GET',
                '/api/availability',
                null,
                [
                    'start_at' => $this->visit['start_at'],
                    'duration_minutes' => '90',
                    'party_size' => '8',
                ],
                [],
                $coldApp,
            );
            $this->assertEqual($coldRes->status, 503);
            $this->assertEqual($coldRes->headers['Retry-After'] ?? '', '1');
            $this->assertEqual($coldRes->headers['Cache-Control'] ?? '', 'no-store');
        } finally {
            $locker->exec('ROLLBACK');
            $locker = null;
        }
    }

    public function test_health_and_cache_control_headers(): void
    {
        $health = $this->call('GET', '/health');
        $this->assertEqual($health->status, 200);
        $this->assertEqual($health->body, ['status' => 'ok']);
        $this->assertEqual($health->headers['Cache-Control'] ?? '', 'no-store');
        $avail = $this->call('GET', '/api/availability', null, [
            'start_at' => $this->visit['start_at'],
            'duration_minutes' => '90',
            'party_size' => '8',
        ]);
        $this->assertEqual($avail->headers['Cache-Control'] ?? '', 'no-store');
    }
}

exit((new TestRunner())->run());
