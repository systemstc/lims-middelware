<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SwiftBeHeader extends Model
{
    protected $table = 'swift_be_headers';

    protected $fillable = [
        'request_id',
        'unique_id',
        'boe_no',
        'boe_date',
        'site_id',
        'be_count',
        'status',
        'raw_payload',
        'received_at',
    ];

    protected $casts = [
        'boe_date'    => 'date',
        'raw_payload' => 'array',
        'received_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(SwiftBeItem::class, 'be_header_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SwiftSupportingDoc::class, 'boe_no', 'boe_no');
    }
}
