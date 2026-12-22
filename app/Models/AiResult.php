<?php

namespace App\Models;

use Database\Factories\AiResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AiResult extends Model
{
    /** @use HasFactory<AiResultFactory> */
    use HasFactory;

    protected $table = 'ai_results';

    protected $fillable = [
        'student_id',
        'input_text',
        'raw_response',
        'parsed_data',
        'model',
        'prompt_version',
        'status',
        'error_message',
        'latency_ms',
        'tokens_input',
        'tokens_output',
        'suggested_type',
        'suggested_priority',
        'suggested_category_id',
        'suggested_department_id',
        'summary',
        'confidence',
        'rag_status',
        'rag_answer',
        'rag_sources',
        'safety_risk',
        'needs_manual_department',
        'mode',
        'outcome',
    ];

    protected $casts = [
        'raw_response' => 'array',
        'parsed_data' => 'array',
        'rag_sources' => 'array',
        'confidence' => 'decimal:4',
        'safety_risk' => 'boolean',
        'needs_manual_department' => 'boolean',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function suggestedCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'suggested_category_id');
    }

    public function suggestedDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'suggested_department_id');
    }

    public function ticket(): HasOne
    {
        return $this->hasOne(ServiceRequest::class, 'ai_result_id');
    }

    public function serviceRequest(): HasOne
    {
        return $this->ticket();
    }
}
