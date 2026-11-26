<?php

namespace Tests\Feature\Repair;

use Tests\Support\FeatureTestCase;

/**
 * The "Pull From Assessment Rules" search finds rules by the damage name, on
 * the IICL codes: "Corroded" and its synonym "Rust" (IICL `CO` "Corroded /
 * Rusty") both find the corrosion rules.
 */
class AssessmentRuleSearchTest extends FeatureTestCase
{
    public function test_search_finds_corrosion_rules(): void
    {
        $this->actingAsSystemAdmin();

        $res = $this->getJson(route('masters.damage-assessment-rules.search', ['q' => 'Corroded']));
        $res->assertOk();

        $rules = collect($res->json('rules'));
        $this->assertNotEmpty($rules, 'Searching "Corroded" should return the CO rules.');
        $this->assertTrue($rules->every(fn ($r) => $r['damage_code'] === 'CO'));
        $this->assertTrue($rules->contains(fn ($r) => str_contains($r['name'], 'Corroded')));
    }

    public function test_search_finds_them_by_the_rust_synonym(): void
    {
        $this->actingAsSystemAdmin();

        $res = $this->getJson(route('masters.damage-assessment-rules.search', ['q' => 'Rust']));
        $res->assertOk();

        $rules = collect($res->json('rules'));
        $this->assertNotEmpty($rules, 'Searching "Rust" should return the corrosion rules.');
        $this->assertTrue($rules->contains(fn ($r) => $r['damage_code'] === 'CO'));
    }
}
