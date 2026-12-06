<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\BookingSession;
use App\Domain\Conflict;
use App\Domain\Reservation;
use App\Domain\Table;
use App\Domain\Visit;

final class SQLiteSession implements BookingSession
{
    private const string BOOKING_SELECT = '
        SELECT r.*, t.label, t.capacity
        FROM reservations AS r
        JOIN dining_tables AS t ON t.id = r.table_id
    ';

    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /**
     * @return list<Table>
     */
    public function available(Visit $visit, ?string $excludingReservationId = null): array
    {
        $stmt = $this->pdo->prepare('
            SELECT t.id, t.label, t.capacity
            FROM dining_tables AS t
            WHERE t.capacity >= :party_size AND NOT EXISTS (
                SELECT 1 FROM occupied_slots AS s
                WHERE s.table_id = t.id
                  AND s.slot_start >= :start_ts AND s.slot_start < :end_ts
                  AND (:excl1 IS NULL OR s.reservation_id <> :excl2)
            )
            ORDER BY t.capacity, t.id
        ');
        $stmt->bindValue(':party_size', $visit->partySize, \PDO::PARAM_INT);
        $stmt->bindValue(':start_ts', $visit->start(), \PDO::PARAM_INT);
        $stmt->bindValue(':end_ts', $visit->end(), \PDO::PARAM_INT);
        $exclType = $excludingReservationId === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR;
        $stmt->bindValue(':excl1', $excludingReservationId, $exclType);
        $stmt->bindValue(':excl2', $excludingReservationId, $exclType);
        $stmt->execute();

        $tables = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $tables[] = new Table((int) $row['id'], (string) $row['label'], (int) $row['capacity']);
        }
        return $tables;
    }

    /**
     * @return array{0: Reservation, 1: string}|null
     */
    public function byKey(string $ownerDigest): ?array
    {
        $stmt = $this->pdo->prepare(self::BOOKING_SELECT . ' WHERE r.owner_digest = :digest');
        $stmt->execute([':digest' => $ownerDigest]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [$this->toBooking($row), (string) $row['request_digest']];
    }

    public function insert(Reservation $item, string $ownerDigest, string $requestDigest): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO reservations
                (id, table_id, start_at, end_at, party_size, guest_name, phone, status, owner_digest, request_digest)
            VALUES (:id, :table_id, :start_at, :end_at, :party_size, :guest_name, :phone, :status, :owner, :req)
        ');
        $stmt->execute([
            ':id' => $item->id,
            ':table_id' => $item->table->id,
            ':start_at' => $item->startAt->getTimestamp(),
            ':end_at' => $item->endAt->getTimestamp(),
            ':party_size' => $item->partySize,
            ':guest_name' => $item->guestName,
            ':phone' => $item->phone,
            ':status' => $item->status,
            ':owner' => $ownerDigest,
            ':req' => $requestDigest,
        ]);
    }

    public function place(Reservation $item, Visit $visit): void
    {
        $del = $this->pdo->prepare('DELETE FROM occupied_slots WHERE reservation_id = :id');
        $del->execute([':id' => $item->id]);

        $upd = $this->pdo->prepare('
            UPDATE reservations
            SET table_id = :table_id, start_at = :start_at, end_at = :end_at, party_size = :party_size
            WHERE id = :id
        ');
        $upd->execute([
            ':table_id' => $item->table->id,
            ':start_at' => $visit->start(),
            ':end_at' => $visit->end(),
            ':party_size' => $visit->partySize,
            ':id' => $item->id,
        ]);

        $ins = $this->pdo->prepare('
            INSERT INTO occupied_slots(table_id, slot_start, reservation_id)
            VALUES (:table_id, :slot_start, :reservation_id)
        ');
        foreach ($visit->slots() as $slotStart) {
            $ins->execute([
                ':table_id' => $item->table->id,
                ':slot_start' => $slotStart,
                ':reservation_id' => $item->id,
            ]);
        }
    }

    public function cancel(string $reservationId): void
    {
        $del = $this->pdo->prepare('DELETE FROM occupied_slots WHERE reservation_id = :id');
        $del->execute([':id' => $reservationId]);

        $upd = $this->pdo->prepare("UPDATE reservations SET status = 'cancelled' WHERE id = :id");
        $upd->execute([':id' => $reservationId]);
    }

    /**
     * @return list<Reservation>
     */
    public function onDay(int $startTs, int $endTs): array
    {
        $stmt = $this->pdo->prepare(self::BOOKING_SELECT . '
            WHERE r.start_at >= :start_ts AND r.start_at < :end_ts
            ORDER BY r.start_at, r.table_id, r.id
        ');
        $stmt->execute([':start_ts' => $startTs, ':end_ts' => $endTs]);
        $items = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $items[] = $this->toBooking($row);
        }
        return $items;
    }

    /**
     * @return list<Table>
     */
    public function allTables(): array
    {
        $stmt = $this->pdo->query('SELECT id, label, capacity FROM dining_tables ORDER BY capacity, id');
        $tables = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $tables[] = new Table((int) $row['id'], (string) $row['label'], (int) $row['capacity']);
        }
        return $tables;
    }

    public function addTable(string $label, int $capacity): Table
    {
        try {
            $stmt = $this->pdo->prepare('INSERT INTO dining_tables(label, capacity) VALUES (:label, :capacity)');
            $stmt->execute([':label' => $label, ':capacity' => $capacity]);
        } catch (\PDOException $exc) {
            if ($exc->getCode() === '23000' && str_contains($exc->getMessage(), 'UNIQUE')) {
                throw new Conflict('Столик с таким обозначением уже есть.', 0, $exc);
            }
            throw $exc;
        }
        return new Table((int) $this->pdo->lastInsertId(), $label, $capacity);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toBooking(array $row): Reservation
    {
        $tz = Visit::moscowTimeZone();
        return new Reservation(
            (string) $row['id'],
            new Table((int) $row['table_id'], (string) $row['label'], (int) $row['capacity']),
            (new \DateTimeImmutable('@' . (int) $row['start_at']))->setTimezone($tz),
            (new \DateTimeImmutable('@' . (int) $row['end_at']))->setTimezone($tz),
            (int) $row['party_size'],
            (string) $row['guest_name'],
            $row['phone'] !== null ? (string) $row['phone'] : null,
            (string) $row['status'],
        );
    }
}
