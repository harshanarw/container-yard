<?php

namespace Database\Seeders;

use App\Models\MrCode;
use App\Services\MrCodes\IiclCodeImporter;
use Illuminate\Database\Seeder;

/**
 * The M&R code masters, aligned with IICL / ISO-CEDEX 9897
 * (docs/mr-cedex-plan.md).
 *
 * - **Location**: the ten ISO 9897 faces, the first character of the
 *   four-character CEDEX location code. Until the row / section picker
 *   (Phase 3) a face is read as the whole face: `D` = `DXXX`.
 * - **Component, damage, repair**: the IICL Equipment Code Standards, loaded
 *   from database/data/iicl (dry van, open top, palletwide, reefer box and
 *   machinery), with their equipment families and allowed combinations.
 * - **Material, responsibility**: the yard's own lists (not part of ECS).
 *
 * Idempotent. On a database that still holds the yard's old codes, use
 * `mr-codes:align-cedex` instead: this seeder would load the IICL codes
 * beside them, both active.
 */
class MrCodeSeeder extends Seeder
{
    /** ISO 9897 location faces (IICL "Overview of ISO Location Codes", 5 Apr 2026). */
    public const LOCATION_FACES = [
        ['code' => 'L', 'name' => 'Left Side',       'description' => 'Left side wall, seen from the door end'],
        ['code' => 'R', 'name' => 'Right Side',      'description' => 'Right side wall, seen from the door end'],
        ['code' => 'F', 'name' => 'Front',           'description' => 'Front end, opposite the doors'],
        ['code' => 'D', 'name' => 'Door',            'description' => 'Door end'],
        ['code' => 'T', 'name' => 'Roof',            'description' => 'Roof / top'],
        ['code' => 'B', 'name' => 'Floor',           'description' => 'Bottom / floor face'],
        ['code' => 'U', 'name' => 'Underside',       'description' => 'Understructure: cross members, fork pockets, tunnel'],
        ['code' => 'I', 'name' => 'Interior',        'description' => 'Container interior'],
        ['code' => 'E', 'name' => 'Exterior',        'description' => 'Container exterior'],
        ['code' => 'X', 'name' => 'Whole Container', 'description' => 'The whole container (e.g. washing, remarking)'],
    ];

    private const MATERIAL = [
        ['code' => 'STP', 'name' => 'Steel Plate',      'description' => 'Mild steel plate'],
        ['code' => 'COR', 'name' => 'Corrugated Steel', 'description' => 'Corrugated side wall panel'],
        ['code' => 'ALS', 'name' => 'Aluminium Sheet',  'description' => 'Aluminium sheet / plate'],
        ['code' => 'FLB', 'name' => 'Floor Board',      'description' => 'Bamboo / hardwood floor board'],
        ['code' => 'SLR', 'name' => 'Seal Rubber',      'description' => 'Door rubber seal strip'],
        ['code' => 'PNT', 'name' => 'Paint',            'description' => 'Primer + top coat'],
        ['code' => 'ELT', 'name' => 'Electrode',        'description' => 'Welding electrode / rod'],
        ['code' => 'HNG', 'name' => 'Hinge Assembly',   'description' => 'Hinge set (pin + bracket)'],
        ['code' => 'LKR', 'name' => 'Locking Rod Set',  'description' => 'Complete locking rod bar'],
        ['code' => 'BLT', 'name' => 'Bolts & Rivets',   'description' => 'Fastener hardware'],
    ];

    private const RESPONSIBILITY = [
        ['code' => 'OWN', 'name' => 'Owner',          'description' => 'Container owner responsible'],
        ['code' => 'OPR', 'name' => 'Operator',       'description' => 'Operator / lessee responsible'],
        ['code' => 'LSE', 'name' => 'Lessee',         'description' => 'Current lessee responsible'],
        ['code' => '3PY', 'name' => 'Third Party',    'description' => 'Third party caused damage'],
        ['code' => 'CRG', 'name' => 'Cargo Damage',   'description' => 'Damage caused by cargo'],
        ['code' => 'UNK', 'name' => 'Unknown',        'description' => 'Responsibility undetermined'],
        ['code' => 'N/A', 'name' => 'Not Applicable', 'description' => 'Responsibility not applicable'],
    ];

    public function run(): void
    {
        static::seedLocationFaces();

        foreach (['material' => self::MATERIAL, 'responsibility' => self::RESPONSIBILITY] as $type => $rows) {
            foreach ($rows as $order => $row) {
                MrCode::updateOrCreate(['type' => $type, 'code' => $row['code']],
                    $row + ['is_active' => true, 'sort_order' => $order + 1]);
            }
        }

        $report = (new IiclCodeImporter())->import(activateNew: true);

        $this->command?->info(sprintf('M&R codes: %d location faces; IICL created %s; %d unchanged.',
            count(self::LOCATION_FACES),
            collect($report['created'])->map(fn ($n, $t) => "{$t} {$n}")->implode(', ') ?: 'none',
            $report['unchanged']));
        foreach ($report['collisions'] as $line) {
            $this->command?->warn("  Left alone (run mr-codes:align-cedex): {$line}");
        }
    }

    /**
     * The ten faces, active, in the order the pickers show them. Flagged as
     * standard codes (revision = IICL's location guide), so the masters screen
     * protects their code like an IICL code's.
     */
    public static function seedLocationFaces(): void
    {
        foreach (self::LOCATION_FACES as $order => $row) {
            MrCode::updateOrCreate(['type' => 'location', 'code' => $row['code']],
                $row + ['is_active' => true, 'is_iicl' => true, 'iicl_revision' => '2026-04-05', 'sort_order' => $order + 1]);
        }
    }
}
