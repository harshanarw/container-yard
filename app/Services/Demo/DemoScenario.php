<?php

namespace App\Services\Demo;

use App\Models\Container;
use App\Models\Customer;
use App\Models\EquipmentType;
use App\Models\User;
use App\Models\YardJobType;
use App\Models\Estimate;
use App\Models\GateMovement;
use App\Models\RepairInvoice;
use App\Models\Survey;
use App\Models\WorkOrder;
use App\Models\YardLocation;
use App\Support\CedexLocation;
use App\Support\ContainerNumbers;
use App\Support\Iso6346;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The demo's story, from the first day to today: boxes arriving and leaving,
 * and (in later stages) surveys, repairs, reefers, hire and billing. Planned
 * up front from a fixed seed, so a rebuild gives the same yard, then played
 * day by day through the screens (DemoClient), each step at its own moment.
 */
final class DemoScenario
{
    /** Share of boxes by line. */
    private const LINES = ['LOL' => 30, 'SSA' => 20, 'CCL' => 15, 'IMA' => 15, 'BHS' => 10, 'PGC' => 10];

    /** Equipment mix: [type code, size, weight]. */
    private const MIX = [['GP', '20', 33], ['GP', '40', 18], ['HC', '40', 24], ['RF', '40', 10], ['RF', '20', 3],
                         ['RH', '40', 5], ['OT', '20', 3], ['OT', '40', 2], ['FR', '40', 2]];

    private const DRIVERS = [
        ['Sunil Bandara', '197812345671'], ['Chaminda Kumara', '198023456782'], ['Nimal Rathnayake', '197534567893'],
        ['Pradeep Wijesinghe', '198545678904'], ['Ajith Senanayake', '197956789015'], ['Mahesh Dissanayake', '198867890126'],
        ['Lalith Gamage', '197278901237'], ['Ruwan Pathirana', '199089012348'], ['Kamal Abeysekara', '198390123459'],
        ['Saman Weerasinghe', '197701234560'], ['Upul Karunaratne', '198612345672'], ['Janaka Ekanayake', '199123456783'],
        ['Nalin Hettiarachchi', '198434567894'], ['Dammika Herath', '197645678905'], ['Asela Mendis', '199256789016'],
        ['Tharanga Silva', '198767890127'], ['Gamini Jayawardena', '197178901238'], ['Roshan Fonseka', '198989012349'],
        ['Indika Samarasinghe', '199390123450'], ['Suresh Kumarasinghe', '198101234561'],
    ];

    private const PLATES = ['WP LB-', 'WP LE-', 'WP LD-', 'WP LG-', 'SP LA-', 'CP LB-', 'NW LC-'];

    private const VESSELS = ['MV Kelani Star', 'MV Lanka Pride', 'MV Ocean Serene', 'MV Indus Bay', 'MV Pearl Voyager', 'MV Harbour Spirit'];

    /** @var list<array{0: Carbon, 1: int, 2: string, 3: \Closure}> */
    private array $events = [];

    /** @var array<string, array> box number => plan */
    private array $boxes = [];

    private int $seq = 0;

    private array $done = [];

    /** Records made while playing, by visit (survey, estimate, work orders...). */
    private array $state = [];

    private array $rulePool = [];

    private array $memory = [];

    /** Common components per IICL family, weighted. */
    private const COMPONENTS = [
        'DV' => ['PAA' => 30, 'FPP' => 10, 'FLB' => 8, 'CPA' => 8, 'RLA' => 8, 'CMA' => 6, 'GTA' => 6, 'LBR' => 5,
                 'DSB' => 4, 'FLA' => 4, 'HGB' => 3, 'RCG' => 3, 'CPO' => 3, 'VRA' => 2],
        'RB' => ['PAA' => 20, 'TFA' => 12, 'PIC' => 10, 'POC' => 10, 'GIN' => 8, 'CPA' => 6, 'RLA' => 6, 'TFF' => 6, 'GTO' => 5, 'PSL' => 5],
        'RM' => ['CPU' => 8, 'ASY' => 5, 'MKS' => 8, 'MVS' => 8, 'CSK' => 8, 'CSV' => 6, 'GLK' => 10, 'GLI' => 8,
                 'DRF' => 6, 'CDP' => 8, 'BCA' => 6, 'HVC' => 5],
    ];

    /** Repairs, weighted (straighten and replace are the everyday ones). */
    private const REPAIRS = ['GS' => 10, 'RP' => 8, 'PT' => 6, 'SN' => 5, 'WD' => 5, 'SE' => 4, 'IT' => 3, 'RS' => 3,
                             'GW' => 3, 'RE' => 3, 'CC' => 2, 'RR' => 2, 'TC' => 2, 'CH' => 2, 'FT' => 2];

    /** Faces a multi-face component is usually damaged on. */
    private const FACES_FOR = ['PAA' => ['L', 'R', 'L', 'R', 'T'], 'POC' => ['L', 'R'], 'PIC' => ['L', 'R'], 'CPA' => ['L', 'R'],
                               'RLA' => ['L', 'R', 'T'], 'CPO' => ['L', 'R'], 'VRA' => ['L', 'R'], 'PSL' => ['L', 'R'], 'CMA' => ['U']];

    /** This line gets one repair invoice a month; every other customer gets one for each estimate. */
    private static function consolidatedLine(): string
    {
        return (string) array_key_first(self::LINES);
    }

    public function __construct(
        private DemoClient $client,
        private array $customers,
        private array $users,
        private Carbon $from,
        private Carbon $to,
        private int $boxCount,
        private \Closure $say,
    ) {}

    // ── Planning ────────────────────────────────────────────────────────────

