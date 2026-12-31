<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReservationHandoverDocument extends Model
{
    use HasFactory;

    protected $fillable = [
        'reservation_id',
        'captured_by',
        'stage',
        'category',
        'meter_reading',
        'amount',
        'currency',
        'payment_type',
        'file_path',
        'original_name',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function capturedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'captured_by');
    }
}
