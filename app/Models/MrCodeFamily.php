<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Which equipment an M&R code applies to, with the wording IICL uses for that
 * equipment (`PAA` is "Panel assembly" on a dry box, "Subfloor" on a reefer).
 */
class MrCodeFamily extends Model
{
    protected $fillable = ['mr_code_id', 'family', 'name', 'description', 'iicl_revision'];

    protected $casts = ['iicl_revision' => 'date'];

    /** IICL equipment families, in the order the screens show them. */
    public const FAMILIES = [
        'DV' => 'Dry van',
        'OT' => 'Open top',
        'PW' => 'Palletwide',
        'RB' => 'Reefer box',
        'RM' => 'Reefer machinery',
    ];

    public function mrCode()
    {
        return $this->belongsTo(MrCode::class);
    }
}