    public function plan(int $seed): void
    {
        mt_srand($seed);
        $types = EquipmentType::where('is_active', true)->get();
        $days  = $this->from->diffInDays($this->to);
        $used  = [];

        for ($i = 0; $i < $this->boxCount; $i++) {
            $line = $this->pick(self::LINES);
            [$code, $size] = $this->pickMix();
            $eq = $types->first(fn ($t) => $t->type_code === $code && (string) $t->size === $size);

            $no = $this->containerNo(DemoMasters::PARTIES[$line][3], $used);
            $reefer = $eq->isReefer();
            $laden  = $reefer ? mt_rand(1, 100) <= 70 : mt_rand(1, 100) <= 28;

            // Arrivals spread over the period, a little busier in the later months.
            // A busy opening week (the yard's stock on day one), then steady arrivals.
            $day = mt_rand(1, 100) <= 14 ? mt_rand(0, 6) : (int) floor($days * (mt_rand(0, 1000) / 1000) ** 0.85);
            $in  = $this->from->copy()->addDays(min($day, $days - 1))->setTime(mt_rand(7, 17), mt_rand(0, 59));
            $stay = $laden ? mt_rand(2, 18) : (int) round(3 + 45 * (mt_rand(0, 1000) / 1000) ** 1.6);
            $out  = $in->copy()->addDays($stay)->setTime(mt_rand(7, 18), mt_rand(0, 59));

            $cargo = $laden ? 'laden' : 'empty';
            $mr = $this->mrProfile($cargo);
            $this->boxes[$no] = [
                'no' => $no, 'line' => $line, 'eq' => $eq, 'reefer' => $reefer,
                'cargo' => $cargo, 'mr' => $mr,
                'mode'  => $reefer ? ($laden || mt_rand(1, 100) <= 20 ? 'operating' : 'non_operating') : null,
                'in' => $in, 'out' => $this->stayFor($mr, $in, $out->lt($this->to) ? $out : null),
                'seal' => $laden ? strtoupper(substr($line, 0, 2)) . mt_rand(1000000, 9999999) : null,
            ];
        }

        // Some boxes come back for a second visit after leaving empty.
        $repeat = 0;
        foreach ($this->boxes as $no => $b) {
            if ($repeat >= (int) round($this->boxCount * 0.12) || ! $b['out'] || $b['cargo'] !== 'empty') {
                continue;
            }
            $back = $b['out']->copy()->addDays(mt_rand(6, 20))->setTime(mt_rand(7, 17), mt_rand(0, 59));
            if ($back->gte($this->to->copy()->subDay())) {
                continue;
            }
            $stay = mt_rand(3, 25);
            $leave = $back->copy()->addDays($stay)->setTime(mt_rand(7, 18), mt_rand(0, 59));
            $mr = $this->mrProfile('empty');
            $this->boxes[$no]['second'] = ['in' => $back, 'mr' => $mr, 'out' => $this->stayFor($mr, $back, $leave->lt($this->to) ? $leave : null)];
            $repeat++;
        }

        foreach ($this->boxes as $no => $b) {
            $left = $this->planVisit($b, $b['in'], $b['out'], $b['cargo'], $b['seal'], $b['mr']);
            // The second visit only if the first really ended before it (M&R can hold a box).
            if (isset($b['second']) && $left && $left->copy()->addDay()->lt($b['second']['in'])) {
                $this->planVisit($b, $b['second']['in'], $b['second']['out'], 'empty', null, $b['second']['mr']);
            } elseif (isset($b['second'])) {
                $repeat--;
                unset($this->boxes[$no]['second']);
            }
        }
        $this->planHire($used);
        $this->planBilling();

        ($this->say)(sprintf('Planned %d boxes (%d second visits), %d steps.', count($this->boxes), $repeat, count($this->events)));
    }

    /** M&R on an empty arrival: no survey, a clean one, or damage to repair. */
    private function mrProfile(string $cargo): ?string
    {
        if ($cargo !== 'empty') {
            return null;
        }
        $r = mt_rand(1, 100);

        return $r <= 18 ? null : ($r <= 52 ? 'clean' : 'damaged');
    }

    /** A damaged box stays long enough to estimate, approve and repair before it leaves. */
    private function stayFor(?string $mr, Carbon $in, ?Carbon $out): ?Carbon
    {
        if ($mr !== 'damaged' || ! $out || $in->diffInDays($out) >= 16) {
            return $out;
        }
        $out = $in->copy()->addDays(mt_rand(16, 24))->setTime(mt_rand(8, 17), mt_rand(0, 59));

        return $out->lt($this->to) ? $out : null;
    }

    /** Plans one stay; returns when it really ends (null: still in the yard). */
    private function planVisit(array $b, Carbon $in, ?Carbon $out, string $cargo, ?string $seal, ?string $mr): ?Carbon
    {
        $key = $b['no'] . '#' . $in->format('md');

        $this->at($in, 10, "gate-in {$key}", fn () => $this->gateIn($b, $cargo, $seal, $mr === 'damaged'));
        if ($mr) {
            $out = $this->planMr($b, $key, $in, $out, $mr);
        }
        if ($b['reefer'] && $cargo === 'laden') {
            $this->planReefer($b, $key, $in, $out);
        }
        if ($out) {
            $this->at($out, 50, "gate-out {$key}", fn () => $this->gateOut($b, $cargo, $seal));
        }

        return $out;
    }

    /** A laden reefer is plugged in after arrival, its temperature logged, and unplugged before it leaves. */
    private function planReefer(array $b, string $key, Carbon $in, ?Carbon $out): void
    {
        $setPoint = [-18.0, -18.0, -20.0, -25.0, 2.0, 4.0, 13.0][mt_rand(0, 6)];
        $plugIn = $in->copy()->addMinutes(mt_rand(30, 120));
        $end = $out ? $out->copy()->subMinutes(mt_rand(60, 180)) : $this->to->copy();
        if (! $plugIn->lt($end)) {
            return;
        }
        $this->at($plugIn, 15, "plug-in {$key}", fn () => $this->plugIn($b, $key, $setPoint));
        for ($t = $plugIn->copy()->addDays(mt_rand(1, 2))->setTime(mt_rand(8, 10), mt_rand(0, 59)), $n = 0; $t->lt($end) && $n < 10; $t->addDays(mt_rand(1, 3)), $n++) {
            $log = $t->copy();
            $this->at($log, 16, "temp log {$key} {$n}", fn () => $this->tempLog($key, $setPoint));
        }
        if ($out) {
            $this->at($end, 45, "plug-out {$key}", fn () => $this->client->as($this->users['supervisor'])
                ->post('yard.reefer.store-plug-out', ['plug_out_at' => now()->format('Y-m-d H:i'), 'notes' => 'Unplugged for release.'],
                    ['plugSession' => $this->state[$key]['plug']]));
        }
    }

    private function plugIn(array $b, string $key, float $setPoint): void
    {
        $session = \App\Models\ReeferPlugSession::where('container_id', ContainerNumbers::find($b['no'])->id)->latest('id')->firstOrFail();
        $this->state[$key]['plug'] = $session->id;
        $this->client->as($this->users['supervisor'])->post('yard.reefer.store-plug-in', [
            'plug_in_at' => now()->format('Y-m-d H:i'), 'service_type' => 'long_term',
            'set_temperature' => $setPoint, 'notes' => 'Plugged in on arrival.',
        ], ['plugSession' => $session->id]);
    }

