<?php

namespace Tests\Feature\System;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Tests\Support\FeatureTestCase;

/**
 * demo:build rebuilds a demonstration database (clears every transaction,
 * customer and container), so it must refuse anything not named as a demo
 * database. The reset it relies on (cyms:reset-transactions) covers the hire,
 * transfer, hold and booking tables added after it was written.
 *
 * The real reset is not run here: its ALTER TABLE statements would commit
 * the test's rollback transaction.
 */
class DemoBuildCommandTest extends FeatureTestCase
{
    public function test_it_refuses_a_database_that_is_not_a_demo(): void
    {
        $this->assertStringNotContainsString('demo', strtolower(DB::getDatabaseName()), 'Precondition: the testing database is not a demo one.');
        Customer::factory()->create();
        $customers = Customer::count();

        $this->artisan('demo:build --force')
            ->expectsOutputToContain('is not a demo database')
            ->assertFailed();

        $this->assertSame($customers, Customer::count(), 'Nothing was cleared.');
    }

    public function test_the_reset_lists_the_tables_added_since_it_was_written(): void
    {
        $run = $this->artisan('cyms:reset-transactions --dry-run');
        foreach (['lessor_on_hires', 'hire_rate_tiers', 'cargo_transfers', 'container_holds', 'container_bookings',
                  'general_invoices', 'ot_receipts', 'reefer_pti_inspections', 'gate_check_reviews'] as $table) {
            $run->expectsOutputToContain($table);
        }
        $run->expectsOutputToContain('company / user / customer files kept')
            ->expectsOutputToContain('Dry run - nothing was changed.')
            ->assertSuccessful();
    }
}
