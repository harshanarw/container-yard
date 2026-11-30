<?php

namespace App\Services\Demo;

use App\Models\ChargeCode;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\CustomerType;
use App\Models\EquipmentType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The demo's master data: wipes the old demo's containers, customers, their
 * tariffs and drivers, then creates a fresh, consistent set (fictional Sri
 * Lankan parties, e-mail on example.com so nothing is ever deliverable).
 * Masters carry no workflow side effects, so they are written directly; every
 * transaction is made through the screens (DemoScenario).
 */
final class DemoMasters
{
    /** code => [name, types, role, owner prefix, city] */
    public const PARTIES = [
        // Shipping lines whose boxes the yard stores (owner prefix for their containers).
        'LOL' => ['Lanka Ocean Lines (Pvt) Ltd',              ['Shipping Line', 'Main Line'],     'line',        'LOLU', 'Colombo 01'],
        'SSA' => ['Serendib Shipping Agencies (Pvt) Ltd',     ['Shipping Line', 'Local Agent'],   'line',        'SSAU', 'Colombo 03'],
        'CCL' => ['Ceylon Container Line (Pvt) Ltd',          ['Shipping Line', 'Feeder Line'],   'line',        'CCLU', 'Colombo 02'],
        'IMA' => ['Indus Maritime Agencies Lanka (Pvt) Ltd',  ['Shipping Line', 'Local Agent'],   'line',        'IMAU', 'Colombo 03'],
        'BHS' => ['Blue Harbour Shipping (Pvt) Ltd',          ['Shipping Line', 'NVOCC'],         'line',        'BHSU', 'Colombo 15'],
        'PGC' => ['Pearl Gulf Container Services (Pvt) Ltd',  ['Shipping Line', 'Container Operator'], 'line',   'PGCU', 'Colombo 01'],
        // Lessor: the yard leases boxes in from it (On-Hire In).
        'GBL' => ['Global Box Leasing Lanka (Pvt) Ltd',       ['Container Operator'],             'lessor',      'GBLU', 'Colombo 02'],
        // Hauliers at the gate.
        'KTR' => ['Kelani Transport (Pvt) Ltd',               ['Transporter'],                    'transporter', null,   'Kelaniya'],
        'SHS' => ['Southern Haulage Services (Pvt) Ltd',      ['Transporter'],                    'transporter', null,   'Galle'],
        'CPM' => ['Colombo Prime Movers (Pvt) Ltd',           ['Transporter'],                    'transporter', null,   'Wattala'],
        // Customers who rent boxes from the yard (Rent Out) or ship cargo.
        'RUE' => ['Ruhuna Exports (Pvt) Ltd',                 ['Shipper'],                        'renter',      null,   'Matara'],
        'HCT' => ['Hill Country Tea Exporters (Pvt) Ltd',     ['Shipper'],                        'renter',      null,   'Kandy'],
        'WGA' => ['Wayamba Garments (Pvt) Ltd',               ['Shipper', 'Consignee'],           'renter',      null,   'Kurunegala'],
        // The yard itself: owner of the yard's own boxes, holder of leased-in ones.
        'GSY' => ['Gensoft Yard Operations',                  ['Internal'],                       'internal',    'GSYU', 'Colombo 05'],
    ];

    /** Storage per day (USD) by equipment type code and cargo status; reefers also by mode. */
    private const STORAGE = [
        'GP' => ['empty' => [20 => 3.0, 40 => 5.0, 45 => 6.0], 'laden' => [20 => 6.0, 40 => 9.0, 45 => 10.0]],
        'HC' => ['empty' => [40 => 5.5, 45 => 6.5],            'laden' => [40 => 10.0, 45 => 11.0]],
        'OT' => ['empty' => [20 => 4.0, 40 => 6.5],            'laden' => [20 => 8.0, 40 => 12.0]],
        'FR' => ['empty' => [20 => 4.0, 40 => 6.5],            'laden' => [20 => 8.0, 40 => 12.0]],
        'TK' => ['empty' => [20 => 6.0, 40 => 9.0],            'laden' => [20 => 10.0, 40 => 14.0]],
    ];

    /** Reefer storage per day (USD): [operating, non-operating] by cargo status. */
    private const REEFER = ['empty' => [20 => [6.0, 4.0], 40 => [9.0, 6.0]], 'laden' => [20 => [12.0, 8.0], 40 => [16.0, 11.0]]];

    /** Lift on / off (USD) by size and cargo status. */
    private const LIFT = ['empty' => [20 => 25, 40 => 38, 45 => 42], 'laden' => [20 => 35, 40 => 52, 45 => 58]];

    /** Free days per line (the yard's contracts differ). */
    private const FREE_DAYS = ['LOL' => 7, 'SSA' => 5, 'CCL' => 7, 'IMA' => 10, 'BHS' => 5, 'PGC' => 7, 'GBL' => 0];

