<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SwiftQuery extends Model
{
    protected $table = 'swift_queries';

    protected $fillable = [
        'request_id',
        'query_identifier',
        'arn',
        'boe_no',
        'boe_date',
        'custom_site',
        'invoice_sr_number',
        'cth_code',
        'item_number',
        'query_description',
        'officer_id',
        'officer_name',
        'status',
        'pushed_to_swift_at',
    ];

    protected $casts = [
        'boe_date'           => 'date',
        'item_number'        => 'integer',
        'pushed_to_swift_at' => 'datetime',
    ];

    public function replies(): HasMany
    {
        return $this->hasMany(SwiftQueryReply::class, 'query_identifier', 'query_identifier');
    }
}
