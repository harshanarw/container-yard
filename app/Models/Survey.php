<?php

namespace App\Models;

use App\Traits\HasDocuments;
use App\Traits\HasYardJob;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Survey extends Model
{
    use HasFactory, HasDocuments, HasYardJob;

    protected $fillable = [
        'yard_job_id', 'gate_movement_id',
        'survey_no', 'container_id', 'container_no', 'equipment_type_id', 'size', 'type_code',
        'customer_id', 'survey_type', 'inspector_id', 'inspection_date',
        'gate_in_ref', 'priority', 'overall_condition', 'findings',
        'recommended_action', 'status', 'estimated_repair_cost',
        'wash_required', 'wash_scope', 'wash_type', 'dimensions_required',
    ];

    protected $casts = [
        'inspection_date'      => 'date',
        'estimated_repair_cost' => 'decimal:2',
        'wash_required'        => 'boolean',
        'dimensions_required'  => 'boolean',
    ];

    // Relationships

    /** The gate-in this survey inspects (migration 000327). */
    public function gateMovement()
    {
        return $this->belongsTo(GateMovement::class);
    }

    public function equipmentType()
    {
        return $this->belongsTo(EquipmentType::class);
    }

    public function container()
    {
        return $this->belongsTo(Container::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function inspector()
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    /**
     * Its "Dimensions required?" choice is fixed once it has an estimate, so
     * the survey goes on matching the sizes the estimate was made from.
     */
    public function dimensionsLocked(): bool
    {
        return Estimate::where('survey_id', $this->id)->exists();
    }

    public function damages()
    {
        return $this->hasMany(Damage::class);
    }

    public function checklists()
    {
        return $this->hasMany(SurveyChecklist::class);
    }

    public function photos()
    {
        return $this->hasMany(SurveyPhoto::class);
    }

    /** All of them, oldest first. Its status follows from these (SurveyStatusService). */
    public function estimates()
    {
        return $this->hasMany(Estimate::class)->orderBy('id');
    }

    public function estimate()
    {
        return $this->hasOne(Estimate::class);
    }
}
