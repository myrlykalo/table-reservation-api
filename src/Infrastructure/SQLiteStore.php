<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\BookingStore;
use App\Domain\StoreBusy;

final class SQLiteStore implements BookingStore
{
    private bool $initialized = false;

    public function __construct(
        private readonly string $path,
        private readonly int $timeoutMs = 5000,
    ) {}

    public function path(): string
    {
        return $this->path;
    }

    public function connect(): \PDO
    {
        $pdo = new \PDO('sqlite:' . $this->path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . $this->timeoutMs);
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }

    public function initialize(): void
    {
        $dir = dirname($this->path);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $schema = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'schema.sql');
        if ($schema === false) {
            throw new \RuntimeException('Не удалось прочитать schema.sql.');
        }

        $deadline = microtime(true) + ($this->timeoutMs / 1000.0);
        while (true) {
            $pdo = null;
            try {
                $pdo = $this->connect();
                $mode = strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
                if ($mode !== 'wal') {
                    $pdo->exec('PRAGMA journal_mode = WAL');
                }
                $pdo->exec($schema);
                $this->initialized = true;
                return;
            } catch (\PDOException $exc) {
                if ($pdo instanceof \PDO) {
                    $this->safeRollback($pdo);
                }
                $pdo = null;
                if ($this->isBusy($exc)) {
                    if (microtime(true) < $deadline) {
                        usleep(20000);
                        continue;
                    }
                    throw new StoreBusy('Хранилище занято. Повторите запрос через секунду.', 0, $exc);
                }
                throw $exc;
            } finally {
                $pdo = null;
            }
        }
    }

    private function ensureInitialized(): void
    {
        if ($this->initialized) {
            return;
        }

        $dir = dirname($this->path);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $deadline = microtime(true) + ($this->timeoutMs / 1000.0);
        while (true) {
            $pdo = null;
            try {
                $pdo = $this->connect();
                $exists = $pdo->query(
                    "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'occupied_slots' LIMIT 1"
                )->fetchColumn();
                if ($exists !== false) {
                    $this->initialized = true;
                    return;
                }
                break;
            } catch (\PDOException $exc) {
                $pdo = null;
                if ($this->isBusy($exc)) {
                    if (microtime(true) < $deadline) {
                        usleep(20000);
                        continue;
                    }
                    throw new StoreBusy('Хранилище занято. Повторите запрос через секунду.', 0, $exc);
                }
                throw $exc;
            } finally {
                $pdo = null;
            }
        }

        $this->initialize();
    }

    public function transaction(bool $write, callable $callback): mixed
    {
        $this->ensureInitialized();
        $pdo = $this->connect();
        $started = false;
        try {
            $pdo->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
            $started = true;
            $result = $callback(new SQLiteSession($pdo));
            $pdo->exec('COMMIT');
            return $result;
        } catch (\PDOException $exc) {
            if ($started) {
                $this->safeRollback($pdo);
            }
            if ($this->isBusy($exc)) {
                throw new StoreBusy('Хранилище занято. Повторите запрос через секунду.', 0, $exc);
            }
            throw $exc;
        } catch (\Throwable $exc) {
            if ($started) {
                $this->safeRollback($pdo);
            }
            throw $exc;
        } finally {
            $pdo = null;
        }
    }

    private function safeRollback(\PDO $pdo): void
    {
        try {
            $pdo->exec('ROLLBACK');
        } catch (\Throwable) {
            // SQLite may have already rolled back the transaction on error.
        }
    }

    private function isBusy(\PDOException $exc): bool
    {
        $driverCode = isset($exc->errorInfo[1]) ? (int) $exc->errorInfo[1] : 0;
        if ($driverCode === 5 || $driverCode === 6) {
            return true;
        }
        $msg = strtolower($exc->getMessage());
        return str_contains($msg, 'database is locked') || str_contains($msg, 'database table is locked');
    }
}
