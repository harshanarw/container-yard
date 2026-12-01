<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Survey;
use App\Models\MrCode;
use Tests\Support\FeatureTestCase;

/**
 * The seeded M&R masters are IICL / CEDEX (docs/mr-cedex-plan.md): the ten
 * ISO 9897 location faces, the IICL component, damage and repair codes, all
 * active, and none of the yard's old codes. A survey's IICL repair code maps
 * to the right estimate repair type on import.
 */
class MrCodeCatalogTest extends FeatureTestCase
{
    public function test_locations_are_the_ten_iso_faces(): void
    {
        $faces = MrCode::where('type', 'location')->where('is_active', true)->orderBy('sort_order')->pluck('name', 'code')->all();

        $this->assertSame(['L', 'R', 'F', 'D', 'T', 'B', 'U', 'I', 'E', 'X'], array_keys($faces));
        $this->assertSame('Floor', $faces['B']);
        $this->assertSame('Underside', $faces['U']);
    }

    public function test_component_damage_and_repair_are_iicl_only(): void
    {
        foreach (['component', 'damage', 'repair'] as $type) {
            $this->assertSame(0, MrCode::where('type', $type)->where('is_iicl', false)->count(), "{$type}: no yard codes left");
            $this->assertSame(0, MrCode::where('type', $type)->where('is_active', false)->count(), "{$type}: all IICL codes active");
        }

        $this->assertDatabaseHas('mr_codes', ['type' => 'damage', 'code' => 'CO', 'name' => 'Corroded / Rusty']);
        $this->assertDatabaseHas('mr_codes', ['type' => 'repair', 'code' => 'SN', 'name' => 'Section']);
        // IICL's own FLB ("Laminated planks"), not the yard's old "Floor Board".
        $this->assertDatabaseHas('mr_codes', ['type' => 'component', 'code' => 'FLB', 'name' => 'Laminated planks', 'is_iicl' => true]);
        foreach (['DEN', 'RST', 'RPL', 'PNL'] as $old) {
            $this->assertDatabaseMissing('mr_codes', ['code' => $old, 'is_iicl' => false, 'type' => $old === 'PNL' ? 'component' : ($old === 'RPL' ? 'repair' : 'damage')]);
        }
    }

    public function test_the_yards_own_materials_and_responsibilities_are_kept(): void
    {
        $this->assertDatabaseHas('mr_codes', ['type' => 'material', 'code' => 'STP']);
        $this->assertDatabaseHas('mr_codes', ['type' => 'responsibility', 'code' => 'CRG', 'is_iicl' => false]);
    }

    public function test_import_maps_an_iicl_repair_code_to_the_right_estimate_type(): void
    {
        $this->actingAsSystemAdmin();

        $customer  = Customer::factory()->create();
        $container = Container::factory()->create([
            'customer_id' => $customer->id, 'size' => '40', 'type_code' => 'HC',
        ]);
        $survey = Survey::create([
            'survey_no'   => 'INQ-MRC1',
            'container_id' => $container->id,
            'container_no' => $container->container_no,
            'size'         => $container->size,
            'type_code'    => $container->type_code,
            'customer_id'  => $customer->id,
            'survey_type' => 'damage_survey',
            'status'       => 'open',
            'priority'     => 'normal',
        ]);

        $code = fn (string $type, string $c) => MrCode::where('type', $type)->where('code', $c)->value('id');
        $sn   = $code('repair', 'SN');

        Damage::create([
            'survey_id'        => $survey->id,
            'location_code_id'  => $code('location', 'L'),
            'component_code_id' => $code('component', 'PAA'),
            'damage_code_id'    => $code('damage', 'CK'),
            'repair_code_id'    => $sn,
            'severity'          => 'moderate',
            'quantity'          => 1,
        ]);

        $res = $this->getJson(route('estimates.import-damages', $survey) . '?container_size=40&currency=USD&exchange_rate=1');
        $res->assertOk();

        $line = collect($res->json('lines'))->firstWhere('repair_code_id', $sn);
        $this->assertNotNull($line, 'Imported line for the Section damage was not found.');
        $this->assertSame('weld', $line['repair_type'], 'Section (SN) must map to the weld repair_type.');
    }

    /** A face is the whole face in the CEDEX string: L → LXXX. */
    public function test_the_cedex_string_writes_a_face_as_four_characters(): void
    {
        $code = fn (string $type, string $c) => MrCode::where('type', $type)->where('code', $c)->value('id');

        $damage = new Damage([
            'location_code_id'  => $code('location', 'D'),
            'component_code_id' => $code('component', 'PAA'),
            'damage_code_id'    => $code('damage', 'DT'),
            'repair_code_id'    => $code('repair', 'GS'),
        ]);

        $this->assertSame('DXXX/PAA/DT/GS', $damage->buildCedexCode());
    }
}
