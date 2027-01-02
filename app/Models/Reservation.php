<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    use HasFactory;

    public const IMPORT_SOURCES = ['booking', 'airbnb'];

    protected $fillable = [
        'external_ref',
        'external_status',
        'price_provided',
        'last_imported_at',
        'import_changed_at',
        'locally_modified_at',
        'locally_modified_by',
        'needs_review_reason',
        'arrived_at',
        'arrived_by',
        'departed_at',
        'departed_by',
        'property_id',
        'guest_id',
        'user_id',
        'reservation_ref',
        'checkout_token',
        'account_setup_deferred',
        'payment_due_at',
        'payment_deferred_reason',
        'status',
        'check_in',
        'check_out',
        'adults',
        'children',
        'infants',
        'currency',
        'email',
        'locale',
        'subtotal',
        'fees',
        'taxes',
        'total_amount',
        'source',
        'notes',
        'customer_note',
        'welcome_checklist',
        'handover_submission_ids',
    ];

    protected $casts = [
        'account_setup_deferred' => 'boolean',
        'payment_due_at' => 'date',
        'welcome_checklist' => 'array',
        'handover_submission_ids' => 'array',
        'check_in' => 'date',
        'check_out' => 'date',
        'subtotal' => 'decimal:2',
        'fees' => 'decimal:2',
        'taxes' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'price_provided' => 'boolean',
        'last_imported_at' => 'datetime',
        'import_changed_at' => 'datetime',
        'locally_modified_at' => 'datetime',
        'arrived_at' => 'datetime',
        'departed_at' => 'datetime',
    ];

    public function isImported(): bool
    {
        return in_array($this->source, self::IMPORT_SOURCES, true);
    }

    /** Reservations owned by this platform; imported ones never affect availability or revenue. */
    public function scopeNative(Builder $query): Builder
    {
        return $query->whereNotIn('source', self::IMPORT_SOURCES);
    }

    public function markLocallyModified(?int $userId): void
    {
        if ($this->isImported()) {
            $this->update(['locally_modified_at' => now(), 'locally_modified_by' => $userId]);
        }
    }

    public function arrivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'arrived_by');
    }

    public function departedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'departed_by');
    }

    protected static function booted(): void
    {
        static::creating(function (Reservation $reservation): void {
            $reservation->checkout_token ??= bin2hex(random_bytes(32));
        });
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * No tenant_id of its own; reached through property -> establishment. Only enforced when
     * a tenant context exists (staff/admin), so guest checkout and a customer's own dashboard
     * lookup -- both tenant-less -- are unaffected.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        $reservation = parent::resolveRouteBinding($value, $field);

        if ($reservation && ($tenantId = app(\App\Support\CurrentTenant::class)->id())) {
            $establishment = $reservation->property?->establishment;
            if (! $establishment || $establishment->tenant_id !== $tenantId) {
                return null;
            }
        }

        return $reservation;
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(ReservationGuest::class, 'guest_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function priceLines(): HasMany
    {
        return $this->hasMany(ReservationPriceLine::class);
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    public function internalNotes(): HasMany
    {
        return $this->hasMany(ReservationNote::class)->latest('id');
    }

    public function handoverDocuments(): HasMany
    {
        return $this->hasMany(ReservationHandoverDocument::class)->oldest('id');
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(ReservationIncident::class)->latest();
    }

    public function canSendPaymentLink(): bool
    {
        return ! $this->isImported()
            && filled($this->email)
            && $this->status !== 'confirmed'
            && ! $this->paymentAttempts()->where('status', 'verified')->exists();
    }

    public function emailOutbox(): HasMany
    {
        return $this->hasMany(EmailOutbox::class, 'recipient_email', 'email');
    }
}
