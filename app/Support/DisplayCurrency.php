<?php

namespace App\Support;

use App\Models\Property;

class DisplayCurrency
{
    public static function amount(float $amount, Property $property, string $currency): ?float
    {
        if ($property->currency === $currency) {
            return $amount;
        }

        $establishment = $property->establishment;
        $rate = (float) ($establishment?->secondary_currency_rate ?? 0);
        if ($establishment && $establishment->currency === $property->currency && $establishment->secondary_currency === $currency
            && $rate > 0) {
            return round($amount * $rate, 2);
        }
        if ($establishment
            && $establishment->secondary_currency === $property->currency
            && $establishment->currency === $currency
            && $rate > 0) {
            return round($amount / $rate, 2);
        }

        return null;
    }

    public static function target(Property $property, string $mode): string
    {
        if ($mode === 'international' && filled($property->establishment?->secondary_currency)) {
            return $property->establishment->secondary_currency;
        }

        return $property->establishment?->currency ?: $property->currency;
    }

    public static function reservation(\App\Models\Reservation $reservation, string $mode, ?string $locale = null): string
    {
        if (! $reservation->property || ! $reservation->price_provided) {
            return __('messages.imports.price_not_provided', [], $locale);
        }

        $target = self::target($reservation->property, $mode);
        $amount = self::convertReservationAmount((float) $reservation->total_amount, $reservation->currency, $reservation->property, $target);
        return $amount === null
            ? ReservationSummary::money($reservation->total_amount, $reservation->currency, $locale)
            : ReservationSummary::money($amount, $target, $locale);
    }

    private static function convertReservationAmount(float $amount, string $source, Property $property, string $target): ?float
    {
        if ($source === $target) {
            return $amount;
        }

        $local = $property->establishment?->currency ?: $property->currency;
        $international = $property->establishment?->secondary_currency;
        $rate = (float) ($property->establishment?->secondary_currency_rate ?? 0);
        if (! $international || $rate <= 0) {
            return null;
        }

        if ($source === $local && $target === $international) {
            return round($amount * $rate, 2);
        }
        if ($source === $international && $target === $local) {
            return round($amount / $rate, 2);
        }

        return null;
    }

    public static function label(float $amount, Property $property, string $currency): string
    {
        $converted = self::amount($amount, $property, $currency);

        return $converted === null ? __('messages.comparison.rate_missing') : ReservationSummary::money($converted, $currency);
    }
}