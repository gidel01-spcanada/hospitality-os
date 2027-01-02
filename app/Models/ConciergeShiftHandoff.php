<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConciergeShiftHandoff extends Model
{
    protected $fillable = ['tenant_id', 'created_by', 'shift_date', 'note'];

    protected $casts = ['shift_date' => 'date'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
