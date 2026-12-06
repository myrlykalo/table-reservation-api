<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Application\BookingService;
use App\Domain\Clock;
use App\Infrastructure\SQLiteStore;

final class AppFactory
{
    public static function create(
        ?string $dbPath = null,
        ?string $adminKey = null,
        ?Clock $clock = null,
        int $timeoutMs = 5000,
    ): ApiController {
        $resolvedPath = $dbPath;
        if ($resolvedPath === null || $resolvedPath === '') {
            $envDb = getenv('BOOKING_DB');
            $resolvedPath = ($envDb !== false && $envDb !== '')
                ? $envDb
                : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.data' . DIRECTORY_SEPARATOR . 'restaurant.sqlite3';
        }

        $resolvedAdmin = $adminKey;
        if ($resolvedAdmin === null) {
            $envAdmin = getenv('BOOKING_ADMIN_KEY');
            $resolvedAdmin = ($envAdmin !== false && $envAdmin !== '') ? $envAdmin : null;
        }

        $store = new SQLiteStore($resolvedPath, $timeoutMs);
        $store->initialize();
        $service = new BookingService($store, $clock);

        return new ApiController($service, $resolvedAdmin);
    }
}
