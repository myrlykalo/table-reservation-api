<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class Reservation
{
    public function __construct(
        public string $id,
        public Table $table,
        public \DateTimeImmutable $startAt,
        public \DateTimeImmutable $endAt,
        public int $partySize,
        public string $guestName,
        public ?string $phone,
        public string $status,
    ) {}

    public function withVisit(Table $table, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, int $partySize): self
    {
        return new self(
            $this->id,
            $table,
            $startAt,
            $endAt,
            $partySize,
            $this->guestName,
            $this->phone,
            $this->status,
        );
    }

    public function withStatus(string $status): self
    {
        return new self(
            $this->id,
            $this->table,
            $this->startAt,
            $this->endAt,
            $this->partySize,
            $this->guestName,
            $this->phone,
            $status,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $tz = Visit::moscowTimeZone();
        return [
            'id' => $this->id,
            'table' => $this->table->toArray(),
            'start_at' => $this->startAt->setTimezone($tz)->format('Y-m-d\TH:i:sP'),
            'end_at' => $this->endAt->setTimezone($tz)->format('Y-m-d\TH:i:sP'),
            'party_size' => $this->partySize,
            'guest_name' => $this->guestName,
            'phone' => $this->phone,
            'status' => $this->status,
        ];
    }
}
