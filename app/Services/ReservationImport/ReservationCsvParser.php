<?php

namespace App\Services\ReservationImport;

use Carbon\Carbon;
use InvalidArgumentException;

/** Turns a Booking.com or Airbnb CSV export into normalized rows. Performs no database work. */
class ReservationCsvParser
{
    private const COLUMNS = [
        'booking' => [
            'external_ref' => 'book number', 'guest_name' => 'guest name(s)', 'booked_by' => 'booked by',
            'check_in' => 'check-in', 'check_out' => 'check-out', 'status' => 'status', 'rooms' => 'rooms',
            'persons' => 'persons', 'adults' => 'adults', 'children' => 'children', 'price' => 'price',
            'listing' => 'unit type', 'nights' => 'duration (nights)', 'phone' => 'phone number',
        ],
        'airbnb' => [
            'external_ref' => 'confirmation code', 'guest_name' => 'guest name', 'check_in' => 'start date',
            'check_out' => 'end date', 'status' => 'status', 'adults' => '# of adults', 'children' => '# of children',
            'infants' => '# of infants', 'listing' => 'listing', 'nights' => '# of nights', 'phone' => 'contact',
        ],
    ];

    private const REQUIRED = ['external_ref', 'check_in', 'check_out', 'status', 'listing'];

    private const MAX_ROWS = 2000;

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws InvalidArgumentException when the file is not a usable export; the message is a translation key
     */
    public function parse(string $contents, string $source): array
    {
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $firstLine = strtok($contents, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $header = array_map(fn ($name) => mb_strtolower(trim((string) $name)), fgetcsv($stream, 0, $delimiter, '"', '') ?: []);
        $columns = self::COLUMNS[$source];

        foreach (self::REQUIRED as $field) {
            if (! in_array($columns[$field], $header, true)) {
                fclose($stream);
                throw new InvalidArgumentException('messages.imports.error_columns');
            }
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if (trim(implode('', array_map('strval', $values))) === '') {
                continue;
            }
            $raw = [];
            foreach ($columns as $field => $column) {
                $index = array_search($column, $header, true);
                $raw[$field] = $index === false ? '' : trim((string) ($values[$index] ?? ''));
            }
            $rows[] = $this->normalize($raw, $source, $line);

            if (count($rows) > self::MAX_ROWS) {
                fclose($stream);
                throw new InvalidArgumentException('messages.imports.error_too_large');
            }
        }
        fclose($stream);

        if ($rows === []) {
            throw new InvalidArgumentException('messages.imports.error_empty');
        }

        $occurrences = array_count_values(array_filter(array_column($rows, 'external_ref')));
        foreach ($rows as &$row) {
            if (($occurrences[$row['external_ref']] ?? 0) > 1) {
                $row['error'] ??= 'duplicate_in_file';
            }
        }

        return $rows;
    }

    private function normalize(array $raw, string $source, int $line): array
    {
        $error = null;
        $warning = null;
        $checkIn = $this->date($raw['check_in'], $source);
        $checkOut = $this->date($raw['check_out'], $source);
        $status = $this->status($raw['status']);

        $adults = (int) $raw['adults'] ?: max(1, (int) ($raw['persons'] ?? 0) - (int) $raw['children']);

        $phone = $raw['phone'] !== '' ? $raw['phone'] : null;
        if ($phone !== null && (preg_match('/\d[.,]?\d*E\+\d+/i', $phone) || mb_strlen($phone) > 40)) {
            $phone = null;
            $warning = 'phone_rejected';
        }

        $amount = null;
        $currency = null;
        $price = $source === 'booking' ? ($raw['price'] ?? '') : '';
        if ($price !== '') {
            [$amount, $currency] = $this->price($price);
            if ($amount === null) {
                $error = 'invalid_price';
            }
        }

        if ($raw['external_ref'] === '' || mb_strlen($raw['external_ref']) > 100) {
            $error = 'missing_reference';
        } elseif (! $checkIn || ! $checkOut || $checkOut->lte($checkIn)
            || ($raw['nights'] !== '' && (int) $raw['nights'] !== (int) $checkIn->diffInDays($checkOut))) {
            $error = 'invalid_dates';
        } elseif ($status === null) {
            $error = 'unknown_status';
        } elseif ((int) ($raw['rooms'] ?? 1) > 1) {
            $error = 'multi_room';
        } elseif ($raw['listing'] === '' || mb_strlen($raw['listing']) > 191) {
            $error = 'missing_listing';
        }

        $name = $raw['guest_name'] !== '' ? $raw['guest_name'] : ($raw['booked_by'] ?? '');

        return [
            'line' => $line,
            'external_ref' => $raw['external_ref'],
            'external_status' => mb_substr($raw['status'], 0, 60),
            'guest_name' => mb_substr($name, 0, 120),
            'check_in' => $checkIn?->toDateString(),
            'check_out' => $checkOut?->toDateString(),
            'status' => $status,
            'adults' => $adults,
            'children' => (int) $raw['children'],
            'infants' => (int) ($raw['infants'] ?? 0),
            'phone' => $phone,
            'listing' => $raw['listing'],
            'amount' => $amount,
            'currency' => $currency,
            'error' => $error,
            'warning' => $warning,
        ];
    }

    private function date(string $value, string $source): ?Carbon
    {
        foreach ($source === 'airbnb' ? ['Y-m-d', 'm/d/Y'] : ['Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return Carbon::instance($date);
            }
        }

        return null;
    }

    private function status(string $value): ?string
    {
        $value = mb_strtolower(trim($value));

        return match (true) {
            (bool) preg_match('/^cancell?ed($|[_ ])/', $value) => 'cancelled',
            in_array($value, ['ok', 'confirmed', 'past guest'], true) => 'confirmed',
            default => null,
        };
    }

    /** @return array{0: ?string, 1: ?string} */
    private function price(string $value): array
    {
        if (! preg_match('/^([\d\s.,\x{00A0}]+)\s*([A-Z]{3})$/u', $value, $matches)) {
            return [null, null];
        }
        $number = preg_replace('/[\s\x{00A0}]/u', '', $matches[1]);
        // A trailing comma followed by one or two digits is a decimal separator; other commas group thousands.
        $number = preg_match('/,\d{1,2}$/', $number)
            ? str_replace(['.', ','], ['', '.'], $number)
            : str_replace(',', '', $number);

        return is_numeric($number) ? [number_format((float) $number, 2, '.', ''), $matches[2]] : [null, null];
    }
}
