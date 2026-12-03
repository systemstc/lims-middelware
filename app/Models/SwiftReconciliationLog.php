<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftReconciliationLog extends Model
{
    protected $table = 'swift_reconciliation_logs';

    protected $fillable = [
        'entity_type',
        'request_id',
        'transmission_date',
        'expected_count',
        'actual_count',
        'missing_count',
        'repush_triggered',
        'discrepancy_details',
    ];

    protected $casts = [
        'transmission_date'   => 'date',
        'repush_triggered'    => 'boolean',
        'discrepancy_details' => 'array',
    ];
}
