<?php

namespace App\Services\ReservationImport;

use Carbon\Carbon;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/** Turns a Booking.com or Airbnb CSV export into normalized rows. Performs no database work. */
class ReservationCsvParser
{
    private const COLUMNS = [
        'booking' => [
            'external_ref' => ['book number', 'numéro de réservation', 'numero de reservation'],
            'guest_name' => ['guest name(s)', 'nom du client'],
            'booked_by' => ['booked by', 'réservé par', 'reserve par'],
            'check_in' => ['check-in', 'arrivée', 'arrivee'],
            'check_out' => ['check-out', 'départ', 'depart'],
            'status' => ['status', 'statut'],
            'rooms' => ['rooms', 'hébergements', 'hebergements'],
            'persons' => ['persons', 'personnes'],
            'adults' => ['adults', 'adultes'],
            'children' => ['children', 'enfants'],
            'price' => ['price', 'tarif'],
            'listing' => ['unit type', "type d'hébergement", "type d'hebergement"],
            'nights' => ['duration (nights)', 'durée (nuits)', 'duree (nuits)'],
            'phone' => ['phone number', 'numéro de téléphone', 'numero de telephone'],
        ],
        'airbnb' => [
            'external_ref' => ['confirmation code', 'code de confirmation'],
            'guest_name' => ['guest name', 'nom du voyageur'],
            'check_in' => ['start date', 'date d’arrivée', "date d'arrivee", 'date de début', 'date de debut'],
            'check_out' => ['end date', 'date de départ', 'date de depart', 'date de fin'],
            'status' => ['status', 'statut'],
            'adults' => ['# of adults', 'adultes'],
            'children' => ['# of children', 'enfants'],
            'infants' => ['# of infants', 'bébés', 'bebes'],
            'listing' => ['listing', 'annonce', 'logement'],
            'nights' => ['# of nights', 'nuits'],
            'phone' => ['contact', 'téléphone', 'telephone'],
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
        $contents = html_entity_decode($contents, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $firstLine = strtok($contents, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $header = fgetcsv($stream, 0, $delimiter, '"', '') ?: [];
        $table = [];
        while (($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $table[] = $values;
        }
        fclose($stream);

        return $this->parseTable($header, $table, $source);
    }

    /** Parse an original Booking.com XLS/XLSX download without lossy spreadsheet re-saving. */
    public function parseSpreadsheet(string $path, string $extension, string $source): array
    {
        $extension = strtolower($extension);
        if (! in_array($extension, ['xls', 'xlsx'], true)) {
            throw new InvalidArgumentException('messages.imports.error_columns');
        }

        try {
            $reader = IOFactory::createReader($extension === 'xls' ? 'Xls' : 'Xlsx');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
            $table = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
            $spreadsheet->disconnectWorksheets();
            $header = array_shift($table) ?: [];

            return $this->parseTable($header, $table, $source, true);
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('messages.imports.error_columns', previous: $exception);
        }
    }

    private function parseTable(array $header, array $table, string $source, bool $spreadsheet = false): array
    {
        $columns = self::COLUMNS[$source];
        $header = array_map(fn ($value) => $this->normalizeHeader((string) $value), $header);

        foreach (self::REQUIRED as $field) {
            if ($this->columnIndex($header, $columns[$field]) === null) {
                throw new InvalidArgumentException('messages.imports.error_columns');
            }
        }

        $rows = [];
        $line = 1;
        foreach ($table as $values) {
            $line++;
            if (trim(implode('', array_map('strval', $values))) === '') {
                continue;
            }
            $raw = [];
            foreach ($columns as $field => $aliases) {
                $index = $this->columnIndex($header, $aliases);
                $value = $index === null ? '' : ($values[$index] ?? '');
                $raw[$field] = $spreadsheet ? $this->spreadsheetCell($value, $field) : trim((string) $value);
            }
            $rows[] = $this->normalize($raw, $source, $line);

            if (count($rows) > self::MAX_ROWS) {
                throw new InvalidArgumentException('messages.imports.error_too_large');
            }
        }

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

    private function columnIndex(array $header, array $aliases): ?int
    {
        foreach ($aliases as $alias) {
            $index = array_search($this->normalizeHeader($alias), $header, true);
            if ($index !== false) {
                return $index;
            }
        }

        return null;
    }

    private function normalizeHeader(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = str_replace(['’', '‘', 'ʼ'], "'", $value);
        $value = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return trim($ascii !== false ? $ascii : $value);
    }

    private function spreadsheetCell(mixed $value, string $field): string
    {
        if (is_numeric($value)) {
            if (in_array($field, ['check_in', 'check_out'], true) && (float) $value < 100000) {
                try {
                    return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
                } catch (\Throwable) {
                }
            }

            return sprintf('%.0f', (float) $value);
        }

        return trim((string) $value);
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
        $formats = $source === 'airbnb'
            ? ['Y-m-d', 'm/d/Y', 'd/m/Y', 'd-m-Y']
            : ['Y-m-d', 'd/m/Y', 'd-m-Y'];

        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return Carbon::instance($date);
            }
        }

        return null;
    }

    private function status(string $value): ?string
    {
        $value = $this->normalizeHeader($value);

        return match (true) {
            (bool) preg_match('/^cancell?ed($|[_ ])/', $value),
            str_starts_with($value, 'annule') => 'cancelled',
            in_array($value, ['no_show', 'no-show', 'no show', 'noshow', 'non presentation', 'non presente', 'absent'], true) => 'no_show',
            $value === 'ok' => 'unconfirmed',
            in_array($value, ['confirmed', 'confirme', 'past guest'], true) => 'confirmed',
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
