<?php

declare(strict_types=1);

namespace App\Application;

interface BookingStore
{
    public function initialize(): void;

    /**
     * @template T
     * @param callable(BookingSession): T $callback
     * @return T
     */
    public function transaction(bool $write, callable $callback): mixed;
}
