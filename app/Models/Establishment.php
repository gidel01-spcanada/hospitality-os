<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Establishment extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'name',
        'slug',
        'country_code',
        'city',
        'currency',
        'is_active',
        'is_published',
        'secondary_currency',
        'secondary_currency_rate',
        'description',
        'cover_image',
        'address',
        'latitude',
        'longitude',
        'google_maps_url',
        'review_channel',
        'google_review_url',
        'google_reviews_import_url',
        'google_reviews_last_sync_at',
        'google_reviews_last_sync_error',
        'features',
        'payment_methods',
        'cancellation_fee_percent',
        'cancellation_fee_days',
        'vat_percent',
        'vat_included',
        'city_tax_type',
        'city_tax_amount',
        'service_fee_percent',
        'electricity_billed_separately',
        'electricity_kwh_rate',
        'electricity_policy_note',
        'welcome_guide',
        'email',
        'phone',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
        'features' => 'array',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'payment_methods' => 'array',
        'cancellation_fee_percent' => 'decimal:2',
        'cancellation_fee_days' => 'integer',
        'vat_percent' => 'decimal:2',
        'vat_included' => 'boolean',
        'city_tax_amount' => 'decimal:2',
        'service_fee_percent' => 'decimal:2',
        'electricity_billed_separately' => 'boolean',
        'electricity_kwh_rate' => 'decimal:2',
        'welcome_guide' => 'array',
        'is_active' => 'boolean',
        'is_published' => 'boolean',
        'secondary_currency_rate' => 'decimal:6',
        'google_reviews_last_sync_at' => 'datetime',
    ];

    public function electricityShareMessage(string $propertyName, ?string $locale = null): ?string
    {
        if ($this->electricity_kwh_rate === null) {
            return null;
        }

        return __('messages.admin.electricity_share_message', [
            'property' => $propertyName,
            'rate' => number_format((float) $this->electricity_kwh_rate, 2, ',', ' '),
            'currency' => $this->currency,
            'notes' => filled($this->electricity_policy_note) ? PHP_EOL . $this->electricity_policy_note : '',
        ], $locale);
    }

    public function welcomeGuideCards(?string $locale = null): array
    {
        $cards = collect($this->welcome_guide)
            ->filter(fn ($card) => is_array($card) && filled($card['title'] ?? null))
            ->map(fn ($card) => [
                'id' => (string) ($card['id'] ?? Str::uuid()),
                'title' => trim((string) $card['title']),
                'body' => trim((string) ($card['body'] ?? '')),
            ])
            ->values();

        if ($cards->isNotEmpty()) {
            return $cards->all();
        }

        return collect(range(1, 6))->map(fn ($number) => [
            'id' => 'welcome-' . $number,
            'title' => __('messages.welcome_guide.card_' . $number . '_title', [], $locale),
            'body' => __('messages.welcome_guide.card_' . $number . '_body', [], $locale),
        ])->all();
    }

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }

    public function scopePublished(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_active', true)->where('is_published', true);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(EstablishmentTranslation::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(SiteReview::class);
    }

    public function hosts(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class, 'establishment_host')->withTimestamps();
    }

    public function localized(string $field, ?string $locale = null): mixed
    {
        $locale ??= app()->getLocale();
        $translation = $this->translations->firstWhere('locale', $locale);

        return $translation?->{$field} ?: $this->{$field};
    }

    public function publicImagePaths(): array
    {
        return collect([$this->cover_image])
            ->merge((array) data_get($this->metadata, 'gallery_images', []))
            ->filter(fn ($path) => is_string($path) && filled($path))
            ->unique()
            ->take(16)
            ->values()
            ->all();
    }

    public function secondaryDisplayAmount(float $amount): ?float
    {
        if (! $this->secondary_currency || ! $this->secondary_currency_rate) {
            return null;
        }

        return round($amount * (float) $this->secondary_currency_rate, 2);
    }

    /** Non-refundable fee charged when a stay is cancelled inside the configured window. */
    public function cancellationFeeFor(Reservation $reservation): float
    {
        $percent = (float) $this->cancellation_fee_percent;

        if ($percent <= 0 || ! $reservation->check_in) {
            return 0.0;
        }

        if (now()->startOfDay()->diffInDays($reservation->check_in->startOfDay(), false) >= (int) $this->cancellation_fee_days) {
            return 0.0;
        }

        return round((float) $reservation->total_amount * $percent / 100, 2);
    }

    /** Guarantee amount required to be held in reserve when paying on site. */
    public function cancellationFeeHoldAmount(Reservation $reservation): float
    {
        $percent = (float) $this->cancellation_fee_percent;

        if ($percent <= 0 || ! $reservation->total_amount) {
            return 0.0;
        }

        return round((float) $reservation->total_amount * $percent / 100, 2);
    }
}
