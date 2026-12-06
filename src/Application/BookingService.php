<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Clock;
use App\Domain\Conflict;
use App\Domain\MissingReservation;
use App\Domain\Reservation;
use App\Domain\SystemClock;
use App\Domain\Table;
use App\Domain\Visit;

final class BookingService
{
    private readonly Clock $clock;

    public function __construct(
        private readonly BookingStore $store,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public static function keyDigest(string $key): string
    {
        return hash('sha256', strtolower($key));
    }

    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @return list<Table>
     */
    public function availability(Visit $visit): array
    {
        $visit->bookableAt($this->clock->now());
        return $this->store->transaction(false, static fn (BookingSession $s): array => $s->available($visit));
    }

    /**
     * @return array{0: Reservation, 1: bool}
     */
    public function create(string $key, Visit $visit, string $guestName, ?string $phone): array
    {
        $owner = self::keyDigest($key);
        $payload = json_encode(
            [$visit->start(), $visit->durationMinutes, $visit->partySize, $guestName, $phone],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $fingerprint = hash('sha256', $payload);

        return $this->store->transaction(true, function (BookingSession $session) use (
            $owner,
            $fingerprint,
            $visit,
            $guestName,
            $phone
        ): array {
            $existing = $session->byKey($owner);
            if ($existing !== null) {
                [$item, $original] = $existing;
                if ($original !== $fingerprint) {
                    throw new Conflict('Этот ключ уже использован для другой заявки.');
                }
                return [$item, false];
            }

            $visit->bookableAt($this->clock->now());
            $table = $this->choose($session, $visit);
            $item = new Reservation(
                self::uuid4(),
                $table,
                $visit->startAt,
                $visit->endAt(),
                $visit->partySize,
                $guestName,
                $phone,
                'confirmed',
            );
            $session->insert($item, $owner, $fingerprint);
            $session->place($item, $visit);
            return [$item, true];
        });
    }

    public function find(string $reservationId, string $key): Reservation
    {
        return $this->store->transaction(
            false,
            fn (BookingSession $session): Reservation => $this->owned($session, $reservationId, $key),
        );
    }

    public function reschedule(string $reservationId, string $key, Visit $visit): Reservation
    {
        return $this->store->transaction(true, function (BookingSession $session) use ($reservationId, $key, $visit): Reservation {
            $item = $this->owned($session, $reservationId, $key);
            $now = $this->clock->now();
            if ($item->status !== 'confirmed' || $item->startAt->getTimestamp() <= $now->getTimestamp()) {
                throw new Conflict('Перенос возможен только до начала подтверждённого визита.');
            }

            $visit->bookableAt($now);
            if (
                $item->startAt->getTimestamp() === $visit->start()
                && $item->endAt->getTimestamp() === $visit->end()
                && $item->partySize === $visit->partySize
            ) {
                return $item;
            }

            $table = $this->choose($session, $visit, $item->id);
            $updated = $item->withVisit($table, $visit->startAt, $visit->endAt(), $visit->partySize);
            $session->place($updated, $visit);
            return $updated;
        });
    }

    public function cancel(string $reservationId, string $key): Reservation
    {
        return $this->store->transaction(true, function (BookingSession $session) use ($reservationId, $key): Reservation {
            $item = $this->owned($session, $reservationId, $key);
            if ($item->status === 'cancelled') {
                return $item;
            }
            if ($item->startAt->getTimestamp() <= $this->clock->now()->getTimestamp()) {
                throw new Conflict('Начавшийся визит нельзя отменить.');
            }
            $session->cancel($item->id);
            return $item->withStatus('cancelled');
        });
    }

    /**
     * @return list<Reservation>
     */
    public function dailyBook(string $dayYmd): array
    {
        $dayStart = \DateTimeImmutable::createFromFormat('!Y-m-d', $dayYmd, Visit::moscowTimeZone());
        if ($dayStart === false || $dayStart->format('Y-m-d') !== $dayYmd) {
            throw new \App\Domain\InvalidVisit('Дата должна быть в формате YYYY-MM-DD.');
        }
        $start = $dayStart->getTimestamp();
        return $this->store->transaction(false, static fn (BookingSession $s): array => $s->onDay($start, $start + 86400));
    }

    /**
     * @return list<Table>
     */
    public function listTables(): array
    {
        return $this->store->transaction(false, static fn (BookingSession $s): array => $s->allTables());
    }

    public function addTable(string $label, int $capacity): Table
    {
        return $this->store->transaction(true, static fn (BookingSession $s): Table => $s->addTable($label, $capacity));
    }

    private function choose(BookingSession $session, Visit $visit, ?string $excluding = null): Table
    {
        $candidates = $session->available($visit, $excluding);
        if ($candidates === []) {
            throw new Conflict('На это время нет свободного столика подходящей вместимости.');
        }
        return $candidates[0];
    }

    private function owned(BookingSession $session, string $reservationId, string $key): Reservation
    {
        $found = $session->byKey(self::keyDigest($key));
        if ($found === null || strtolower($found[0]->id) !== strtolower($reservationId)) {
            throw new MissingReservation('Бронь не найдена.');
        }
        return $found[0];
    }
}
