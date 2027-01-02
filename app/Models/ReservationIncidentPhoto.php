<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReservationIncidentPhoto extends Model
{
    protected $fillable = ['reservation_incident_id', 'file_path', 'original_name'];

    public function incident(): BelongsTo
    {
        return $this->belongsTo(ReservationIncident::class, 'reservation_incident_id');
    }
}
