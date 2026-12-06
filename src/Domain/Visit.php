<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class Visit
{
    public const int STEP_MINUTES = 15;
    public const int OPEN_HOUR = 12;
    public const int CLOSE_HOUR = 23;
    public const int HORIZON_DAYS = 30;
    public const int MIN_PARTY_SIZE = 1;
    public const int MAX_PARTY_SIZE = 8;
    public const int MIN_DURATION_MINUTES = 30;
    public const int MAX_DURATION_MINUTES = 180;

    public \DateTimeImmutable $startAt;

    public function __construct(
        \DateTimeImmutable $startAt,
        public int $durationMinutes,
        public int $partySize,
    ) {
        if ($partySize < self::MIN_PARTY_SIZE || $partySize > self::MAX_PARTY_SIZE) {
            throw new InvalidVisit('За один столик можно посадить от 1 до 8 гостей.');
        }
        if (
            $durationMinutes < self::MIN_DURATION_MINUTES
            || $durationMinutes > self::MAX_DURATION_MINUTES
            || $durationMinutes % self::STEP_MINUTES !== 0
        ) {
            throw new InvalidVisit('Длительность от 30 до 180 минут с шагом 15 минут.');
        }

        $local = $startAt->setTimezone(self::moscowTimeZone());
        $second = (int) $local->format('s');
        $micro = (int) $local->format('u');
        $minute = (int) $local->format('i');
        $hour = (int) $local->format('G');

        if ($second !== 0 || $micro !== 0 || $minute % self::STEP_MINUTES !== 0) {
            throw new InvalidVisit('Время начала должно совпадать с четвертью часа.');
        }

        $minuteOfDay = $hour * 60 + $minute;
        if ($minuteOfDay < self::OPEN_HOUR * 60 || $minuteOfDay + $durationMinutes > self::CLOSE_HOUR * 60) {
            throw new InvalidVisit('Визит должен целиком входить в часы работы 12:00–23:00 МСК.');
        }

        $this->startAt = $local;
    }

    public static function moscowTimeZone(): \DateTimeZone
    {
        return new \DateTimeZone('+03:00');
    }

    public function bookableAt(\DateTimeImmutable $now): void
    {
        if ($this->startAt->getTimestamp() <= $now->getTimestamp()) {
            throw new InvalidVisit('Начало визита уже прошло.');
        }

        $tz = self::moscowTimeZone();
        $utc = new \DateTimeZone('UTC');
        $visitDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->startAt->setTimezone($tz)->format('Y-m-d'), $utc);
        $nowDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $now->setTimezone($tz)->format('Y-m-d'), $utc);

        if ($visitDate === false || $nowDate === false) {
            throw new InvalidVisit('Дата за пределами рабочего календаря.');
        }

        $diffDays = (int) (($visitDate->getTimestamp() - $nowDate->getTimestamp()) / 86400);
        if ($diffDays > self::HORIZON_DAYS) {
            throw new InvalidVisit('Доступны даты на 30 дней вперёд включительно.');
        }
    }

    public function start(): int
    {
        return $this->startAt->getTimestamp();
    }

    public function end(): int
    {
        return $this->start() + $this->durationMinutes * 60;
    }

    public function endAt(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $this->end()))->setTimezone(self::moscowTimeZone());
    }

    /**
     * @return list<int>
     */
    public function slots(): array
    {
        $stepSeconds = self::STEP_MINUTES * 60;
        $slots = [];
        for ($ts = $this->start(); $ts < $this->end(); $ts += $stepSeconds) {
            $slots[] = $ts;
        }
        return $slots;
    }
}
