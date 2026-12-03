<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftSupportingDoc extends Model
{
    protected $table = 'swift_supporting_docs';

    protected $fillable = [
        'request_id',
        'boe_no',
        'boe_date',
        'site_id',
        'irn_num',
        'doc_type',
        'doc_name',
        'file_path',
        'checksum_sha256',
        'file_size_bytes',
    ];

    protected $casts = [
        'boe_date' => 'date',
    ];
}
