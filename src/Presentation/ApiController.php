<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Application\BookingService;
use App\Domain\Conflict;
use App\Domain\InvalidVisit;
use App\Domain\MissingReservation;
use App\Domain\Reservation;
use App\Domain\StoreBusy;
use App\Domain\Table;
use App\Domain\Visit;

final class ApiController
{
    public function __construct(
        private readonly BookingService $service,
        private readonly ?string $adminKey = null,
    ) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        $response = $this->dispatch($request);
        $normalizedPath = rtrim($request->path, '/') ?: '/';
        if ($normalizedPath === '/health' || str_starts_with($normalizedPath, '/api/')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }
        return $response;
    }

    private function dispatch(HttpRequest $request): HttpResponse
    {
        try {
            $method = $request->method;
            $path = rtrim($request->path, '/') ?: '/';

            if ($method === 'GET' && $path === '/health') {
                return HttpResponse::json(200, ['status' => 'ok']);
            }

            if ($method === 'GET' && $path === '/api/availability') {
                $visit = new Visit(
                    Validator::parseTimestamp($request->query['start_at'] ?? null),
                    Validator::queryInt($request->query['duration_minutes'] ?? null, 'duration_minutes'),
                    Validator::queryInt($request->query['party_size'] ?? null, 'party_size'),
                );
                $tables = $this->service->availability($visit);
                return HttpResponse::json(200, array_map(static fn (Table $t): array => $t->toArray(), $tables));
            }

            if ($method === 'POST' && $path === '/api/reservations') {
                $key = $this->requireGuestKey($request);
                $input = Validator::parseBookingInput(Validator::decodeJsonObject($request->rawBody));
                [$item, $created] = $this->service->create($key, $input['visit'], $input['guest_name'], $input['phone']);
                return HttpResponse::json(
                    $created ? 201 : 200,
                    $item->toArray(),
                    ['Location' => '/api/reservations/' . $item->id],
                );
            }

            if (preg_match('#^/api/reservations/([^/]+)$#', $path, $m)) {
                $reservationId = $m[1];
                if (!Validator::isUuid($reservationId)) {
                    throw new InvalidVisit('Идентификатор брони должен быть в формате UUID.');
                }
                if ($method === 'GET') {
                    $key = $this->requireGuestKey($request);
                    return HttpResponse::json(200, $this->service->find($reservationId, $key)->toArray());
                }
                if ($method === 'DELETE') {
                    $key = $this->requireGuestKey($request);
                    return HttpResponse::json(200, $this->service->cancel($reservationId, $key)->toArray());
                }
                return HttpResponse::json(405, ['detail' => 'Метод не поддерживается.']);
            }

            if (preg_match('#^/api/reservations/([^/]+)/visit$#', $path, $m)) {
                if ($method !== 'PUT') {
                    return HttpResponse::json(405, ['detail' => 'Метод не поддерживается.']);
                }
                $reservationId = $m[1];
                if (!Validator::isUuid($reservationId)) {
                    throw new InvalidVisit('Идентификатор брони должен быть в формате UUID.');
                }
                $key = $this->requireGuestKey($request);
                $visit = Validator::parseVisitFromJson(Validator::decodeJsonObject($request->rawBody));
                return HttpResponse::json(200, $this->service->reschedule($reservationId, $key, $visit)->toArray());
            }

            if ($method === 'GET' && $path === '/api/admin/reservations') {
                $denied = $this->checkStaff($request);
                if ($denied !== null) {
                    return $denied;
                }
                $day = $request->query['day'] ?? '';
                if ($day === '') {
                    throw new InvalidVisit('Укажите параметр day в формате YYYY-MM-DD.');
                }
                $items = $this->service->dailyBook($day);
                return HttpResponse::json(200, array_map(static fn (Reservation $r): array => $r->toArray(), $items));
            }

            if ($path === '/api/admin/tables') {
                $denied = $this->checkStaff($request);
                if ($denied !== null) {
                    return $denied;
                }
                if ($method === 'GET') {
                    $tables = $this->service->listTables();
                    return HttpResponse::json(200, array_map(static fn (Table $t): array => $t->toArray(), $tables));
                }
                if ($method === 'POST') {
                    $data = Validator::parseNewTable(Validator::decodeJsonObject($request->rawBody));
                    $table = $this->service->addTable($data['label'], $data['capacity']);
                    return HttpResponse::json(201, $table->toArray());
                }
                return HttpResponse::json(405, ['detail' => 'Метод не поддерживается.']);
            }

            return HttpResponse::json(404, ['detail' => 'Маршрут не найден.']);
        } catch (UnauthorizedException $exc) {
            return HttpResponse::json(401, ['detail' => $exc->getMessage()], ['WWW-Authenticate' => 'Bearer']);
        } catch (InvalidVisit $exc) {
            return HttpResponse::json(422, ['detail' => $exc->getMessage()]);
        } catch (Conflict $exc) {
            return HttpResponse::json(409, ['detail' => $exc->getMessage()]);
        } catch (MissingReservation $exc) {
            return HttpResponse::json(404, ['detail' => $exc->getMessage()]);
        } catch (StoreBusy $exc) {
            return HttpResponse::json(503, ['detail' => $exc->getMessage()], ['Retry-After' => '1']);
        }
    }

    private function requireGuestKey(HttpRequest $request): string
    {
        $key = Validator::parseGuestKey($request->header('authorization'));
        if ($key === null) {
            throw new UnauthorizedException('Нужен гостевой ключ в формате UUIDv4.');
        }
        return $key;
    }

    private function checkStaff(HttpRequest $request): ?HttpResponse
    {
        if ($this->adminKey === null || $this->adminKey === '') {
            return HttpResponse::json(503, ['detail' => 'Администратор не настроил служебный ключ.']);
        }
        $provided = $request->header('x-admin-key');
        if ($provided === null || !hash_equals($this->adminKey, $provided)) {
            return HttpResponse::json(403, ['detail' => 'Требуется действующий ключ сотрудника.']);
        }
        return null;
    }
}