    private function tempLog(string $key, float $setPoint): void
    {
        $drift = fn () => mt_rand(-8, 8) / 10;
        $this->client->as($this->users['supervisor'])->post('yard.reefer.temp-log.store', [
            'logged_at' => now()->format('Y-m-d H:i'), 'set_temperature' => $setPoint,
            'return_temperature' => $setPoint + 1.5 + $drift(), 'supply_temperature' => $setPoint - 0.5 + $drift(),
            'humidity_pct' => $setPoint > 0 ? mt_rand(80, 92) : null, 'notes' => null,
        ], ['plugSession' => $this->state[$key]['plug']]);
    }

    // ── Billing: month-end storage & handling, issue, receipts ──────────────

    private function planBilling(): void
    {
        $lines = array_merge(array_keys(self::LINES), ['GBL']);
        for ($m = $this->from->copy()->startOfMonth(); $m->copy()->endOfMonth()->lt($this->to); $m->addMonth()) {
            $from = $m->copy()->startOfMonth();
            $to   = $m->copy()->endOfMonth();
            foreach ($lines as $i => $line) {
                $at = $to->copy()->addDays(2 + $i % 3)->setTime(9 + $i % 6, mt_rand(0, 59));
                if (! $at->lt($this->to)) {
                    continue;
                }
                $key = "sh {$line} " . $m->format('Y-m');
                $this->at($at, 60, "invoice {$key}", fn () => $this->storageHandlingInvoice($key, $line, $from, $to));
                $issue = $at->copy()->addMinutes(mt_rand(30, 150));
                if ($issue->lt($this->to)) {
                    $this->at($issue, 61, "issue {$key}", fn () => $this->issueStorageHandling($key));
                }
                $pay = $issue->copy()->addDays(mt_rand(8, 30))->setTime(mt_rand(9, 15), mt_rand(0, 59));
                if ($pay->lt($this->to) && mt_rand(1, 100) <= 80) {
                    $part = mt_rand(1, 100) <= 15;
                    $this->at($pay, 62, "receipt {$key}", fn () => $this->receipt($key, 'storage-handling', $part));
                }
            }

            $at = $to->copy()->addDays(4)->setTime(11, mt_rand(0, 59));
            if ($at->lt($this->to)) {
                $key = 'repairs ' . self::consolidatedLine() . ' ' . $m->format('Y-m');
                $this->at($at, 60, "invoice {$key}", fn () => $this->consolidatedRepairs($key, $from, $to));
                $pay = $at->copy()->addDays(mt_rand(10, 25));
                if ($pay->lt($this->to)) {
                    $this->at($pay, 62, "receipt {$key}", fn () => $this->receipt($key, 'repair', false));
                }
            }
        }
    }

    /** One invoice for the month's finished repairs. */
    private function consolidatedRepairs(string $key, Carbon $from, Carbon $to): void
    {
        $customer = $this->customers[self::consolidatedLine()];
        $bill     = ['customer_id' => $customer->id, 'invoice_currency' => 'USD', 'period_basis' => 'wo_completed',
                     'period_from' => $from->toDateString(), 'period_to' => $to->toDateString()];
        $found = $this->client->as($this->users['billing'])->json('billing.repair.preview', $bill + ['only_completed_wo' => true]);
        $lines = collect($found['estimates'] ?? [])->flatMap(fn ($e) => array_column($e['lines'], 'estimate_line_item_id'))->all();
        if (! $lines) {
            return;   // nothing finished this month
        }
        $this->client->post('billing.repair.store', $bill + ['invoice_date' => now()->toDateString(), 'line_item_ids' => $lines]);
        $invoice = RepairInvoice::periodic()->where('customer_id', $customer->id)->latest('id')->firstOrFail();
        $this->client->patch('repair-invoices.issue', [], ['invoice' => $invoice->id]);
        $this->state[$key]['invoice'] = $invoice->id;
    }

    private function storageHandlingInvoice(string $key, string $line, Carbon $from, Carbon $to): void
    {
        $customer = $this->customers[$line];
        $rate = (float) DB::table('exchange_rates')->where('from_currency_code', 'USD')->where('to_currency_code', 'LKR')
            ->where('rate_date', '<=', now()->toDateString())->orderByDesc('rate_date')->value('rate');
        $period = ['bill_type' => 'storage_handling', 'shipping_line_id' => $customer->id,
                   'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(),
                   'invoice_currency' => 'LKR', 'exchange_rate' => $rate];

        $preview = $this->client->as($this->users['billing'])->json('billing.storage-handling.preview', $period);
        if (! empty($preview['no_data']) || empty($preview['lines'])) {
            return;   // nothing to bill this month
        }
        $this->client->post('billing.storage-handling.store', $period + [
            'invoice_type'    => 'tax_invoice',
            'invoice_date'    => now()->toDateString(),
            'sscl_percentage' => $preview['sscl_percentage'] ?? 0,
            'vat_percentage'  => $preview['vat_percentage'] ?? 0,
            'notes'           => 'Storage and lift on / off for ' . $from->format('F Y') . '.',
            'lines'           => $preview['lines'],
        ]);
        $this->state[$key]['invoice'] = \App\Models\StorageHandlingInvoice::where('shipping_line_id', $customer->id)->latest('id')->value('id');
    }

    private function issueStorageHandling(string $key): void
    {
        if ($id = $this->state[$key]['invoice'] ?? null) {
            $this->client->as($this->users['billing'])->patch('billing.storage-handling.issue', [], ['storageHandlingInvoice' => $id]);
        }
    }

    private function receipt(string $key, string $type, bool $part): void
    {
        $id = $this->state[$key]['invoice'] ?? null;
        if (! $id) {
            return;
        }
        $alloc = app(\App\Services\Finance\ArAllocationService::class);
        $invoice = $alloc->resolveInvoice($type, $id);
        if (($invoice->status ?? null) === 'draft') {
            return;
        }
        $outstanding = round((float) $alloc->getOutstanding($invoice, $type), 2);
        if ($outstanding <= 0) {
            return;
        }
        $currency = strtoupper((string) ($invoice->invoice_currency ?? $invoice->currency ?? 'LKR'));
        $rate = $currency === 'LKR' ? 1 : (float) DB::table('exchange_rates')->where('from_currency_code', $currency)
            ->where('rate_date', '<=', now()->toDateString())->orderByDesc('rate_date')->value('rate');
        $method = ['bank_transfer', 'bank_transfer', 'cheque', 'online'][mt_rand(0, 3)];

        $this->client->as($this->users['billing'])->post('finance.receipts.receive.store', [
            'customer_id'    => $alloc->getCustomerId($invoice, $type),
            'receipt_date'   => now()->toDateString(),
            'bank_account_id' => DB::table('bank_accounts')->where('currency', $currency)->value('id') ?? DB::table('bank_accounts')->value('id'),
            'currency'       => $currency,
            'exchange_rate'  => $rate ?: 1,
            'payment_method' => $method,
            'cheque_no'      => $method === 'cheque' ? (string) mt_rand(100000, 999999) : null,
            'reference_no'   => $method === 'cheque' ? null : 'TT' . mt_rand(10000000, 99999999),
            'narration'      => 'Payment for ' . $invoice->invoice_no,
            'action'         => 'post',
            'allocations'    => [['type' => $type, 'id' => $id, 'amount' => $part ? round($outstanding * mt_rand(40, 70) / 100, 2) : $outstanding, 'selected' => 1]],
        ]);
    }

