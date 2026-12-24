<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftPayment extends Model
{
    protected $table = 'swift_payments';

    protected $fillable = [
        'arn',
        'boe_no',
        'amount',
        'payment_link',
        'unique_transaction_id',
        'gst_number',
        'gst_holder_name',
        'gst_holder_address',
        'transaction_id',
        'payment_ref_no',
        'bank_ref_no',
        'bank_code',
        'payment_type',
        'payment_category',
        'currency_code',
        'payment_status',
        'payment_date_time',
        'raw_callback_payload',
    ];

    protected $casts = [
        'amount'                => 'decimal:2',
        'payment_date_time'     => 'datetime',
        'raw_callback_payload'  => 'array',
    ];
}