    public function __construct(private \Closure $say) {}

    /** Delete the old demo's containers, customers, their tariffs and drivers. */
    public function wipe(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            foreach ([
                'storage_master_details', 'storage_master_headers', 'handling_tariff_rates', 'handling_tariffs',
                'mr_tariff_customer_rates', 'customer_customer_type', 'customer_email_contacts',
                'containers', 'drivers', 'exchange_rates',
            ] as $t) {
                if (Schema::hasTable($t)) {
                    DB::table($t)->delete();
                }
            }
            // Customer-specific M&R tariffs go with their customer; the standard one stays.
            $own = DB::table('mr_tariff_headers')->whereNotNull('customer_id')->pluck('id');
            foreach (['mr_tariff_slabs', 'mr_tariff_items', 'mr_tariff_rules'] as $t) {
                if (Schema::hasTable($t) && Schema::hasColumn($t, 'mr_tariff_header_id')) {
                    DB::table($t)->whereIn('mr_tariff_header_id', $own)->delete();
                }
            }
            DB::table('mr_tariff_headers')->whereIn('id', $own)->delete();
            DB::table('users')->update(['customer_id' => null]);
            DB::table('company_settings')->update(['internal_customer_id' => null]);
            DB::table('customers')->delete();
            DB::table('yard_locations')->update(['container_id' => null, 'status' => 'empty']);
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        CompanySetting::flushCache();
        ($this->say)('Old customers, containers, tariffs and drivers removed.');
    }

    /** Switch the M&R codes to IICL / CEDEX (nothing uses the old codes after the reset). */
    public function mrCodes(): void
    {
        if (DB::table('mr_codes')->where('is_iicl', true)->where('is_active', false)->exists()
            || DB::table('mr_codes')->where('is_iicl', false)->whereIn('type', ['component', 'damage', 'repair'])->exists()) {
            $this->artisan('mr-codes:align-cedex', ['--fix' => true]);
        }
        foreach (['MrCodeChargeMappingSeeder', 'RepairCategoryMappingSeeder', 'DamageAssessmentRuleSeeder'] as $seeder) {
            $this->artisan('db:seed', ['--class' => $seeder, '--force' => true]);
        }
        // The yard's tariff, with the default labour rate. Valid from
        // before the demo starts, because its days are played in the past.
        $this->artisan('mr-tariff:import', ['--fix' => true, '--from' => '2026-01-01']);
        ($this->say)('M&R on IICL / CEDEX: ' . DB::table('damage_assessment_rules')->count() . ' rules, '
            . DB::table('mr_tariff_items')->where('is_active', true)->count() . ' tariff items in use.');
    }

    /** @return array<string, Customer> by code */
    public function customers(): array
    {
        $types = CustomerType::pluck('id', 'name');
        $out = [];
        $i = 0;
        foreach (self::PARTIES as $code => [$name, $typeNames, $role, $prefix, $city]) {
            $i++;
            $c = Customer::create([
                'code'           => $code,
                'name'           => $name,
                'registration_no' => 'PV ' . (100000 + $i * 7919 % 90000),
                'tin_number'     => (string) (114000000 + $i * 104729 % 900000),
                'address'        => (10 + $i * 7) . ', ' . ['Galle Road', 'York Street', 'Baseline Road', 'Duke Street', 'Negombo Road', 'Station Road'][$i % 6],
                'city'           => $city,
                'country'        => 'Sri Lanka',
                'contact_person' => ['Nuwan Perera', 'Chamari Silva', 'Ruwan Jayasuriya', 'Dinesh Fernando', 'Ishara Gunawardena', 'Thilini Rajapaksa', 'Asanka Herath'][$i % 7],
                'designation'    => $role === 'transporter' ? 'Fleet Manager' : ($role === 'renter' ? 'Logistics Manager' : 'Equipment Controller'),
                'phone_office'   => '+94 11 2' . str_pad((string) (300000 + $i * 4513 % 600000), 6, '0'),
                'phone_mobile'   => '+94 77 ' . str_pad((string) (1000000 + $i * 86311 % 8000000), 7, '0'),
                'email'          => strtolower($code) . '.ops@example.com',
                'currency'       => in_array($role, ['line', 'lessor'], true) ? 'USD' : 'LKR',
                'credit_limit'   => match ($role) { 'line' => 25000000, 'lessor' => 0, 'renter' => 3000000, default => 1000000 },
                'payment_terms'  => match ($role) { 'line' => 'net30', 'renter' => 'net15', default => 'cod' },
                'ap_payment_terms' => $role === 'lessor' ? 'net30' : null,
                'status'         => 'active',
                'contract_start' => '2026-01-01',
                'contract_end'   => '2026-12-31',
                'email_notifications' => in_array($role, ['line', 'renter'], true),
                'tax_exempt'     => false,
            ]);
            $c->types()->sync(collect($typeNames)->map(fn ($t) => $types[$t] ?? null)->filter()->values()->all());
            $out[$code] = $c;
        }

        DB::table('company_settings')->update(['internal_customer_id' => $out['GSY']->id]);
        CompanySetting::flushCache();
        ($this->say)(count($out) . ' customers created; internal customer: ' . $out['GSY']->name . '.');

        return $out;
    }

