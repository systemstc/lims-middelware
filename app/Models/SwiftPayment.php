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
        'base_amount',
        'gst_amount',
        'region',
        'iec',
        'payment_link',
        'unique_transaction_id',
        'message_id',
        'order_id',
        'sure_pay_txn_id',
        'transaction_id',
        'payment_ref_no',
        'bank_ref_no',
        'bank_code',
        'payment_type',
        'payment_mode',
        'payment_category',
        'currency_code',
        'payment_status',
        'payment_date_time',
        'pushed_on',
        'raw_callback_payload',
    ];

    protected $casts = [
        'amount'                => 'decimal:2',
        'payment_date_time'     => 'datetime',
        'raw_callback_payload'  => 'array',
    ];
}
