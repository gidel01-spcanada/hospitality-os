<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportListingMapping extends Model
{
    protected $fillable = ['tenant_id', 'source', 'listing_name', 'property_id'];
}