    // ── Hire: lease-in from the lessor, rent out, return, off-hire ──────────

    /** Rates: [lessor USD per day, renter LKR per month, renter LKR per day] by size. */
    private const HIRE_RATES = ['20' => [1.8, 28000, 1200], '40' => [2.6, 42000, 1800]];

    private function planHire(array &$used): void
    {
        $types = EquipmentType::where('is_active', true)->get();
        $eqs = [$types->first(fn ($t) => $t->type_code === 'GP' && $t->size == '20'), $types->first(fn ($t) => $t->type_code === 'GP' && $t->size == '40'),
                $types->first(fn ($t) => $t->type_code === 'HC' && $t->size == '40')];
        $renters = ['RUE', 'HCT', 'WGA'];

        // Leased in from the lessor (yard pays), and the yard's own boxes.
        foreach ([['GBL', 10], ['GSY', 6]] as [$owner, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $eq = $eqs[mt_rand(0, 2)];
                $no = $this->containerNo(DemoMasters::PARTIES[$owner][3], $used);
                $b = ['no' => $no, 'line' => $owner, 'eq' => $eq, 'reefer' => false, 'cargo' => 'empty', 'mode' => null, 'mr' => null];
                $this->boxes[$no] = $b + ['hire' => true];
                $key = $no . '#hire';
                $size = (string) $eq->size >= '40' ? '40' : '20';

                $in = $this->from->copy()->addDays(mt_rand(0, 25))->setTime(mt_rand(8, 16), mt_rand(0, 59));
                $this->at($in, 10, "gate-in {$key}", fn () => $this->gateIn($b, 'empty', null));
                $t = $in->copy()->addDays(mt_rand(1, 3))->setTime(10, mt_rand(0, 59));
                if ($owner === 'GBL') {
                    $this->at($t, 30, "lease-in {$key}", fn () => $this->leaseIn($b, $key, $size));
                }

                // One to three lettings, each: rent, release, return (with a survey).
                $lettings = mt_rand(1, 3);
                for ($l = 0; $l < $lettings; $l++) {
                    $rent = $t->copy()->addDays(mt_rand(2, 9))->setTime(mt_rand(9, 15), mt_rand(0, 59));
                    $release = $rent->copy()->addHours(mt_rand(2, 30));
                    $back = $release->copy()->addDays(mt_rand(12, 40))->setTime(mt_rand(8, 17), mt_rand(0, 59));
                    if (! $release->lt($this->to)) {
                        break;
                    }
                    $renter = $renters[mt_rand(0, 2)];
                    $this->at($rent, 31, "rent out {$key} {$l}", fn () => $this->rentOut($b, $key, $renter, $size));
                    $this->at($release, 40, "rental release {$key} {$l}", fn () => $this->gateOut($b, 'empty', null));
                    if (! $back->lt($this->to)) {
                        $t = null;
                        break;
                    }
                    $this->at($back, 10, "rental return {$key} {$l}", fn () => $this->gateIn($b, 'empty', null));
                    $survey = $back->copy()->addHours(mt_rand(2, 6));
                    if ($survey->lt($this->to)) {
                        $this->at($survey, 20, "survey {$key} {$l}", fn () => $this->survey($b, $key . $l, [], false));
                    }
                    $t = $back->copy()->addDay();
                }

                // Some leases end: off-hire to the lessor, and the box goes back.
                if ($t && $owner === 'GBL' && mt_rand(1, 100) <= 40) {
                    $off = $t->copy()->addDays(mt_rand(2, 8))->setTime(10, mt_rand(0, 59));
                    $leave = $off->copy()->addHours(mt_rand(2, 26));
                    if ($leave->lt($this->to)) {
                        $this->at($off, 32, "off-hire {$key}", fn () => $this->offHire($key));
                        $this->at($leave, 50, "off-hire out {$key}", fn () => $this->gateOut($b, 'empty', null, 'OFFHIRE_OUT'));
                    }
                }
            }
        }
    }

    private function leaseIn(array $b, string $key, string $size): void
    {
        $this->client->as($this->users['supervisor'])->post('yard.lessor-hires.store', [
            'container_id'   => ContainerNumbers::find($b['no'])->id,
            'lessor_id'      => $this->customers['GBL']->id,
            'on_hire_date'   => now()->toDateString(),
            'hire_reference' => 'GBL-LA-' . now()->format('ym') . '-' . mt_rand(100, 999),
            'expected_off_hire_date' => now()->addMonths(6)->toDateString(),
            'notes'          => 'Master lease 2026, pick-up at our yard.',
            'hire_currency'  => 'USD',
            'tiers'          => [['unit' => 'daily', 'rate' => (string) self::HIRE_RATES[$size][0], 'max_units' => '']],
        ]);
        $this->state[$key]['lease'] = \App\Models\LessorOnHire::where('container_id', ContainerNumbers::find($b['no'])->id)->latest('id')->value('id');
    }

    private function rentOut(array $b, string $key, string $renter, string $size): void
    {
        [, $month, $day] = self::HIRE_RATES[$size];
        $this->client->as($this->users['supervisor'])->post('yard.hires.store', [
            'container_id'     => ContainerNumbers::find($b['no'])->id,
            'on_hire_date'     => now()->toDateString(),
            'hire_customer_id' => $this->customers[$renter]->id,
            'hire_reference'   => $renter . '-PO-' . mt_rand(1000, 9999),
            'on_hire_notes'    => 'Empty for export stuffing at the customer\'s premises.',
            'hire_currency'    => 'LKR',
            'tiers'            => [['unit' => 'monthly', 'rate' => (string) $month, 'max_units' => '1'], ['unit' => 'daily', 'rate' => (string) $day, 'max_units' => '']],
        ]);
    }

