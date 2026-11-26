<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One component → damage → repair combination IICL allows on an equipment
 * family. A pick outside these is warned about, never refused.
 */
class MrCodeCombination extends Model
{
    protected $fillable = ['family', 'component_code_id', 'damage_code_id', 'repair_code_id'];

    public function componentCode() { return $this->belongsTo(MrCode::class, 'component_code_id'); }
    public function damageCode()    { return $this->belongsTo(MrCode::class, 'damage_code_id'); }
    public function repairCode()    { return $this->belongsTo(MrCode::class, 'repair_code_id'); }
}
