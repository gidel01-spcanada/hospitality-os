<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReservationIncident extends Model
{
    protected $fillable = [
        'reservation_id',
        'reported_by',
        'category',
        'severity',
        'description',
        'estimated_amount',
        'currency',
        'status',
        'resolution_note',
        'resolved_at',
        'resolved_by',
    ];

    protected $casts = [
        'estimated_amount' => 'decimal:2',
        'resolved_at' => 'datetime',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ReservationIncidentPhoto::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