    private function offHire(string $key): void
    {
        $this->client->as($this->users['supervisor'])->post('yard.lessor-hires.off-hire', [
            'off_hire_date' => now()->toDateString(), 'notes' => 'Returned to lessor at end of need.',
        ], ['lessorHire' => $this->state[$key]['lease']]);
    }

    /**
     * Survey; for damage also estimate, approval, work orders, QC and the
     * repair invoice. Returns the departure: a box under repair cannot leave,
     * so an approved repair holds it until QC has passed (or keeps it in the
     * yard when that is after today).
     */
    private function planMr(array $b, string $key, Carbon $in, ?Carbon $out, string $mr): ?Carbon
    {
        $end  = $out ? $out->copy()->subHours(2) : $this->to->copy();
        $next = fn (Carbon $t, int $minDays, int $maxDays) => $t->copy()->addDays(mt_rand($minDays, $maxDays))->setTime(mt_rand(8, 16), mt_rand(0, 59));
        $ok   = fn (Carbon $t) => $t->lt($end) && $t->lt($this->to);

        $survey = $in->copy()->addHours(mt_rand(2, 30));
        if ($survey->hour < 8 || $survey->hour > 17) {
            $survey->setTime(mt_rand(8, 16), mt_rand(0, 59));
        }
        if ($survey->lt($in)) {
            $survey->addDay();
        }
        if (! $ok($survey)) {
            return $out;
        }
        $damages = $mr === 'damaged' ? $this->damagesFor($b) : [];
        $wash = mt_rand(1, 100) <= 30;
        $this->at($survey, 20, "survey {$key}", fn () => $this->survey($b, $key, $damages, $wash));
        if ($mr !== 'damaged' || ! $damages) {
            return $out;
        }
        // From here the box is held for M&R: it leaves only once the line has
        // rejected the estimate or the repair has passed QC.

        $estimate = $next($survey, 0, 1);
        if ($estimate->lte($survey)) {
            $estimate = $survey->copy()->addHours(2);
        }
        if (! $ok($estimate)) {
            return null;
        }
        $this->at($estimate, 21, "estimate {$key}", fn () => $this->estimate($b, $key));
        $sent = $estimate->copy()->addMinutes(mt_rand(20, 180));
        if (! $ok($sent)) {
            return null;
        }
        $this->at($sent, 22, "estimate send {$key}", fn () => $this->sendEstimate($key));

        $r = mt_rand(1, 100);
        $decided = $next($sent, 1, 3);
        if (! $ok($decided) || $r > 88) {
            return null;   // still with the line
        }
        if ($r <= 9) {
            $this->at($decided, 23, "estimate reject {$key}", fn () => $this->rejectEstimate($key));
            // The survey put the box in repair; with the repair declined the
            // supervisor releases it to stock by hand (Container -> Mark Available).
            $release = $decided->copy()->addHours(mt_rand(1, 4));
            if ($release->lt($this->to)) {
                $this->at($release, 23, "mark available {$key}", fn () => $this->client->as($this->users['supervisor'])
                    ->post('containers.mark-available', [], ['container' => ContainerNumbers::find($b['no'])->id]));
            }
            return $out && $out->gt($release) ? $out : null;
        }
        $this->at($decided, 23, "estimate approve {$key}", fn () => $this->approveEstimate($key));

        $wo      = $next($decided, 0, 1)->max($decided->copy()->addHour());
        $start   = $next($wo, 1, 1);
        $done    = $next($start, 2, 4);
        $qc      = $done->copy()->addHours(mt_rand(1, 3));
        $invoice = $next($qc, 1, 2);
        // Once approved, the repair runs its course and the box waits for it.
        $before = fn (Carbon $t) => $t->lt($this->to);
        foreach ([[$wo, 24, 'work orders', fn () => $this->workOrders($key)],
                  [$start, 25, 'work start', fn () => $this->workStatus($key, 'in_progress')],
                  [$done, 26, 'work done', fn () => $this->workStatus($key, 'completed')],
                  [$qc, 27, 'qc', fn () => $this->qc($key)]] as [$when, $order, $label, $step]) {
            if (! $before($when)) {
                return null;   // still under repair today
            }
            $this->at($when, $order, "{$label} {$key}", $step);
        }
        if ($before($invoice) && mt_rand(1, 100) <= 85) {
            $this->at($invoice, 28, "repair invoice {$key}", fn () => $this->repairInvoice($key));
            $paid = $invoice->copy()->addDays(mt_rand(10, 30))->setTime(mt_rand(9, 15), mt_rand(0, 59));
            if ($paid->lt($this->to) && mt_rand(1, 100) <= 70) {
                $this->at($paid, 62, "repair receipt {$key}", function () use ($key) {
                    foreach ($this->state[$key]['repair_invoices'] ?? [] as $id) {
                        $this->state["{$key} repair"]['invoice'] = $id;
                        $this->receipt("{$key} repair", 'repair', false);
                    }
                });
            }
        }
        if ($out && $out->lte($qc)) {
            $out = $qc->copy()->addDays(mt_rand(1, 4))->setTime(mt_rand(8, 17), mt_rand(0, 59));
            return $out->lt($this->to) ? $out : null;
        }

        return $out;
    }

    // ── Steps (through the screens) ─────────────────────────────────────────

    private function gateIn(array $b, string $cargo, ?string $seal, bool $damaged = false): void
    {
        $code = $b['reefer'] ? ($cargo === 'laden' ? 'LADEN_IN' : 'EMPTY_RETURN') : ($cargo === 'laden' ? 'LADEN_IN' : 'EMPTY_RETURN');
        $driver = $this->driver();
        $slot = $this->freeSlot($b['reefer']);

        $this->client->as($this->users['gate'])->post('yard.gate.in', array_filter([
            'job_type_id'       => YardJobType::where('job_type_code', $code)->value('id'),
            'container_no'      => $b['no'],
            'equipment_type_id' => $b['eq']->id,
            'customer_id'       => $this->customers[$b['line']]->id,
            'condition'         => $damaged ? 'damaged' : 'sound',
            'cargo_status'      => $cargo,
            'reefer_mode'       => $b['reefer'] ? ($cargo === 'laden' ? 'operating' : $b['mode']) : null,
            'reefer_service_type' => $b['reefer'] && $cargo === 'laden' ? 'long_term' : null,
            'seal_no'           => $seal,
            'return_reason'     => $code === 'EMPTY_RETURN' ? ['import_consignee', 'import_consignee', 'agent_return', 'shipper_return'][mt_rand(0, 3)] : null,
            'vehicle_plate'     => $driver['plate'],
            'transporter_id'    => $this->transporter()->id,
            'driver_name'       => $driver['name'],
            'driver_ic'         => $driver['nic'],
            'driver_phone'      => $driver['phone'],
            'vessel_name'       => $cargo === 'laden' ? self::VESSELS[mt_rand(0, count(self::VESSELS) - 1)] : null,
            'voyage_no'         => $cargo === 'laden' ? mt_rand(100, 999) . 'W' : null,
            'location_zone'     => $slot?->zone,
            'location_row'      => $slot?->row,
            'location_bay'      => $slot?->bay,
            'location_tier'     => $slot?->tier,
            'remarks'           => null,
        ], fn ($v) => $v !== null));
    }

