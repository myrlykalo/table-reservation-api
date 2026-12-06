<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Reservation;
use App\Domain\Table;
use App\Domain\Visit;

interface BookingSession
{
    /**
     * @return list<Table>
     */
    public function available(Visit $visit, ?string $excludingReservationId = null): array;

    /**
     * @return array{0: Reservation, 1: string}|null
     */
    public function byKey(string $ownerDigest): ?array;

    public function insert(Reservation $item, string $ownerDigest, string $requestDigest): void;

    public function place(Reservation $item, Visit $visit): void;

    public function cancel(string $reservationId): void;

    /**
     * @return list<Reservation>
     */
    public function onDay(int $startTs, int $endTs): array;

    /**
     * @return list<Table>
     */
    public function allTables(): array;

    public function addTable(string $label, int $capacity): Table;
}
