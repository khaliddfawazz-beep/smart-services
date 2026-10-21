<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiResult extends Model
{
    protected $table = 'ai_results';

    protected $fillable = [
        'service_request_id',
        'input_text',
        'raw_response',
        'parsed_data',
    ];

    protected $casts = [
        'raw_response' => 'array',
        'parsed_data' => 'array',
    ];

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'service_request_id');
    }
}
