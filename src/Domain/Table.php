<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class Table
{
    public function __construct(
        public int $id,
        public string $label,
        public int $capacity,
    ) {}

    /**
     * @return array{id: int, label: string, capacity: int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'capacity' => $this->capacity,
        ];
    }
}
