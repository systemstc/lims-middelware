<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftAuditLog extends Model
{
    public $timestamps = false;
    protected $table = 'swift_audit_logs';

    protected $fillable = [
        'direction',
        'endpoint',
        'method',
        'request_headers',
        'request_payload',
        'response_status',
        'response_payload',
        'ip_address',
        'duration_ms',
        'created_at',
    ];

    protected $casts = [
        'request_headers' => 'array',
        'duration_ms'     => 'decimal:2',
        'created_at'      => 'datetime',
    ];
}
