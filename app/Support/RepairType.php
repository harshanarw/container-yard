<?php

namespace App\Support;

/**
 * An IICL repair code's kind of work (estimate_line_items.repair_type). It is
 * no longer entered: it is worked out from the code, and the repair category
 * mappings use it. Codes not listed are a plain repair.
 */
final class RepairType
{
    private const BY_CODE = [
        'RP' => 'replace', 'RD' => 'replace', 'IN' => 'replace',
        'WD' => 'weld', 'GW' => 'weld', 'SN' => 'weld', 'IT' => 'weld',
        'GS' => 'straighten', 'RS' => 'straighten', 'RA' => 'straighten',
        'PA' => 'paint', 'PS' => 'paint', 'MK' => 'paint', 'MV' => 'paint',
        'WW' => 'clean_and_treat', 'SC' => 'clean_and_treat', 'CC' => 'clean_and_treat',
        'MC' => 'clean_and_treat', 'WP' => 'clean_and_treat', 'DO' => 'clean_and_treat',
        'GT' => 'clean_and_treat', 'AC' => 'clean_and_treat',
    ];

    public static function forCode(?string $repairCode): string
    {
        return self::BY_CODE[strtoupper((string) $repairCode)] ?? 'repair';
    }
}
