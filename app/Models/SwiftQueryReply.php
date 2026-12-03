<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SwiftQueryReply extends Model
{
    protected $table = 'swift_query_replies';

    protected $fillable = [
        'query_identifier',
        'arn',
        'query_response_description',
        'attached_document_paths',
        'received_at',
    ];

    protected $casts = [
        'attached_document_paths' => 'array',
        'received_at'             => 'datetime',
    ];
}
