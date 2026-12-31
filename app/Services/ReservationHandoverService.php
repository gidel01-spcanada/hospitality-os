<?php

namespace App\Services;

use App\Models\Reservation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class ReservationHandoverService
{
    private const PREFIX = 'reservation-handover/';

    public function capture(Reservation $reservation, string $stage, array $data, int $capturedBy): void
    {
        $records = [];
        $storedPaths = [];

        try {
            $definitions = $stage === 'arrival'
                ? [
                    ['meter', $data['arrival_meter_reading'] ?? null, null, null, $data['arrival_meter_photo'] ?? null],
                    ['signed_contract', null, null, null, $data['signed_contract_photo'] ?? null],
                    ['arrival_payment', null, $data['arrival_payment_amount'] ?? null, $data['arrival_payment_type'] ?? null, $data['arrival_payment_photo'] ?? null],
                ]
                : [
                    ['meter', $data['departure_meter_reading'] ?? null, null, null, $data['departure_meter_photo'] ?? null],
                    ['electricity_payment', null, $data['electricity_amount'] ?? null, null, $data['electricity_photo'] ?? null],
                    ['closing_balance', null, $data['closing_balance_amount'] ?? null, null, $data['closing_balance_photo'] ?? null],
                ];

            foreach ($definitions as [$category, $meterReading, $amount, $paymentType, $file]) {
                if (filled($meterReading) || filled($amount) || $file instanceof UploadedFile) {
                    $records[] = $this->record($reservation, $stage, $category, $meterReading, $amount, $paymentType, $file, $capturedBy, $storedPaths);
                }
            }

            if ($stage === 'arrival') {
                foreach ($data['customer_id_photos'] ?? [] as $file) {
                    if ($file instanceof UploadedFile) {
                        $records[] = $this->record($reservation, $stage, 'customer_id', null, null, null, $file, $capturedBy, $storedPaths);
                    }
                }
            }

            DB::transaction(fn () => $reservation->handoverDocuments()->createMany($records));
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }
    }

    public function resolve(Reservation $reservation, \App\Models\ReservationHandoverDocument $document): ?string
    {
        if ((int) $document->reservation_id !== (int) $reservation->id) {
            return null;
        }

        $directory = Storage::disk('local')->path(self::PREFIX . $reservation->id);
        $path = Storage::disk('local')->path((string) $document->file_path);
        $realDirectory = realpath($directory);
        $realPath = realpath($path);

        return $realDirectory && $realPath
            && str_starts_with($realPath, $realDirectory . DIRECTORY_SEPARATOR)
            && is_file($realPath)
                ? $realPath
                : null;
    }

    private function record(
        Reservation $reservation,
        string $stage,
        string $category,
        mixed $meterReading,
        mixed $amount,
        mixed $paymentType,
        ?UploadedFile $file,
        int $capturedBy,
        array &$storedPaths,
    ): array {
        $filePath = null;
        $originalName = null;
        if ($file) {
            $filename = now()->format('YmdHisv') . '-' . Str::lower(Str::random(12)) . '.' . strtolower($file->extension());
            $filePath = Storage::disk('local')->putFileAs(
                self::PREFIX . $reservation->id . '/' . $stage,
                $file,
                $filename,
            );
            if (! is_string($filePath) || $filePath === '') {
                throw new RuntimeException('The reservation handover photo could not be stored.');
            }
            $storedPaths[] = $filePath;
            $originalName = $file->getClientOriginalName();
        }

        return [
            'stage' => $stage,
            'category' => $category,
            'meter_reading' => filled($meterReading) ? (string) $meterReading : null,
            'amount' => filled($amount) ? $amount : null,
            'currency' => filled($amount) ? $reservation->currency : null,
            'payment_type' => filled($paymentType) ? $paymentType : null,
            'file_path' => $filePath,
            'original_name' => $originalName,
            'captured_by' => $capturedBy,
        ];
    }
}
