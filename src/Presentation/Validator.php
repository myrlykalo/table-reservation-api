<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\InvalidVisit;
use App\Domain\Visit;

final class Validator
{
    private const string TIMESTAMP_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-5][0-9])$/';
    private const string UUID4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    private const string UUID_ANY_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const string PHONE_PATTERN = '/^\+[1-9][0-9]{7,14}$/';
    private const string LABEL_PATTERN = '/^[A-Za-z0-9-]{1,12}$/';

    /**
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(string $raw): array
    {
        if (trim($raw) === '') {
            throw new InvalidVisit('Ожидается тело запроса в формате JSON.');
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidVisit('Некорректный формат JSON.');
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidVisit('Ожидается JSON-объект.');
        }
        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    public static function rejectUnknownFields(array $data, array $allowed): void
    {
        $unknown = array_diff(array_keys($data), $allowed);
        if ($unknown !== []) {
            throw new InvalidVisit('Недопустимые поля запроса: ' . implode(', ', $unknown) . '.');
        }
    }

    public static function parseTimestamp(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new InvalidVisit('Ожидается дата и время с секундами и часовым смещением.');
        }
        $trimmed = trim($value);
        if (!preg_match(self::TIMESTAMP_PATTERN, $trimmed)) {
            throw new InvalidVisit('Ожидается дата и время с секундами и часовым смещением.');
        }
        $dt = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $trimmed);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidVisit('Дата за пределами рабочего календаря.');
        }
        return $dt;
    }

    public static function strictInt(mixed $value, string $field): int
    {
        if (!is_int($value)) {
            throw new InvalidVisit("Поле {$field} должно быть целым числом.");
        }
        return $value;
    }

    public static function queryInt(?string $value, string $field): int
    {
        if ($value === null || !preg_match('/^-?[0-9]+$/', trim($value))) {
            throw new InvalidVisit("Параметр {$field} должен быть целым числом.");
        }
        return (int) trim($value);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function parseVisitFromJson(array $data): Visit
    {
        self::rejectUnknownFields($data, ['start_at', 'duration_minutes', 'party_size']);
        foreach (['start_at', 'duration_minutes', 'party_size'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new InvalidVisit("Отсутствует обязательное поле {$field}.");
            }
        }
        return new Visit(
            self::parseTimestamp($data['start_at']),
            self::strictInt($data['duration_minutes'], 'duration_minutes'),
            self::strictInt($data['party_size'], 'party_size'),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array{visit: Visit, guest_name: string, phone: ?string}
     */
    public static function parseBookingInput(array $data): array
    {
        self::rejectUnknownFields($data, ['start_at', 'duration_minutes', 'party_size', 'guest_name', 'phone']);
        foreach (['start_at', 'duration_minutes', 'party_size', 'guest_name'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new InvalidVisit("Отсутствует обязательное поле {$field}.");
            }
        }

        if (!is_string($data['guest_name'])) {
            throw new InvalidVisit('Имя гостя должно быть строкой.');
        }
        $name = trim($data['guest_name']);
        $len = mb_strlen($name, 'UTF-8');
        if ($len < 1 || $len > 60) {
            throw new InvalidVisit('Имя гостя должно содержать от 1 до 60 символов.');
        }

        $phone = null;
        if (array_key_exists('phone', $data) && $data['phone'] !== null) {
            if (!is_string($data['phone'])) {
                throw new InvalidVisit('Телефон должен быть строкой в международном формате.');
            }
            $candidate = trim($data['phone']);
            if ($candidate !== '') {
                if (!preg_match(self::PHONE_PATTERN, $candidate)) {
                    throw new InvalidVisit('Телефон должен соответствовать формату +79991234567.');
                }
                $phone = $candidate;
            }
        }

        $visit = new Visit(
            self::parseTimestamp($data['start_at']),
            self::strictInt($data['duration_minutes'], 'duration_minutes'),
            self::strictInt($data['party_size'], 'party_size'),
        );

        return ['visit' => $visit, 'guest_name' => $name, 'phone' => $phone];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{label: string, capacity: int}
     */
    public static function parseNewTable(array $data): array
    {
        self::rejectUnknownFields($data, ['label', 'capacity']);
        if (!array_key_exists('label', $data) || !array_key_exists('capacity', $data)) {
            throw new InvalidVisit('Укажите обозначение столика и вместимость.');
        }
        if (!is_string($data['label'])) {
            throw new InvalidVisit('Обозначение столика должно быть строкой.');
        }
        $label = strtoupper(trim($data['label']));
        if (!preg_match(self::LABEL_PATTERN, $label)) {
            throw new InvalidVisit('Обозначение столика: 1–12 латинских букв, цифр или дефисов.');
        }
        $capacity = self::strictInt($data['capacity'], 'capacity');
        if ($capacity < 1 || $capacity > 8) {
            throw new InvalidVisit('Вместимость столика должна быть от 1 до 8 мест.');
        }
        return ['label' => $label, 'capacity' => $capacity];
    }

    public static function parseGuestKey(?string $authHeader): ?string
    {
        if ($authHeader === null) {
            return null;
        }
        if (!preg_match('/^Bearer\s+([^\s]+)$/i', trim($authHeader), $matches)) {
            return null;
        }
        $token = $matches[1];
        if (!preg_match(self::UUID4_PATTERN, $token)) {
            return null;
        }
        return strtolower($token);
    }

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match(self::UUID_ANY_PATTERN, $value);
    }
}
