<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftReleaseOrder extends Model
{
    protected $table = 'swift_release_orders';

    protected $fillable = [
        'request_id',
        'arn',
        'ices_unique_id',
        'pga_code',
        'custom_site',
        'boe_no',
        'boe_date',
        'invoice_sr_number',
        'item_number',
        'test_report_no',
        'release_order_date',
        'customer_name',
        'customer_address',
        'sample_forwarding_letter_no',
        'sample_forwarding_date',
        'date_of_receipt_of_sample',
        'buyer_name',
        'buyer_address',
        'sample_description',
        'lab_sample_no',
        'sample_characteristics',
        'date_of_performance_of_test',
        'ro_office_code_name',
        'document_type',
        'document_path',
        'test_parameters',
        'status',
        'transmitted_at',
    ];

    protected $casts = [
        'boe_date'                    => 'date',
        'release_order_date'          => 'date',
        'sample_forwarding_date'      => 'date',
        'date_of_receipt_of_sample'   => 'date',
        'date_of_performance_of_test' => 'date',
        'item_number'                 => 'integer',
        'test_parameters'             => 'array',
        'transmitted_at'              => 'datetime',
    ];
}
