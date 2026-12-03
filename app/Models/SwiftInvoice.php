<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftInvoice extends Model
{
    protected $table = 'swift_invoices';

    protected $fillable = [
        'arn',
        'transaction_id',
        'invoice_no',
        'document_path',
        'status',
        'pushed_at',
    ];

    protected $casts = [
        'pushed_at' => 'datetime',
    ];
}
