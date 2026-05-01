<?php

function normalizePhilippineMobileNumber(string $value): string
{
    return preg_replace('/[\s-]+/', '', trim($value));
}

function isValidPhilippineMobileNumber(string $value): bool
{
    $number = normalizePhilippineMobileNumber($value);
    return preg_match('/^(09\d{9}|\+639\d{9})$/', $number) === 1;
}

function normalizePickupDateTimeValue($value): ?DateTime
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }

    $date = DateTime::createFromFormat('Y-m-d\TH:i', $raw) ?: DateTime::createFromFormat('Y-m-d H:i:s', $raw);
    return $date ?: null;
}

function formatPickupDateTimeForDatabase($value): ?string
{
    $date = normalizePickupDateTimeValue($value);
    return $date ? $date->format('Y-m-d H:i:s') : null;
}

function validatePickupDateTime($value): ?string
{
    $date = normalizePickupDateTimeValue($value);
    if (!$date) {
        return 'Please choose a valid pickup date and time.';
    }

    $minimum = new DateTime('tomorrow 09:00');
    if ($date < $minimum) {
        return 'Pickup schedule must be from tomorrow onward.';
    }

    $maximum = new DateTime('+5 days 18:00');
    if ($date > $maximum) {
        return 'Pickup schedule can only be up to 5 days from now.';
    }

    $hour = (int) $date->format('G');
    $minute = (int) $date->format('i');
    $minutesFromMidnight = ($hour * 60) + $minute;
    $opensAt = 9 * 60;
    $closesAt = 18 * 60;

    if ($minutesFromMidnight < $opensAt || $minutesFromMidnight > $closesAt) {
        return 'Pickup time must be between 9:00 AM and 6:00 PM.';
    }

    return null;
}