    private function gateOut(array $b, string $cargo, ?string $seal, ?string $purpose = null): void
    {
        $driver = $this->driver();
        $purpose ??= $b['reefer'] && $cargo === 'laden' ? 'REEFER_OUT' : ($cargo === 'laden' ? 'LADEN_OUT' : 'STORAGE_OUT');

        $this->client->as($this->users['gate'])->post('yard.gate.out', array_filter([
            'container_no'     => $b['no'],
            'vehicle_plate'    => $driver['plate'],
            'transporter_id'   => $this->transporter()->id,
            'driver_name'      => $driver['name'],
            'driver_ic'        => $driver['nic'],
            'driver_phone'     => $driver['phone'],
            'release_order'    => 'RO' . $b['line'] . mt_rand(100000, 999999),
            'seal_no'          => $seal,
            'gate_out_purpose' => $purpose,
            'loading_vessel'   => $cargo === 'laden' ? self::VESSELS[mt_rand(0, count(self::VESSELS) - 1)] : null,
        ], fn ($v) => $v !== null));
    }

    // ── M&R steps ───────────────────────────────────────────────────────────

    private function survey(array $b, string $key, array $damages, bool $wash): void
    {
        $container = ContainerNumbers::find($b['no']);
        $movement  = GateMovement::whereBelongsTo($container)->where('movement_type', 'in')
            ->latest('gate_in_time')->latest('id')->firstOrFail();
        $checklist = ['exterior_panels_inspected', 'floor_board_condition_checked', 'door_mechanism_tested', 'door_seals_gaskets_checked',
                      'roof_integrity_verified', 'corner_castings_inspected', 'base_rails_cross_members', 'forklift_pockets_checked', 'csc_plate_visible_valid'];

        $this->client->as($this->users['inspector'])->post('surveys.store', [
            'gate_movement_id'   => $movement->id,
            'survey_type'        => $b['reefer'] ? 'pre_trip_inspection' : 'damage_survey',
            'inspector_id'       => $this->users['inspector']->id,
            'inspection_date'    => now()->toDateString(),
            'priority'           => $damages && mt_rand(1, 100) <= 20 ? 'urgent' : 'normal',
            'overall_condition'  => $damages ? (count($damages) > 2 ? 'poor' : 'fair') : (mt_rand(0, 1) ? 'good' : 'excellent'),
            'recommended_action' => $damages ? 'repair' : 'no_action',
            'findings'           => $damages ? count($damages) . ' damage(s) found on arrival; repair recommended before release.' : 'No damage found. Box fit for release.',
            'wash_required'      => $wash ? 1 : 0,
            'wash_scope'         => $wash ? 'internal' : null,
            'wash_type'          => $wash ? 'standard' : null,
            'damages'            => $damages,
            'checklist'          => $checklist,
        ]);
        $this->state[$key]['survey'] = Survey::whereBelongsTo($container)->latest('id')->value('id');
    }

    private function estimate(array $b, string $key): void
    {
        $survey = Survey::findOrFail($this->state[$key]['survey']);
        $import = $this->client->as($this->users['inspector'])->json('estimates.import-damages',
            ['currency' => 'USD', 'exchange_rate' => 1], ['survey' => $survey->id], 'GET');
        $categories = \App\Models\RepairCategory::pluck('id', 'name');
        $fields = ['damage_id', 'location_cedex', 'location_code_id', 'component_code_id', 'damage_code_id', 'repair_code_id',
                   'component', 'repeats', 'size', 'measure_unit', 'charge_code_id', 'tax_code_id', 'repair_category_id',
                   'wash_scope', 'wash_type', 'responsibility_code_id'];
        $party = \App\Models\MrCode::where('type', 'responsibility')->pluck('id', 'code');
        $lines = collect($import['lines'] ?? [])->map(function ($l) use ($fields, $categories, $b, $party) {
            $line = array_filter(array_intersect_key($l, array_flip($fields)), fn ($v) => $v !== null);
            // The form sends a face alone in the location field.
            if (empty($line['location_cedex']) && ! empty($l['location'])) {
                $line['location_cedex'] = $l['location'];
            }
            // As the estimator would: a category where the mappings have none,
            // and a price by hand where the tariff has none.
            $line['responsibility_code_id'] ??= $party['U'];
            $line['repair_category_id'] ??= $categories[$b['reefer'] ? 'Mechanical' : 'Structural'] ?? $categories->first();
            if ($l['price_source'] === 'none') {
                $line += ['price_typed' => 1, 'std_labor_hours' => 1, 'labor_rate' => 3.5, 'material_amount' => 10];
            }

            return $line;
        })->values()->all();
        if (! $lines) {
            throw new DemoStepFailed("No estimate lines came from survey {$survey->survey_no}.");
        }

        // On some, the last line is a haulier's to pay or the yard's own cost.
        $payers = [];
        if (count($lines) > 1 && ($r = mt_rand(1, 100)) <= 35) {
            $code = $r <= 22 ? 'T' : 'D';
            $lines[count($lines) - 1]['responsibility_code_id'] = $party[$code];
            if ($code === 'T') {
                $payers = ['parties' => [$party['T'] => $this->transporter()->id]];
            }
        }

        $this->client->post('estimates.store', $payers + [
            'survey_id'         => $survey->id,
            'container_id'      => $survey->container_id,
            'equipment_type_id' => $b['eq']->id,
            'customer_id'       => $survey->customer_id,
            'estimate_date'     => now()->toDateString(),
            'valid_until'       => now()->addDays(30)->toDateString(),
            'currency'          => 'USD',
            'exchange_rate'     => 1,
            'tax_applicable'    => 1,
            'priority'          => $survey->priority,
            'scope_of_work'     => 'Repairs as per survey ' . $survey->survey_no . ', to IICL standard.',
            'attach_pdf'        => 0,
            'attach_photos'     => 0,
            'line_items'        => $lines,
        ]);
        $this->state[$key]['estimate'] = Estimate::where('survey_id', $survey->id)->latest('id')->value('id');
    }

