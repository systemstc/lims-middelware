<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SwiftBeItem extends Model
{
    protected $table = 'swift_be_items';

    protected $fillable = [
        'be_header_id',
        'boe_no',
        'boe_date',
        'site_id',
        'invoice_sr_no',
        'item_no',
        'cth_no',
        'arn',
        'arn_flag',
        'lims_sample_id',
        'status',
        'arn_pushed_at',
    ];

    protected $casts = [
        'boe_date'      => 'date',
        'item_no'       => 'integer',
        'arn_pushed_at' => 'datetime',
    ];

    public function header(): BelongsTo
    {
        return $this->belongsTo(SwiftBeHeader::class, 'be_header_id');
    }

    public function queries(): HasMany
    {
        return $this->hasMany(SwiftQuery::class, 'arn', 'arn');
    }

    public function releaseOrder(): HasOne
    {
        return $this->hasOne(SwiftReleaseOrder::class, 'arn', 'arn');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(SwiftPayment::class, 'arn', 'arn');
    }
}