    /** Storage and handling tariffs for each line (and the lessor), and USD -> LKR rates. */
    public function tariffs(array $customers, Carbon $from): void
    {
        $storageCode = ChargeCode::where('code', 'STC')->value('id');
        $liftCode    = ChargeCode::where('code', 'LOLO')->value('id');
        $types       = EquipmentType::where('is_active', true)->get();
        $now         = now();

        foreach (self::FREE_DAYS as $code => $free) {
            $c = $customers[$code];
            // Each line's contract has its own margin on the yard's base rates.
            $factor = 1 + (crc32($code) % 15) / 100;

            $header = DB::table('storage_master_headers')->insertGetId([
                'customer_id' => $c->id, 'default_free_days' => $free, 'valid_from' => '2026-01-01',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($types as $t) {
                $size = (int) $t->size;
                foreach (['empty', 'laden'] as $cargo) {
                    if ($t->isReefer()) {
                        foreach (['operating' => 0, 'non_operating' => 1] as $mode => $k) {
                            $base = self::REEFER[$cargo][$size >= 40 ? 40 : 20][$k];
                            DB::table('storage_master_details')->insert([
                                'storage_master_header_id' => $header, 'equipment_type_id' => $t->id, 'cargo_status' => $cargo,
                                'reefer_mode' => $mode, 'storage_rate' => round($base * $factor, 2), 'currency' => 'USD',
                                'charge_code_id' => $storageCode, 'created_at' => $now, 'updated_at' => $now,
                            ]);
                        }
                        continue;
                    }
                    $base = self::STORAGE[$t->type_code][$cargo][$size] ?? null;
                    if ($base === null) {
                        continue;
                    }
                    DB::table('storage_master_details')->insert([
                        'storage_master_header_id' => $header, 'equipment_type_id' => $t->id, 'cargo_status' => $cargo,
                        'reefer_mode' => null, 'storage_rate' => round($base * $factor, 2), 'currency' => 'USD',
                        'charge_code_id' => $storageCode, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            $tariff = DB::table('handling_tariffs')->insertGetId([
                'shipping_line_id' => $c->id, 'valid_from' => '2026-01-01', 'is_active' => true,
                'notes' => 'Lift on / lift off, 2026 contract.', 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (self::LIFT as $cargo => $sizes) {
                foreach ($sizes as $size => $rate) {
                    $r = round($rate * $factor, 2);
                    DB::table('handling_tariff_rates')->insert([
                        'handling_tariff_id' => $tariff, 'container_size' => (string) $size, 'cargo_status' => $cargo,
                        'lift_off_rate' => $r, 'lift_on_rate' => $r, 'currency' => 'USD', 'charge_code_id' => $liftCode,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        // A USD -> LKR rate for every day of the demo, drifting gently.
        for ($d = $from->copy()->subDays(7), $i = 0; $d->lte(now()); $d->addDay(), $i++) {
            DB::table('exchange_rates')->insert([
                'rate_date' => $d->toDateString(), 'from_currency_code' => 'USD', 'to_currency_code' => 'LKR',
                'rate' => round(299.5 + 4 * sin($i / 11) + ($i % 7) * 0.15, 4), 'notes' => 'Demo daily rate',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        ($this->say)('Tariffs: storage and handling for ' . count(self::FREE_DAYS) . ' parties; exchange rates from ' . $from->copy()->subDays(7)->toDateString() . '.');

        // The yard's bank accounts, on the chart's bank GL accounts (receipts post to them).
        DB::table('bank_accounts')->delete();
        $bank = DB::table('banks')->where('name', 'like', 'Commercial Bank%')->value('id') ?? DB::table('banks')->value('id');
        foreach ([['LKR', '1012', 'Current Account - LKR', '1000452318'], ['USD', '1013', 'Foreign Currency Account - USD', '8000196524']] as [$cur, $gl, $name, $no]) {
            DB::table('bank_accounts')->insert([
                'account_name' => $name, 'bank_id' => $bank, 'bank_name' => DB::table('banks')->where('id', $bank)->value('name') ?? 'Bank',
                'account_number' => $no, 'currency' => $cur, 'gl_account_id' => DB::table('accounts')->where('code', $gl)->value('id'),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function artisan(string $command, array $args): void
    {
        $code = Artisan::call($command, $args);
        if ($code !== 0) {
            throw new DemoStepFailed("{$command} failed: " . trim(Artisan::output()));
        }
    }
}