    private function sendEstimate(string $key): void
    {
        $estimate = Estimate::with('customer')->findOrFail($this->state[$key]['estimate']);
        $others   = Customer::whereIn('id', $estimate->payerIds())->whereKeyNot($estimate->customer_id)->pluck('email', 'id');
        $this->client->as($this->users['inspector'])->post('estimates.send', [
            'send_to_email' => $estimate->customer->email,
            'recipients'    => $others->map(fn ($email) => ['to' => $email])->all(),
            'email_message' => 'Please review and approve the repair estimate.',
            'expiry_days'   => 14,
            'confirm_defaults' => 1,
        ], ['estimate' => $estimate->id]);
    }

    /** Each party's decision is recorded; now and then a haulier disputes its part. */
    private function approveEstimate(string $key): void
    {
        $estimate = Estimate::findOrFail($this->state[$key]['estimate']);
        $this->client->as($this->users['manager']);
        foreach ($estimate->partyKeys() as $party) {
            $customer = $party !== Estimate::YARD;
            if ($customer && $party !== (int) $estimate->customer_id && mt_rand(1, 100) <= 20) {
                $this->client->patch('estimates.reject', ['party' => $party, 'rejected_reason' => 'Not caused by our truck.'], ['estimate' => $estimate->id]);
                continue;
            }
            $this->client->patch('estimates.approve', [
                'party' => $party,
                'authorisation_number' => $customer && mt_rand(1, 100) <= 70 ? 'AUTH-' . mt_rand(10000, 99999) : null,
            ], ['estimate' => $estimate->id]);
        }
    }

    private function rejectEstimate(string $key): void
    {
        $reasons  = ['Line to repair at its own facility.', 'Cost above the line limit; box to be sold as is.', 'Damage disputed by the line surveyor.'];
        $reason   = $reasons[mt_rand(0, 2)];
        $estimate = Estimate::findOrFail($this->state[$key]['estimate']);
        $this->client->as($this->users['manager']);
        foreach ($estimate->partyKeys() as $party) {
            $this->client->patch('estimates.reject', ['party' => $party, 'rejected_reason' => $reason], ['estimate' => $estimate->id]);
        }
    }

    private function workOrders(string $key): void
    {
        $estimate = $this->state[$key]['estimate'];
        $cats = $this->client->as($this->users['supervisor'])->json('work-orders.available-categories', [], ['estimate' => $estimate], 'GET');
        foreach ($cats['categories'] ?? [] as $cat) {
            $this->client->post('work-orders.store', [
                'estimate_id' => $estimate, 'repair_category_id' => $cat['id'], 'assigned_to' => $this->users['supervisor']->id,
                'priority' => 'normal', 'target_date' => now()->addDays(4)->toDateString(),
                'instructions' => 'Repair to IICL standard; photos before and after.',
            ]);
        }
        $this->state[$key]['work_orders'] = WorkOrder::where('estimate_id', $estimate)->pluck('id')->all();
    }

    private function workStatus(string $key, string $status): void
    {
        foreach ($this->state[$key]['work_orders'] ?? [] as $id) {
            $this->client->as($this->users['supervisor'])->patch('work-orders.update-status', ['status' => $status], ['workOrder' => $id]);
        }
    }

    private function qc(string $key): void
    {
        foreach ($this->state[$key]['work_orders'] ?? [] as $id) {
            $lines = WorkOrder::findOrFail($id)->lines()->pluck('id');
            $this->client->as($this->users['supervisor'])->post('work-orders.submit-qc', [
                'line_results' => $lines->mapWithKeys(fn ($l) => [$l => 'passed'])->all(),
                'qc_notes'     => 'All repairs checked and passed.',
            ], ['workOrder' => $id]);
        }
    }

    /** One for each billed customer, except the line that is invoiced monthly. */
    private function repairInvoice(string $key): void
    {
        $estimate = Estimate::findOrFail($this->state[$key]['estimate']);
        $monthly  = $this->customers[self::consolidatedLine()]->id;
        $this->client->as($this->users['billing']);
        foreach (app(\App\Services\Billing\RepairInvoiceService::class)->waiting($estimate) as $row) {
            if ($row['customer']->id === $monthly) {
                continue;
            }
            $this->client->post('repair-invoices.store', ['bill' => $row['key']]);
            $invoice = RepairInvoice::where('estimate_id', $estimate->id)->where('customer_id', $row['customer']->id)->latest('id')->firstOrFail();
            $this->client->patch('repair-invoices.issue', [], ['invoice' => $invoice->id]);
            $this->state[$key]['repair_invoices'][] = $invoice->id;
        }
    }

    /** 1 to 4 damages from the assessment rules of the box's IICL family. */
    private function damagesFor(array $b): array
    {
        $n = (int) $this->pick(['1' => 35, '2' => 35, '3' => 20, '4' => 10]);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $family = $b['reefer'] ? (mt_rand(1, 100) <= 60 ? 'RB' : 'RM') : 'DV';
            $rule = $this->rule($family);
            if (! $rule) {
                continue;
            }
            $faces = self::FACES_FOR[$rule->component_code] ?? ['L', 'R'];
            $face  = $rule->location_code ?? ($family === 'RM' ? 'F' : $faces[mt_rand(0, count($faces) - 1)]);
            [$unit, $qty] = $this->measure($rule->repair_code, $rule->component_code);
            $out[] = [
                // One surveyor in eight stops at the face (allowed).
                'location_cedex'    => mt_rand(1, 8) === 1 ? $face : $this->location($face, (string) $b['eq']->size),
                'component_code_id' => $rule->component_code_id,
                'damage_code_id'    => $rule->damage_code_id,
                'repair_code_id'    => $rule->repair_code_id,
                'severity'          => $rule->default_severity ?: 'moderate',
                'measure_unit'      => $unit,
                'repeats'           => $unit === 'nos' ? $qty : 1,
                'size'              => $unit === 'nos' ? null : $qty,
                'description'       => $rule->name,
            ];
        }

