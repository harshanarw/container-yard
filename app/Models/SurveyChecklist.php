<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SurveyChecklist extends Model
{
    use HasFactory;

    protected $fillable = [
        'survey_id', 'checklist_item', 'is_checked',
    ];

    protected $casts = [
        'is_checked' => 'boolean',
    ];

    // Relationships
    public function survey()
    {
        return $this->belongsTo(Survey::class);
    }
}
