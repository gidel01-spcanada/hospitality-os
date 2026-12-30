<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReservationImport extends Model
{
    protected $fillable = ['tenant_id', 'user_id', 'source', 'filename', 'summary'];

    protected $casts = ['summary' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