        return $out;
    }

    private function rule(string $family): ?object
    {
        if (! isset($this->rulePool[$family])) {
            $this->rulePool[$family] = DB::table('damage_assessment_rules as r')
                ->join('mr_codes as c', 'c.id', 'r.component_code_id')
                ->join('mr_codes as p', 'p.id', 'r.repair_code_id')
                ->leftJoin('mr_codes as l', 'l.id', 'r.location_code_id')
                ->where('r.is_active', true)
                ->whereIn('c.code', array_keys(self::COMPONENTS[$family]))
                ->whereIn('p.code', array_keys(self::REPAIRS))
                ->whereExists(fn ($q) => $q->from('mr_code_combinations as x')->where('x.family', $family)
                    ->whereColumn('x.component_code_id', 'r.component_code_id')->whereColumn('x.damage_code_id', 'r.damage_code_id')
                    ->whereColumn('x.repair_code_id', 'r.repair_code_id'))
                ->orderBy('r.id')
                ->get(['r.*', 'c.code as component_code', 'p.code as repair_code', 'l.code as location_code'])
                ->groupBy('component_code');
        }
        $pool = $this->rulePool[$family];
        $weights = array_intersect_key(self::COMPONENTS[$family], $pool->all());
        if (! $weights) {
            return null;
        }
        $byRepair = $pool[$this->pick($weights)]->groupBy('repair_code');
        $list = $byRepair[$this->pick(array_intersect_key(self::REPAIRS, $byRepair->all()))]->values();

        return $list[mt_rand(0, $list->count() - 1)];
    }

    /** A valid four-character ISO 9897 location on the face for this box length. */
    private function location(string $face, string $size): string
    {
        if (in_array($face, ['I', 'E', 'X'], true)) {
            return $face . 'XXX';
        }
        $rows = array_values(array_diff(array_keys(CedexLocation::rowsFor($face)), ['X']));
        $n    = CedexLocation::sectionsFor($face, $size);
        $row  = $rows[mt_rand(0, count($rows) - 1)];
        $a    = mt_rand(1, $n);
        $ch   = fn (int $s) => $s === 10 ? '0' : (string) $s;
        $code = $face . $row . (mt_rand(0, 1) && $a < $n ? $ch($a) . $ch($a + 1) : $ch($a) . 'N');

        return CedexLocation::error($code, $size) === null ? $code : $face . $row . 'XX';
    }

    /** How a damage is measured: length for straightening and welding, pieces for parts. */
    private function measure(string $repair, string $component): array
    {
        if (in_array($repair, ['GS', 'SN', 'WD', 'GW', 'PT', 'SE', 'RS'], true) && ! in_array($component, ['GTA', 'GIN', 'GTO', 'LBR'], true)) {
            return ['lft', mt_rand(1, 6)];
        }

        return ['nos', in_array($component, ['FPP', 'FLB', 'TFF'], true) ? mt_rand(1, 3) : 1];
    }

    // ── Playing ─────────────────────────────────────────────────────────────

    public function play(): void
    {
        usort($this->events, fn ($a, $b) => [$a[0]->timestamp, $a[1], $a[4]] <=> [$b[0]->timestamp, $b[1], $b[4]]);
        $total = count($this->events);
        $month = null;
        foreach ($this->events as $n => [$at, , $label, $step]) {
            Carbon::setTestNow($at);
            if ($at->format('Y-m') !== $month) {
                $month = $at->format('Y-m');
                ($this->say)(sprintf('  %s: step %d of %d', $at->format('F Y'), $n + 1, $total));
            }
            try {
                $before = memory_get_usage();
                $step();
                $this->done[$label] = true;
                if (getenv('DEMO_MEMORY')) {
                    $this->memory[strtok($label, ' ')] = ($this->memory[strtok($label, ' ')] ?? 0) + memory_get_usage() - $before;
                    if ($n % 100 === 0) {
                        arsort($this->memory);
                        ($this->say)(sprintf('    memory %d MB; growth by step: %s', memory_get_usage() / 1048576,
                            collect($this->memory)->map(fn ($v, $k) => $k . ' ' . round($v / 1048576) . 'MB')->take(6)->implode(', ')));
                    }
                }
            } catch (DemoStepFailed $e) {
                throw new DemoStepFailed("Step \"{$label}\": " . $e->getMessage(), 0, $e);
            } finally {
                Carbon::setTestNow();
            }
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function at(Carbon $when, int $order, string $label, \Closure $step): void
    {
        $this->events[] = [$when->copy(), $order, $label, $step, $this->seq++];
    }

    private function pick(array $weights): string
    {
        $r = mt_rand(1, array_sum($weights));
        foreach ($weights as $k => $w) {
            if (($r -= $w) <= 0) {
                return $k;
            }
        }

        return array_key_first($weights);
    }

    private function pickMix(): array
    {
        $k = $this->pick(array_map(fn ($m) => $m[2], self::MIX));

        return [self::MIX[$k][0], self::MIX[$k][1]];
    }

    /** A valid ISO 6346 number on the owner prefix, unused so far. */
    private function containerNo(string $prefix, array &$used): string
    {
        do {
            $serial = $prefix . str_pad((string) mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
            $no = null;
            foreach (range(0, 9) as $d) {
                if (Iso6346::checkDigitValid($serial . $d)) {
                    $no = $serial . $d;
                    break;
                }
            }
        } while ($no === null || isset($used[$no]));
        $used[$no] = true;

        return $no;
    }

    private function driver(): array
    {
        $k = mt_rand(0, count(self::DRIVERS) - 1);
        [$name, $nic] = self::DRIVERS[$k];

        return [
            'name' => $name, 'nic' => $nic, 'phone' => '+94 7' . (1 + $k % 8) . ' ' . (2000000 + $k * 377113 % 7000000),
            'plate' => self::PLATES[$k % count(self::PLATES)] . (1000 + ($k * 7477) % 9000),
        ];
    }

    private function transporter(): Customer
    {
        return $this->customers[['KTR', 'SHS', 'CPM'][mt_rand(0, 2)]];
    }

    /** An empty yard slot: reefers in zone E (the plug zone), dry boxes elsewhere. */
    private function freeSlot(bool $reefer): ?YardLocation
    {
        $q = YardLocation::where('status', 'empty')->whereNull('container_id');
        $q = $reefer ? $q->where('zone', 'E') : $q->where('zone', '!=', 'E');
        $n = (clone $q)->count();
        if (! $n) {
            return null;
        }

        return $q->orderBy('zone')->orderBy('row')->orderBy('bay')->orderBy('tier')->skip(mt_rand(0, $n - 1))->first();
    }

    public function boxes(): array
    {
        return $this->boxes;
    }
}
