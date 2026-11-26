<?php

namespace App\Http\Controllers;

use App\Facades\Documents;
use App\Models\Container;
use App\Support\ContainerNumbers;
use App\Models\ContainerGrade;
use App\Models\Customer;
use App\Models\EquipmentType;
use App\Models\GateMovement;
use App\Models\GateMovementPhoto;
use App\Models\GuardCapture;
use App\Models\Survey;
use App\Models\StorageMasterHeader;
use App\Models\StorageZone;
use App\Models\YardLocation;
use App\Models\ReeferPlugSession;
use App\Models\YardJob;
use App\Models\YardJobType;
use App\Models\YardStorage;
use App\Services\NotificationService;
use App\Services\NumberSequenceService;
use App\Services\Reporting\ContainerVisitDates;
use App\Support\DaysInYard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class YardController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:yard.view')->only(['index', 'gate', 'storage', 'lookup', 'containerLookup', 'inYardSearch', 'tariffLookup', 'slotsByZone', 'surveyLookup', 'gatePass', 'verifyGatePass']);
        $this->middleware('can:yard.gate-in')->only(['gateIn']);
        $this->middleware('can:yard.gate-out')->only(['gateOut']);
        $this->middleware('can:yard.movement-edit')->only(['editMovement', 'updateMovement', 'destroyMovementPhoto']);
        $this->middleware('can:yard.movement-delete')->only(['destroyMovement', 'deleteCheck']);
    }

    private function saveMovementPhotos(GateMovement $movement, array $photos): void
    {
        foreach ($photos as $photo) {
            Documents::uploadFor(
                $movement,
                $photo,
                "gate-movements/{$movement->movement_type}/{$movement->id}",
                ['document_type' => 'photo']
            );
        }
    }

    private function saveMovementOcrImages(GateMovement $movement, array $validated): void
    {
        $updates = [];
        $storage = app(\App\Services\StorageService::class);
        $folder  = "gate-movements/ocr/{$movement->id}";

        if (!empty($validated['container_ocr_image'])) {
            $ext  = $validated['container_ocr_image']->getClientOriginalExtension() ?: 'jpg';
            $updates['container_ocr_image_path'] = $storage->storeAs($validated['container_ocr_image'], $folder, "container.{$ext}", 'gate_ocr', $movement);
        }

        if (!empty($validated['plate_ocr_image'])) {
            $ext  = $validated['plate_ocr_image']->getClientOriginalExtension() ?: 'jpg';
            $updates['plate_ocr_image_path'] = $storage->storeAs($validated['plate_ocr_image'], $folder, "plate.{$ext}", 'gate_ocr', $movement);
        }

        if (!empty($updates)) {
            $movement->update($updates);
        }
    }

    // -------------------------------------------------------------------------
    // Yard Overview (visual grid map)
    // -------------------------------------------------------------------------
    public function index()
    {
        $zones = StorageZone::active()
            ->withCount([
                'yardLocations as total_count',
                'yardLocations as occupied_count' => fn($q) => $q->where('status', 'occupied'),
                'yardLocations as empty_count'    => fn($q) => $q->where('status', 'empty'),
                'yardLocations as reserved_count' => fn($q) => $q->where('status', 'reserved'),
                'yardLocations as damaged_count'  => fn($q) => $q->whereIn('status', ['damaged', 'in_repair']),
            ])
            ->get();

        // All yard locations, grouped by zone then row
        $allLocations = YardLocation::with('container.customer')
            ->orderBy('zone')->orderBy('row')->orderBy('bay')->orderBy('tier')
            ->get()
            ->groupBy('zone');

        // Containers currently in yard (any non-released disposition — includes
        // available/in-repair, which still physically occupy their slots)
        $inYardContainers = Container::with(['customer', 'equipmentType', 'activeHire'])
            ->whereIn('status', Container::IN_YARD_STATUSES)
            ->orderBy('location_zone')->orderBy('location_row')->orderBy('location_bay')
            ->get();

        $summary = [
            'total'     => YardLocation::count(),
            'occupied'  => YardLocation::where('status', 'occupied')->count(),
            'empty'     => YardLocation::where('status', 'empty')->count(),
            'in_repair' => YardLocation::whereIn('status', ['damaged', 'in_repair'])->count(),
            'reserved'  => YardLocation::where('status', 'reserved')->count(),
        ];

        // Arrival and departure per container, from the gate ledger. One
        // batched pass for the list rather than a query per row.
        $visits = ContainerVisitDates::forCollection($inYardContainers);

        return view('yard.index', compact('zones', 'allLocations', 'inYardContainers', 'summary', 'visits'));
    }

    // -------------------------------------------------------------------------
    // Gate Operations
    // -------------------------------------------------------------------------
    /**
     * A plug session opened at gate-in that never had a plug-in recorded.
     *
     * One definition, read by both the gate-out check and the lookup that warns
     * on the form before submitting. Two copies of this would be two answers to
     * "can this reefer be released", and the form would eventually stop
     * agreeing with the gate.
     *
     * Scoped to the container rather than the visit on purpose: that is exactly
     * what the close in `gateOut()` acts on, so the warning cannot name a
     * session the release will not touch.
     */
    private function pendingPlugSession(Container $container): ?ReeferPlugSession
    {
        return ReeferPlugSession::pending()
            ->where('container_id', $container->id)
            ->orderBy('id')
            ->first();
    }

    public function gate(Request $request)
    {
        $search = strtoupper(trim($request->get('search', '')));
        $recentMovements = GateMovement::with(['container', 'customer', 'createdBy'])
            ->when($search, fn($q) => $q->where('container_no', 'like', '%' . $search . '%'))
            ->latest()
            ->take($search ? 100 : 20)
            ->get();

        // Each row's own visit, from the gate ledger. The panel used to measure
        // a departure against `containers.gate_in_date` -- one operand from the
        // ledger, the other from the projection, and for a container that had
        // since returned the master held a different visit's arrival entirely.
        $movementVisits = ContainerVisitDates::visitsForMovements($recentMovements);

        $customers      = Customer::selectable()->where('status', 'active')->orderBy('name')->get();
        $transporters   = Customer::whereHas('types', fn($q) => $q->where('name', 'Transporter'))
                            ->where('status', 'active')->orderBy('name')->get();
        $equipmentTypes = EquipmentType::active()->get();
        $grades         = ContainerGrade::active()->orderBy('sort_order')->get();
        $zones          = StorageZone::active()->withCount([
            'yardLocations',
            'yardLocations as empty_count'    => fn($q) => $q->where('status', 'empty'),
            'yardLocations as occupied_count' => fn($q) => $q->where('status', 'occupied'),
        ])->get();

        // Pre-fill from Guard Post capture when coming via the queue
        $guardCapture = null;
        $prefill      = null;
        if ($request->filled('capture_id')) {
            $guardCapture = GuardCapture::with(['capturedBy', 'clearedBy', 'equipmentType'])->find($request->capture_id);
            if ($guardCapture && $guardCapture->isCleared() && !$guardCapture->linked_gate_movement_id) {
                $prefill = [
                    'capture_id'        => $guardCapture->id,
                    'container_no'      => $guardCapture->container_number,
                    'iso_code'          => $guardCapture->iso_code,
                    // Exact equipment type resolved at capture (Phase 2) — the gate
                    // form preselects it directly instead of re-matching the ISO.
                    'equipment_type_id' => $guardCapture->equipment_type_id,
                    'vehicle_plate'     => $guardCapture->vehicle_number,
                    'driver_name'       => $guardCapture->driver_name,
                    'driver_ic'         => $guardCapture->nic_number,
                    'driver_phone'      => $guardCapture->driver_phone,
                    'reference_no'      => $guardCapture->reference_no,
                    'container_image'   => $guardCapture->container_image_url,
                ];

                // Gate-out of a container the yard doesn't have on record — flag it
                // so the operator is warned before trying to release it.
                if ($guardCapture->direction === 'gate_out' && $guardCapture->container_number) {
                    $prefill['container_missing'] = ! ContainerNumbers::find($guardCapture->container_number);
                }
            }
        }

        $jobTypes = YardJobType::active()->forGateIn()->orderBy('sort_order')->get();
        $gateOutPurposes = YardJobType::active()->forGateOut()->orderBy('sort_order')->get();
        $openBookings = \App\Models\ContainerBooking::whereIn('status', ['open', 'partial'])
            ->orderByDesc('id')->get(['id', 'booking_no', 'customer_id']);

        $emptySlots = YardLocation::where('status', 'empty')
            ->orderBy('zone')->orderBy('row')->orderBy('bay')->orderBy('tier')
            ->get();

        return view('yard.gate', compact('recentMovements', 'movementVisits', 'search', 'customers', 'transporters', 'equipmentTypes', 'grades', 'zones', 'prefill', 'guardCapture', 'jobTypes', 'gateOutPurposes', 'openBookings', 'emptySlots'));
    }

    public function gateIn(Request $request)
    {
        // ── Deep upload diagnostics ──────────────────────────────────────────
        \Log::debug('[GateIn-PRE] PHP upload_max_filesize=' . ini_get('upload_max_filesize')
                    . ' post_max_size=' . ini_get('post_max_size')
                    . ' file_uploads=' . ini_get('file_uploads'));
        \Log::debug('[GateIn-PRE] $_FILES keys: ' . json_encode(array_keys($_FILES)));
        \Log::debug('[GateIn-PRE] request->allFiles(): ' . json_encode(
            collect($request->allFiles())->map(fn($v) => is_array($v)
                ? array_map(fn($f) => ['name'=>$f->getClientOriginalName(),'size'=>$f->getSize(),'err'=>$f->getError()], $v)
                : ['name'=>$v->getClientOriginalName(),'size'=>$v->getSize(),'err'=>$v->getError()]
            )->toArray()
        ));

        $validator = \Illuminate\Support\Facades\Validator::make($request->all() + ['_files' => $request->allFiles()], [
            'job_type_id'       => ['required', 'exists:yard_job_types,id'],
            'container_no'      => ['required', 'string', 'max:12', 'regex:/^[A-Z]{4}[0-9]{7}$/'],
            'equipment_type_id' => ['required', 'exists:equipment_types,id'],
            'customer_id'       => ['required', 'exists:customers,id'],
            'condition'         => ['required', 'in:sound,damaged,require_repair'],
            'grade_id'          => ['nullable', 'exists:container_grades,id'],
            'cargo_status'      => ['required', 'in:empty,laden'],
            'reefer_service_type' => ['nullable', 'in:pti,long_term'],
            'reefer_mode'         => ['nullable', 'in:operating,non_operating'],
            'location_zone'     => ['nullable', 'string', 'max:10', 'exists:storage_zones,code'],
            'location_row'      => ['nullable', 'string', 'max:5'],
            'location_bay'      => ['nullable', 'integer', 'min:1', 'max:99'],
            'location_tier'     => ['nullable', 'integer', 'min:1', 'max:10'],
            'seal_no'           => ['nullable', 'string', 'max:20'],
            'no_seal_reason'    => ['nullable', 'string', 'in:' . implode(',', self::NO_SEAL_REASONS)],
            'vehicle_plate'     => ['required', 'string', 'max:20'],
            'transporter_id'    => ['nullable', 'exists:customers,id'],
            'driver_name'       => ['nullable', 'string', 'max:255'],
            'driver_ic'         => ['nullable', 'string', 'max:30'],
            'driver_phone'      => ['nullable', 'string', 'max:20'],
            // Import shipment information
            'vessel_name'       => ['nullable', 'string', 'max:100'],
            'voyage_no'         => ['nullable', 'string', 'max:50'],
            'berthing_date'     => ['nullable', 'date'],
            'bl_number'         => ['nullable', 'string', 'max:50'],
            'do_expiry_date'    => ['nullable', 'date'],
            'fcl_expiry_date'   => ['nullable', 'date'],
            'consignee'         => ['nullable', 'string', 'max:150'],
            'remarks'           => ['nullable', 'string'],
            'return_reason'     => ['nullable', 'in:import_consignee,agent_return,shipper_return'],
            'gate_in_time'      => ['nullable', 'string', 'max:20'],
            // Overtime receipt (required for out-of-hours gate-in when the policy is on)
            'ot_receipt_no'     => ['nullable', 'string', 'max:30'],
            'ot_override_reason'=> ['nullable', 'string', 'max:255'],
            'photos'            => ['nullable', 'array', 'max:5'],
            'photos.*'          => ['image', 'max:20480'],
            'container_ocr_image' => ['nullable', 'image', 'max:20480'],
            'plate_ocr_image'     => ['nullable', 'image', 'max:20480'],
            // Additional container details (master profile enrichment)
            'tare_weight_kg'    => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'gross_weight_kg'   => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'max_payload_kg'    => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'manufacture_year'  => ['nullable', 'integer', 'min:1970', 'max:' . (date('Y') + 1)],
            'manufacturer'      => ['nullable', 'string', 'max:100'],
            'owner_code'        => ['nullable', 'string', 'max:20'],
            'owner_name'        => ['nullable', 'string', 'max:100'],
            'csc_plate_no'      => ['nullable', 'string', 'max:50'],
            'csc_expiry_date'   => ['nullable', 'date'],
            // Ventilation
            'ventilation_type'  => ['nullable', 'in:none,passive,cross,mechanical,reefer,controlled_atm'],
            'vent_count'        => ['nullable', 'integer', 'min:0', 'max:99'],
        ]);

        if ($validator->fails()) {
            \Log::debug('[GateIn-VALIDATION] failed: ' . json_encode($validator->errors()->toArray()));
            return $this->validationResponse($request, $validator->errors()->toArray());
        }

        $validated = $validator->validated();

        // These nullable fields are read directly (without a ?? guard) when the
        // container / movement rows are built below. The browser form always posts
        // them (empty), but a partial API or mobile payload may omit them entirely
        // — and a key absent from the validated set would fatal on "Undefined array
        // key". Backfill nulls for any that are missing (union keeps submitted values).
        $validated += [
            'location_zone' => null, 'location_row'  => null, 'location_bay' => null,
            'location_tier' => null, 'seal_no'       => null, 'vehicle_plate' => null,
            'remarks'       => null,
        ];

        $jobType = YardJobType::findOrFail($validated['job_type_id']);

        $existingContainer = ContainerNumbers::find($validated['container_no']);

        // ── Hire / rental context ───────────────────────────────────────────
        // A container arriving while a letting is open is the renting customer
        // bringing it back. That is not a new stay — the box never stopped
        // belonging to the stay it left on — so this arrival carries the
        // letting's job rather than opening one of its own, and the purpose
        // follows from the rental status instead of being asked for.
        //
        // Found from the container number alone, which is all the gate officer
        // has when the truck arrives, and from the same service the gate-out
        // and the gate form use.
        $hire = $existingContainer
            ? app(\App\Services\HireGateService::class)->forContainer($existingContainer)
            : new \App\Support\HireGateState();

        $isHireReturn = $hire->isCommercialLetting();

        if ($isHireReturn) {
            $returnType = YardJobType::where('job_type_code', \App\Support\HireGateState::PURPOSE_IN)->first();

            // Seeded, not migrated: a yard that has not re-run the seeder keeps
            // the operator's choice rather than being unable to take the box
            // back at all.
            $jobType = $returnType ?? $jobType;
        }

        // Return reason is required for Empty Return job type
        if ($jobType->job_type_code === 'EMPTY_RETURN' && empty($validated['return_reason'])) {
            return $this->validationResponse($request, ['return_reason' => ['Please select a return reason for Empty Return.']]);
        }

        // ── Duplicate Gate-In guard ──────────────────────────────────────────

        // Check 1: container is currently in the yard (any present disposition)
        if ($existingContainer && in_array($existingContainer->status, Container::IN_YARD_STATUSES, true)) {
            $arrival = ContainerVisitDates::forContainer($existingContainer->id)['gate_in'];
            $since = $arrival
                ? ' (since ' . $arrival->format('d M Y H:i') . ')'
                : '';
            return $this->validationResponse($request, ['container_no' => [
                "{$validated['container_no']} is already in the yard{$since}. "
                . "Complete the Gate-Out before recording a new Gate-In."
            ]]);
        }

        // Check 2: the proposed Gate-In falls inside a stay the container was still
        // in. Compared on the movement timestamps, not on yard_storage's DATE
        // columns: a container legitimately gated out at 09:00 can return at 15:00
        // the same day, but must not be re-admitted at 09:00 when it did not leave
        // until 15:00. Dates alone cannot tell those two apart.
        if ($existingContainer) {
            $proposedAt = (auth()->user()->can('yard.backdate') && !empty($validated['gate_in_time']))
                ? \Carbon\Carbon::parse($validated['gate_in_time'])
                : now();

            $priorIn = GateMovement::where('container_id', $existingContainer->id)
                ->where('movement_type', 'in')
                ->where('gate_in_time', '<=', $proposedAt)
                ->latest('gate_in_time')
                ->first();

            if ($priorIn) {
                // The gate-out that closed that stay, if it has happened yet.
                $closingOut = GateMovement::where('container_id', $existingContainer->id)
                    ->where('movement_type', 'out')
                    ->whereNotNull('gate_out_time')
                    ->where('gate_out_time', '>=', $priorIn->gate_in_time)
                    ->orderBy('gate_out_time')
                    ->first();

                // Still inside that stay at the proposed moment → overlap.
                if (! $closingOut || $closingOut->gate_out_time->gt($proposedAt)) {
                    $from = $priorIn->gate_in_time->format('d M Y H:i');
                    $to   = $closingOut ? $closingOut->gate_out_time->format('d M Y H:i') : 'present';

                    return $this->validationResponse($request, ['gate_in_time' => [
                        "The Gate-In time falls inside an existing stay for this container "
                        . "({$from} → {$to}). Adjust the time or gate out the existing record first."
                    ]]);
                }
            }
        }
        // ── End duplicate guard ──────────────────────────────────────────────

        $eqt = EquipmentType::findOrFail($validated['equipment_type_id']);

        // Is the reefer machinery in use this visit? Null on a dry box — the
        // question does not arise. A reefer carrying dry cargo with the
        // compressor off is a NOR, and needs no service type, no plug session
        // and no PTI.
        //
        // Defaults follow what arrived: a laden reefer is running unless the
        // operator says otherwise (today's behaviour), an empty one is not
        // unless they say it is (feeder movements, pre-cooling).
        $reeferMode = $eqt->isReefer()
            ? ($validated['reefer_mode']
                ?? ($validated['cargo_status'] === 'laden' ? 'operating' : 'non_operating'))
            : null;

        // A reefer plug session is created below for laden, *operating* reefers.
        // The operator must choose its billing service type up front — never
        // defaulted. A NOR is not plugged, so it is not asked.
        $willPlugReefer = $validated['cargo_status'] === 'laden'
            && $eqt->isReefer()
            && $reeferMode === 'operating';
        if ($willPlugReefer && empty($validated['reefer_service_type'])) {
            return $this->validationResponse($request, ['reefer_service_type' => [
                'Please choose the reefer service type (Short-Term PTI or Long-Term Electricity) for this reefer container.',
            ]]);
        }

        // Seal policy: a laden gate-in must carry a seal, or a documented no-seal
        // reason, when the company enables the requirement; and an empty one must
        // carry none at all.
        if ($err = $this->sealPolicyError(
            'in',
            $validated['cargo_status'] === 'laden',
            $validated['seal_no'],
            $validated['no_seal_reason'] ?? null
        )) {
            return $this->validationResponse($request, ['seal_no' => [$err]]);
        }

        // Resolve actual gate-in datetime (admin can override; everyone else uses now())
        $gateInTime = (auth()->user()->can('yard.backdate') && !empty($validated['gate_in_time']))
            ? \Carbon\Carbon::parse($validated['gate_in_time'])
            : now();
        $gateInDate = $gateInTime->toDateString(); // date portion used for storage billing

        if ($err = $this->futureGateInError($gateInTime)) {
            return $this->validationResponse($request, ['gate_in_time' => [$err]]);
        }

        // Overtime receipt requirement (setting-gated): a gate-in outside normal
        // working hours needs a valid, paid OT receipt for its BL — unless an
        // authorized user overrides with a reason.
        $otEval = app(\App\Services\Overtime\GateInOvertimeValidator::class)->evaluate(
            $gateInTime,
            $validated['bl_number'] ?? null,
            $validated['ot_receipt_no'] ?? null,
            auth()->user()->can('gatein.ot.override'),
            $validated['ot_override_reason'] ?? null
        );
        if ($otEval['error']) {
            return $this->validationResponse($request, ['ot_receipt_no' => [$otEval['error']]]);
        }
        $otReceipt = $otEval['receipt']; // App\Models\OtReceipt|null

        // Create or update container record — preserve existing master profile fields on update
        $existing = ContainerNumbers::find($validated['container_no']);
        $containerData = [
            'equipment_type_id' => $eqt->id,
            'size'              => $eqt->size,
            'type_code'         => $eqt->type_code,
            'customer_id'       => $validated['customer_id'],
            'condition'         => $validated['condition'],
            'grade_id'          => $validated['grade_id'] ?? null,
            'cargo_status'      => $validated['cargo_status'],
            'status'            => 'in_yard',
            'status_changed_at' => now(),
            'available_since'   => null,  // arrived → out of the available pool until re-dispositioned
            'location_zone'     => $validated['location_zone'],
            'location_row'      => $validated['location_row'],
            'location_bay'      => $validated['location_bay'],
            'location_tier'     => $validated['location_tier'],
            'seal_no'           => $validated['seal_no'],
            'gate_in_date'      => $gateInDate,
            'gate_out_date'     => null,
        ];
        // Only set category on first creation (new container gets consignee default)
        if (!$existing) {
            $containerData['category'] = 'consignee';
        }
        // Master profile enrichment — only write fields that were actually submitted
        // (never overwrite existing master data with a blank value from the form)
        foreach (['tare_weight_kg', 'gross_weight_kg', 'max_payload_kg',
                  'manufacture_year', 'manufacturer', 'owner_code', 'owner_name',
                  'csc_plate_no', 'csc_expiry_date',
                  'ventilation_type', 'vent_count'] as $profileField) {
            if (isset($validated[$profileField]) && $validated[$profileField] !== null && $validated[$profileField] !== '') {
                $containerData[$profileField] = $validated[$profileField];
            }
        }
        // Resolve storage tariff for this customer + equipment type
        $tariffHeader = StorageMasterHeader::where('customer_id', $validated['customer_id'])
            ->where('is_active', true)
            ->where('valid_from', '<=', today())
            ->where(function ($q) {
                $q->whereNull('valid_to')->orWhere('valid_to', '>=', today());
            })
            ->latest('valid_from')
            ->first();

        $freeDays  = $tariffHeader?->default_free_days ?? 0;
        $dailyRate = $tariffHeader
            ? ($tariffHeader->details()->where('equipment_type_id', $validated['equipment_type_id'])->value('storage_rate') ?? 0)
            : 0;

        // The box on a hire return has a job already: the rent job it left on.
        // Opening a second one would split one round trip across two, leaving
        // the departure and the return unpairable and the rental days on
        // neither. A letting recorded before jobs existed has none, so the
        // return then belongs to the stay it is part of.
        $returnJob = $isHireReturn
            ? ($hire->lettingJob ?? app(\App\Services\ContainerCustodyService::class)->visitJob($existingContainer))
            : null;

        // ── One arrival, one record ─────────────────────────────────────────
        // The container, the movement, its job and its stay are saved together
        // or not at all (Rule 2.1). The job used to be created afterwards, in a
        // try/catch that only logged, so a failure left a movement with no job:
        // a visit nothing could complete, cost or bill against.
        try {
            [$container, $movement, $yardJob] = DB::transaction(function () use (
                $validated, $containerData, $jobType, $eqt, $gateInTime, $gateInDate, $otEval, $otReceipt,
                $reeferMode, $isHireReturn, $returnJob, $freeDays, $dailyRate
            ) {
                $container = Container::updateOrCreate(
                    ['container_no' => $validated['container_no']],
                    $containerData
                );

                $movement = GateMovement::create([
                    'container_id'     => $container->id,
                    'container_no'     => $container->container_no,
                    'job_type_id'      => $jobType->id,
                    'job_type_code'    => $jobType->job_type_code,
                    'customer_id'      => $validated['customer_id'],
                    'transporter_id'   => $validated['transporter_id'] ?? null,
                    'movement_type'    => 'in',
                    'eir_no'           => app(NumberSequenceService::class)->generate('gate_in'),
                    'size'             => $eqt->size,
                    'container_type'   => $eqt->type_code,
                    'ventilation_type' => $validated['ventilation_type'] ?? $container->effective_ventilation_type,
                    'vent_count'       => $validated['vent_count'] ?? $container->effective_vent_count,
                    'location_zone'   => $validated['location_zone'],
                    'location_row'    => $validated['location_row'],
                    'location_bay'    => $validated['location_bay'],
                    'location_tier'   => $validated['location_tier'],
                    'condition'       => $validated['condition'],
                    'grade_id'        => $validated['grade_id'] ?? null,
                    'cargo_status'    => $validated['cargo_status'],
                    'reefer_mode'     => $reeferMode,
                    'seal_no'         => $validated['seal_no'],
                    'no_seal_reason'  => $validated['no_seal_reason'] ?? null,
                    'vehicle_plate'   => $validated['vehicle_plate'],
                    'driver_name'     => $validated['driver_name'] ?? null,
                    'driver_ic'       => $validated['driver_ic'] ?? null,
                    'driver_phone'    => $validated['driver_phone'] ?? null,
                    'gate_in_time'    => $gateInTime,
                    'movement_status' => 'done',
                    'remarks'         => $validated['remarks'],
                    'created_by'      => auth()->id(),
                    // Import shipment information
                    'vessel_name'     => $validated['vessel_name'] ?? null,
                    'voyage_no'       => $validated['voyage_no'] ?? null,
                    'berthing_date'   => $validated['berthing_date'] ?? null,
                    'bl_number'       => $validated['bl_number'] ?? null,
                    'do_expiry_date'  => $validated['do_expiry_date'] ?? null,
                    'fcl_expiry_date' => $validated['fcl_expiry_date'] ?? null,
                    'consignee'       => $validated['consignee'] ?? null,
                    // Overtime receipt linkage
                    'ot_receipt_id'      => $otReceipt?->id,
                    'is_overtime'        => (bool) ($otEval['is_overtime'] ?? false),
                    'ot_override_reason' => ! empty($otEval['override']) ? ($validated['ot_override_reason'] ?? null) : null,
                ]);

                if ($isHireReturn) {
                    $yardJob = $returnJob
                        ?? throw new \RuntimeException('this container is coming back from a rental, but neither the rental nor its stay has a job.');
                } else {
                    ['job_no' => $jobNo, 'job_seq' => $jobSeq] = YardJob::generateJobNo($jobType);

                    $yardJob = YardJob::create([
                        'job_no'          => $jobNo,
                        'job_seq'         => $jobSeq,
                        'job_type_id'     => $jobType->id,
                        'job_type_code'   => $jobType->job_type_code,
                        'type_short_code' => $jobType->type_short_code,
                        'customer_id'     => $validated['customer_id'],
                        'status'          => 'open',
                        'started_at'      => $gateInTime,
                        'return_reason'   => $jobType->job_type_code === 'EMPTY_RETURN'
                                                ? ($validated['return_reason'] ?? null)
                                                : null,
                        'created_by'      => auth()->id(),
                    ]);
                }

                $movement->update(['yard_job_id' => $yardJob->id]);

                // The stay. Not on a hire return: storage for this container is
                // already suspended -- by the lease, which left a zero-rated
                // `lease_in` row, or by the letting itself, which left an
                // `on_hire` one -- and opening a billable `normal` row here
                // would start charging the shipping line again for a box the
                // yard is still paying *them* rent on. The suspension ends when
                // the hire does, and ContainerHireService::offHire() opens the
                // resumed row then, carrying the original free-day anchor.
                if (! $isHireReturn) {
                    YardStorage::create([
                        'container_id'     => $container->id,
                        // Identifies THIS stay. gate_in_date alone cannot: a container gated out
                        // and back in on one date produces two rows sharing the date.
                        'gate_movement_id' => $movement->id,
                        // The stay belongs to the visit's job (job costing, Rule 5.4).
                        'yard_job_id'      => $yardJob->id,
                        'customer_id'      => $validated['customer_id'],
                        'gate_in_date'     => $gateInDate,
                        'free_days'        => $freeDays,
                        'daily_rate'       => $dailyRate,
                    ]);
                }

                return [$container, $movement, $yardJob];
            });
        } catch (\Throwable $e) {
            \Log::error('[GateIn] Not saved: ' . $e->getMessage());

            return $this->validationResponse($request, ['container_no' => [
                'The gate-in was not saved: ' . $e->getMessage(),
            ]]);
        }

        $yardJobNo = $yardJob->job_no;

        // Consume one container off the OT receipt for this out-of-hours gate-in.
        if ($otReceipt) {
            app(\App\Services\Overtime\OtReceiptService::class)->markUtilized($otReceipt);
        }

        // Save OCR-captured images
        $this->saveMovementOcrImages($movement, $validated);

        // Remember the driver in the master (best-effort — never break the gate flow).
        $this->rememberDriver($validated['driver_name'] ?? null, $validated['driver_ic'] ?? null, $validated['driver_phone'] ?? null);

        // Save gate-in photos via DocumentManager
        $photoError = null;
        if (!empty($validated['photos'])) {
            try {
                $this->saveMovementPhotos($movement, $validated['photos']);
            } catch (\Throwable $e) {
                $photoError = 'Movement saved, but photo upload failed: ' . $e->getMessage();
            }
        }

        // Update yard slot only when a slot was selected
        if (!empty($validated['location_zone'])) {
            YardLocation::where([
                'zone' => $validated['location_zone'],
                'row'  => $validated['location_row'],
                'bay'  => $validated['location_bay'],
                'tier' => $validated['location_tier'],
            ])->update([
                'container_id'    => $container->id,
                'status'          => 'occupied',
                'last_updated_at' => now(),
            ]);
        }

        // ── Close the letting ───────────────────────────────────────────────
        // The renter has brought the box back, so the letting is over: its job
        // completes and, where the letting suspended storage of its own, the
        // original customer's resumes. The lease above it stays open — the box
        // can be let again tomorrow, and that will be a new sub-job under the
        // same lease.
        //
        // Non-blocking, like the other post-movement steps. The arrival is a
        // fact once it is recorded; a failure to close the paperwork must not
        // send the truck away again.
        $hireWarning = null;

        if ($isHireReturn) {
            try {
                if ($hire->letting->on_hire_date->gte($gateInTime->copy()->startOfDay())) {
                    // offHire() requires the period to span at least a day, so a
                    // same-day return cannot be closed automatically. Left open
                    // rather than forced, because shortening a rental to nothing
                    // is a commercial decision and not a gate one.
                    $hireWarning = "Container {$container->container_no} came back on the day it went out, so "
                        . 'its hire could not be closed automatically. Close it on the Hire screen with the '
                        . 'agreed period.';
                } else {
                    app(\App\Services\ContainerHireService::class)->offHire(
                        $hire->letting,
                        [
                            'off_hire_date'  => $gateInDate,
                            'off_hire_notes' => 'Closed automatically at gate-in ' . $movement->eir_no,
                        ],
                        auth()->id(),
                    );
                }
            } catch (\Throwable $e) {
                \Log::error('[GateIn] Hire close failed: ' . $e->getMessage());
                $hireWarning = "Container {$container->container_no} was gated in, but its hire could not be "
                    . 'closed automatically: ' . $e->getMessage() . ' Close it on the Hire screen.';
            }
        }

        // Auto-create a pending reefer plug session for laden reefer containers
        // Non-blocking: any failure here must not abort a successful gate-in
        try {
            // Exactly the condition that demanded a service type above, so the
            // two can never disagree about whether this box gets plugged.
            if ($willPlugReefer) {
                \App\Models\ReeferPlugSession::create([
                    'container_id'    => $container->id,
                    'gate_movement_id'=> $movement->id,
                    'yard_job_id'     => $yardJob?->id,
                    'customer_id'     => $validated['customer_id'],
                    'service_type'    => $validated['reefer_service_type'] ?? 'long_term',
                    'status'          => 'pending',
                    'created_by'      => auth()->id(),
                    'updated_by'      => auth()->id(),
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning('[GateIn] Reefer plug session creation failed: ' . $e->getMessage());
        }

        // Auto-place a customs hold when the container enters under a customs-hold job.
        try {
            if ($jobType->job_type_code === 'CUSTOMS_HOLD_IN') {
                app(\App\Services\HoldService::class)->place($container, 'customs', 'Auto-placed on Customs Hold In gate-in', auth()->id());
            }
        } catch (\Throwable $e) {
            \Log::warning('[GateIn] Customs auto-hold failed: ' . $e->getMessage());
        }

        // Link guard capture if this gate-in originated from the Guard Post queue
        if ($request->filled('guard_capture_id')) {
            GuardCapture::where('id', $request->guard_capture_id)
                ->where('status', 'cleared')
                ->whereNull('linked_gate_movement_id')
                ->update(['linked_gate_movement_id' => $movement->id]);
        }

        NotificationService::notifyAll(
            'Gate IN - ' . $container->container_no,
            ($container->customer->name ?? 'Unknown') . ' · ' . ($container->condition ?? ''),
            'info',
            route('yard.movements.edit', $movement)
        );

        $gpNote = "Gate IN recorded for {$container->container_no}.";
        if ($yardJobNo) {
            $gpNote .= "  Job No: <strong>{$yardJobNo}</strong>";
            if (isset($yardJob)) {
                $gpNote .= '  &mdash;  <a href="' . route('yard.jobs.show', $yardJob) . '" style="color:#93c5fd;">View Job &rarr;</a>';
            }
        }

        $redirect = redirect()->route('yard.movements.gate-pass', $movement)
            ->with('gp_note', $gpNote);

        // Surface any soft warnings together (photo save + ISO 6346 check digit).
        $warnings = [];
        if ($photoError) {
            $warnings[] = $photoError;
        }
        if (! \App\Support\Iso6346::checkDigitValid($container->container_no)) {
            $warnings[] = "Container {$container->container_no} fails the ISO 6346 check digit - please verify it against the box.";
        }
        if ($w = $this->noGuardCaptureWarning($request)) {
            $warnings[] = $w;
        }
        // Collected here rather than flashed where it arises: the redirect below
        // sets `warning` wholesale, so a flash written earlier is overwritten.
        if ($hireWarning) {
            $warnings[] = $hireWarning;
        }
        if ($warnings) {
            $redirect->with('warning', implode('  ', $warnings));
        }

        return $redirect;
    }

    /**
     * Optional nudge (Phase B): when Guard Post is on and the operator opted into
     * the reminder, flag a gate movement that isn't linked to a cleared capture.
     * Non-blocking — returns the message, or null when it shouldn't fire.
     */
    private function noGuardCaptureWarning(Request $request): ?string
    {
        if ($request->filled('guard_capture_id')) {
            return null; // a capture was linked — nothing to warn about
        }

        $cs = \App\Models\CompanySetting::current();
        if (! $cs->enable_guard_post || ! $cs->guardpost_warn_no_capture) {
            return null;
        }

        return 'Recorded without a linked Guard Post capture - check the Review Queue if a capture exists.';
    }

    /**
     * Upsert a driver into the master from a movement's captured details.
     * Best-effort: a master write must never break the gate flow, so any failure
     * is logged and swallowed.
     */
    private function rememberDriver(?string $name, ?string $nic, ?string $phone): void
    {
        try {
            app(\App\Services\DriverService::class)->remember($name, $nic, $phone, auth()->id());
        } catch (\Throwable $e) {
            \Log::warning('[Gate] Driver master upsert failed: ' . $e->getMessage());
        }
    }

    /**
     * Return validation errors in the shape the caller expects: a 422 JSON payload
     * for the gate form's AJAX submit (so it shows the message inline and keeps the
     * operator on the form), or a redirect-back with the errors flashed for a normal
     * request. The gate form posts via fetch with X-Requested-With, and its handler
     * surfaces field messages from a 422 — a plain redirect-back would be silently
     * followed and the flashed error lost.
     *
     * @param  array<string, array<int, string>>  $errors
     */
    private function validationResponse(Request $request, array $errors)
    {
        if ($request->ajax() || $request->wantsJson()) {
            $first = collect($errors)->flatten()->first();
            return response()->json(['message' => $first ?? 'Validation failed.', 'errors' => $errors], 422);
        }

        return redirect()->back()->withErrors($errors)->withInput();
    }

    /** Documented reasons a laden container may legitimately move without a seal. */
    public const NO_SEAL_REASONS = ['lcl', 'customs_exam', 'broken_missing', 'special_equipment', 'other'];

    /**
     * Seal policy for laden moves. When require_seal_for_laden is on, a laden
     * gate movement must carry a seal number, or a documented no-seal reason
     * (LCL, customs exam, broken/missing, special equipment). Returns the
     * validation message to raise on `seal_no`, or null when the move is allowed.
     */
    /**
     * How far ahead of the server a typed gate time may sit before it counts as
     * the future.
     *
     * The operator types this on a workstation whose clock is its own. A minute
     * or two ahead is a clock, not an intention, and rejecting a value that
     * plainly means "now" would teach people to distrust the rule. Anything
     * beyond this is a mistyped date.
     */
    private const GATE_TIME_FUTURE_GRACE_MINUTES = 5;

    /**
     * Rule A — a gate-in may not be in the future.
     *
     * Expected arrivals belong in `container_bookings`; `gate_movements` records
     * what happened at the gate, so a future timestamp there is always an error.
     * This only ever fires for a `yard.backdate` holder who typed a value —
     * everyone else gets `now()`, which cannot be ahead of itself.
     */
    private function futureGateInError(?\Carbon\Carbon $gateInTime): ?string
    {
        if (! $gateInTime || $gateInTime->lte(now()->addMinutes(self::GATE_TIME_FUTURE_GRACE_MINUTES))) {
            return null;
        }

        return "The Gate-In time ({$gateInTime->format('d M Y H:i')}) is in the future. "
            . "A gate movement records what has already happened - check the date, "
            . "and use a booking if you are recording an expected arrival.";
    }

    /**
     * Rule B — a gate-out may not be earlier than the gate-in it closes.
     *
     * **Same-day turnarounds stay legal, and the comparison is `>=` for two
     * separate reasons.** In at 08:00 and out at 17:00 obviously passes. The
     * case that would break under a stricter rule is a same-day pair recorded
     * date-only: both ends land on 00:00:00 and are exactly equal, so "strictly
     * after" would reject precisely the movement this rule is meant to allow.
     *
     * What is still rejected on one date is in at 14:00 and out at 09:00. That
     * is not a turnaround, it is a contradiction — and the live database had one
     * (`TRHU4193252`, in 14:43 and out 13:09 on the same afternoon).
     *
     * The message names the same-day case on purpose. Someone reading it has a
     * container in front of them and a queue behind, and the wrong correction to
     * reach for is the date.
     */
    private function gateOutOrderError(?\Carbon\Carbon $gateOutTime, ?\Carbon\Carbon $gateInTime): ?string
    {
        // No arrival on record is a different defect — a container released with
        // no gate-in, which the M&R ladder carries as `released_no_movement`.
        // There is nothing to compare against, so this rule stays silent.
        if (! $gateOutTime || ! $gateInTime || $gateOutTime->gte($gateInTime)) {
            return null;
        }

        return "The Gate-Out time ({$gateOutTime->format('d M Y H:i')}) is before this "
            . "container's Gate-In ({$gateInTime->format('d M Y H:i')}). "
            . "A same-day turnaround is fine - check the time, not the date.";
    }

    /**
     * Whether a typed timestamp actually differs from the one on record.
     *
     * The edit form re-submits every field, so "the operator supplied a gate
     * time" is not the same question as "the operator changed it". Only the
     * second one should be validated — see the call site for why that matters
     * with imperfect historic data.
     */
    private function gateTimeChanged(?\Carbon\Carbon $current, ?\Carbon\Carbon $proposed): bool
    {
        if (! $proposed) {
            return false;
        }

        return ! $current || ! $proposed->eq($current);
    }

    /**
     * The other half of this movement's visit, through the one pairing rule the
     * app uses — job link first, chronological fallback.
     *
     * `MovementVisits` lives under Reporting because that is what asked for it
     * first, but the question it answers is not a reporting question, and the
     * alternative here would be a fourth place that decides which movements
     * belong together.
     *
     * @return array{gate_in:?GateMovement,gate_out:?GateMovement,days:?int,open:bool}
     */
    private function visitCounterpart(GateMovement $movement): array
    {
        return app(\App\Services\Reporting\MovementVisits::class)
            ->for(collect([$movement]))[$movement->id]
            ?? ['gate_in' => null, 'gate_out' => null, 'days' => null, 'open' => false];
    }

    /**
     * Seal policy for one gate movement, both directions of the rule.
     *
     * **A laden box should carry a seal** — optional until a yard turns
     * `require_seal_for_laden` on, and satisfiable with a documented no-seal
     * reason, because a laden box legitimately moves unsealed (LCL, a customs
     * examination, a seal found broken).
     *
     * **An empty box must not.** There is nothing to seal, so a seal number on
     * one is always a mistake, and which mistake matters: either a seal typed
     * into the wrong row, or a cargo status left at Empty on a box that is
     * actually loaded. The second is the expensive one — `cargo_status` selects
     * the storage and handling tariff rows, so a laden box recorded as empty is
     * billed at the empty rate for its whole stay, and the seal in the field
     * beside it is the only evidence anything is wrong.
     *
     * Which is why this refuses the save rather than clearing the seal.
     * Clearing it would destroy the one hint that the cargo status is the thing
     * at fault, and do it silently. The operator is asked to say which it was.
     *
     * `$direction` picks the setting: the two gates are separately switchable,
     * because an arrival's cargo status drives what the stay is billed while a
     * departure is usually made against a release order that already says what
     * is inside.
     *
     * @param  'in'|'out'  $direction
     */
    private function sealPolicyError(string $direction, bool $isLaden, ?string $sealNo, ?string $reason): ?string
    {
        $settings = \App\Models\CompanySetting::current();

        if (! $isLaden) {
            $enforced = $direction === 'out'
                ? $settings->block_seal_on_empty_out
                : $settings->block_seal_on_empty_in;

            if (! $enforced || blank($sealNo)) {
                return null;
            }

            return 'This container is recorded as Empty but carries Seal Number "' . $sealNo . '". '
                 . 'An empty container has nothing to seal. Clear the seal number - or, if the box is '
                 . 'actually loaded, change Laden / Empty to Laden so it is billed correctly.';
        }

        if (! $settings->require_seal_for_laden) {
            return null; // policy off
        }
        if (filled($sealNo) || filled($reason)) {
            return null; // sealed, or a documented exception was given
        }

        return 'Seal Number is required for a laden container. Enter the seal number - '
             . 'or, if you want to leave it blank, select a No-seal reason '
             . '(LCL, customs exam, broken/missing, or special equipment).';
    }

    public function gateOut(Request $request)
    {
        $validated = $request->validate([
            'container_no'  => [
                'required', 'string',
                'exists:containers,container_no',
                function ($attr, $val, $fail) {
                    $c = ContainerNumbers::find($val);
                    // Releasable dispositions: in the yard (in_yard), sound stock
                    // (available) or booked (reserved). An 'in_repair' box must finish
                    // repair first; 'released' has already left.
                    if ($c && !in_array($c->status, ['in_yard', 'available', 'reserved'], true)) {
                        if ($c->status === 'in_repair') {
                            // Name the work order and the stage it is stuck at —
                            // "under repair" alone tells someone at the gate
                            // nothing about what to chase. The rule is unchanged;
                            // only the message is more specific.
                            $detail = app(\App\Services\ContainerMrStatusService::class)->repairBlockDetail($c);
                            $reason = $detail
                                ? "it is under repair ({$detail}) - complete or close the work order first"
                                : 'it is under repair - complete or close the work order first';
                        } else {
                            $reason = "its status is '{$c->status}'";
                        }
                        $fail("Container {$val} cannot be gated out: {$reason}.");
                    }
                },
            ],
            'vehicle_plate'  => ['required', 'string', 'max:20'],
            'transporter_id' => ['nullable', 'exists:customers,id'],
            'reefer_mode'    => ['nullable', 'in:operating,non_operating'],
            'driver_name'    => ['required', 'string', 'max:255'],
            'driver_ic'      => ['required', 'string', 'max:30'],
            'driver_phone'   => ['nullable', 'string', 'max:20'],
            'release_order'  => ['nullable', 'string', 'max:50'],
            'seal_no'        => ['nullable', 'string', 'max:20'],
            'no_seal_reason' => ['nullable', 'string', 'in:' . implode(',', self::NO_SEAL_REASONS)],
            'seal_change_reason' => ['nullable', 'string', 'max:255'],
            'grade_id'       => ['nullable', 'exists:container_grades,id'],
            // Purpose + booking (export release)
            'gate_out_purpose'     => ['nullable', 'string', 'max:30'],
            'container_booking_id' => ['nullable', 'integer', 'exists:container_bookings,id'],
            // Hold override (authorised users only)
            'hold_override'        => ['nullable', 'boolean'],
            'hold_override_reason' => ['nullable', 'string', 'max:255'],
            // Export information
            'loading_vessel' => ['nullable', 'string', 'max:100'],
            'loading_voyage' => ['nullable', 'string', 'max:50'],
            'sailing_date'   => ['nullable', 'date'],
            'shipper'        => ['nullable', 'string', 'max:150'],
            'remarks'        => ['nullable', 'string'],
            'gate_out_time'  => ['nullable', 'string', 'max:20'],
            'photos'              => ['nullable', 'array', 'max:5'],
            'photos.*'            => ['image', 'max:5120'],
            'container_ocr_image' => ['nullable', 'image', 'max:20480'],
            'plate_ocr_image'     => ['nullable', 'image', 'max:20480'],
        ]);

        // These nullable fields are read directly (without a ?? guard) when the
        // movement row is built below. The browser form always posts them (empty),
        // but a partial API / mobile payload may omit them — and a key absent from
        // the validated set would fatal on "Undefined array key" (this app converts
        // warnings to exceptions). Backfill nulls for any that are missing; the
        // union keeps submitted values. Mirrors the same guard in gateIn().
        $validated += ['release_order' => null, 'remarks' => null];

        $container = ContainerNumbers::findOrFail($validated['container_no']);

        // ── Hire / rental context ───────────────────────────────────────────
        // What this container's agreements mean at the gate: whether the yard
        // holds it on hire from its line, whether it is let out to a renting
        // customer, and — the part that reaches every report — which job a
        // movement for it must carry.
        //
        // This used to be a flat refusal of any container with an active hire.
        // That was right when a hire was a paper record with no job behind it,
        // and wrong now: a letting exists precisely so the renter can drive the
        // box away, and blocking the release left the yard unable to perform
        // the agreement it had just recorded. See HireGateState::releaseBlock().
        //
        // The same object answers the gate *form* in containerLookup(), so the
        // warning on screen and the decision on submit cannot disagree.
        $hire = app(\App\Services\HireGateService::class)->forContainer($container);

        if ($hireBlock = $hire->releaseBlock()) {
            return $this->validationResponse($request, ['container_no' => [
                "Container {$container->container_no} cannot be gated out. {$hireBlock}",
            ]]);
        }

        // ── Booking / export-release context ────────────────────────────────
        // The release may fulfil a booking either because the container was
        // pre-reserved, or via reserve-at-gate (a booking chosen now, matching an
        // open line by size/type). Export-Release purposes expect a booking; the
        // enforce_export_booking setting makes that a hard rule instead of a warning.
        //
        // A container leaving under an open letting is leaving with its renter;
        // there is no second reading of that movement, so the purpose is
        // settled here rather than trusted from the form. The form preselects
        // and locks the same value, so this only bites on a stale tab or an API
        // client that guessed.
        $purposeCode  = $hire->suggestedOutPurpose() ?? $validated['gate_out_purpose'] ?? null;
        $purpose      = $purposeCode
            ? \App\Models\YardJobType::where('job_type_code', $purposeCode)->where('movement_direction', 'gate_out')->first()
            : null;
        $needsBooking = (bool) ($purpose?->booking_applicable);

        $reservedLine = $container->status === 'reserved' ? $container->bookingLine : null;
        $gateLine     = $reservedLine;

        if (!$gateLine && !empty($validated['container_booking_id'])) {
            $booking = \App\Models\ContainerBooking::with('lines')->find($validated['container_booking_id']);
            // Match a line with a genuinely free slot (unallocated > 0, not just
            // not-yet-released), preferring an exact grade match when the container
            // is graded — mirrors the allocation rules so counters can't overshoot.
            $lines   = $booking?->lines->filter(fn ($l) => $l->size === $container->size
                && $l->type_code === $container->type_code
                && $l->unallocated > 0) ?? collect();
            $gateLine = $lines->first(fn ($l) => $l->grade_id && $l->grade_id === $container->grade_id)
                ?? $lines->first();
        }

        if ($needsBooking && !$gateLine) {
            if ((bool) (\App\Models\CompanySetting::current()->enforce_export_booking ?? false)) {
                return $this->validationResponse($request, ['container_no' => [
                    "An export release requires a booking, but no matching open booking line was found for {$container->container_no}.",
                ]]);
            }
            session()->flash('warning', "Container {$container->container_no} was released for export without a booking reservation.");
        }

        // ── Hold block ───────────────────────────────────────────────────────
        // A held container cannot be gated out — except a Customs Release, which is
        // the flow that clears the customs hold. An authorised user (containers.hold)
        // may override any other hold with a reason.
        if ($container->isHeld() && $purposeCode !== 'CUSTOMS_RELEASE') {
            $overriding = $request->boolean('hold_override')
                && auth()->user()->can('containers.hold')
                && filled($request->input('hold_override_reason'));

            if (!$overriding) {
                $holdList = $container->activeHolds()->pluck('hold_type')
                    ->map(fn ($t) => str_replace('_', ' ', $t))->implode(', ');
                return $this->validationResponse($request, ['container_no' => [
                    "Container {$container->container_no} is on hold ({$holdList}) and cannot be gated out. "
                    . 'Clear the hold, or an authorised user can override with a reason.',
                ]]);
            }
        }

        // The customer belongs to the visit, not to the box. Gate-out used to
        // read $container->customer_id — which gate-in overwrites every visit
        // and the master edit screen can change at any time — so a container
        // could leave under a different party than it arrived under.
        //
        // Linking the gate-out to the gate-in's job also makes visit pairing
        // exact rather than the chronological guess it falls back to when a
        // gate-out has no job (see ContainerInquiryService::buildGateOutMap).
        $custody      = app(\App\Services\ContainerCustodyService::class);
        $visitGateIn  = $custody->latestGateIn($container);
        $visitCustomer = $custody->visitCustomerId($container);

        // Which job this departure belongs to.
        //
        // Ordinarily the stay's — the box arrived under the line's job and is
        // leaving under it. But when the container is out on a letting, the
        // stay's job says the shipping line took their own container away,
        // which is the opposite of what happened. The letting's job says the
        // renter did, and `movement -> job -> holder` then names them with no
        // column of its own, so the gate log, Container Inquiry and the P&L
        // roll-up all report it correctly without being taught about hires.
        //
        // The stay is not lost: the letting's job is a sub-job of the lease,
        // whose own parent is the stay, so the whole chain is one walk up
        // `parent_job_id` from the movement.
        //
        // With no letting running this is exactly the old expression, so every
        // ordinary release is unchanged.
        $visitJobId   = $hire->lettingJob?->id ?? $visitGateIn?->yard_job_id;

        // ── Reefer PTI gate ──────────────────────────────────────────────────
        // A reefer released for export must carry a valid (passing, unexpired) PTI.
        // The gate fires on an export-booking release (EXPORT_RELEASE) or any
        // reefer-applicable purpose (REEFER_OUT) — driven by the job-type flags,
        // not hard-coded codes. enforce_reefer_pti makes it a hard block; else warn.
        //
        // **Read from the departure, not the arrival.** A PTI tests refrigeration
        // that is about to be used, so what matters is how the box is leaving. A
        // container that arrived as a NOR may be going out loaded with reefer
        // cargo and genuinely needs one; one that arrived operating may be
        // leaving as a NOR and does not. Defaulting to the arrival keeps
        // today's behaviour for the ordinary case, where nobody changes it.
        $departingReeferMode = $container->isReefer()
            ? ($validated['reefer_mode'] ?? $visitGateIn?->reefer_mode ?? 'operating')
            : null;

        $reeferRelease = $needsBooking || (bool) ($purpose?->reefer_applicable);
        if ($container->isReefer()
            && $departingReeferMode === 'operating'
            && $reeferRelease
            && !$container->hasValidPti()) {
            if ((bool) (\App\Models\CompanySetting::current()->enforce_reefer_pti ?? false)) {
                return $this->validationResponse($request, ['container_no' => [
                    "Reefer {$container->container_no} has no valid PTI on record and cannot be released. "
                    . 'Record a passing pre-trip inspection first.',
                ]]);
            }
            session()->flash('warning', "Reefer {$container->container_no} was released without a valid PTI.");
        }

        // ── Reefer plug session gate ─────────────────────────────────────────
        // A laden reefer gated in under a plug service opens a `pending`
        // session. Gate-out used to close it as `not_plugged` in silence -- and
        // `not_plugged` is excluded from electricity billing by two separate
        // conditions, so the container never reached an invoice and nothing
        // said so.
        //
        // `pending` here means one of two things and the system cannot tell
        // them apart: the box was never physically plugged, in which case
        // billing nothing is right; or it ran on power all stay and nobody
        // recorded it, which is revenue lost. The operator at the gate is the
        // only person who knows, so the question gets asked here.
        //
        // An `active` session is deliberately not caught: it has a plug-in, and
        // the close below stamps its plug-out, so it bills correctly.
        if ($pending = $this->pendingPlugSession($container)) {
            if ((bool) (\App\Models\CompanySetting::current()->enforce_reefer_plug_session ?? false)) {
                return $this->validationResponse($request, ['container_no' => [
                    "Reefer {$container->container_no} has a plug session with no plug-in recorded, "
                    . 'so it cannot be billed for electricity. Record the plug-in and plug-out times in '
                    . 'Reefer Sessions before releasing it — or cancel the session if the container '
                    . 'never ran on power.',
                ]]);
            }

            session()->flash('warning',
                "Reefer {$container->container_no} left with no plug-in recorded, so it will not be "
                . 'billed for electricity. If it was running, record the times in Reefer Sessions '
                . '(the session is now marked "Not Plugged In") and the charge can still be raised.');
        }

        // What the box is carrying, read from the visit, not the master
        // (Rule 4). Gate-in writes the master's cargo status and seal once,
        // and a correction on the movement edit screen never reaches it. So a
        // laden box gated in without a seal and given one afterwards was
        // refused here with the seal field empty.
        $visitState = \App\Support\ContainerVisitState::for($container);

        // The seal this departure records. A request that does not send the
        // field at all (an API client, an older form) carries the arrival's
        // seal over rather than recording none. A seal that *is* sent, blank
        // included, is the clerk's, and is compared with the arrival below.
        $sealOut = $request->has('seal_no')
            ? ($validated['seal_no'] ?? null)
            : $visitState->sealNo;

        // Seal policy: a laden gate-out must carry a seal, or a documented no-seal
        // reason, when the company enables the requirement; and an empty one must
        // carry none. Laden status comes from the visit, not the form.
        if ($err = $this->sealPolicyError(
            'out',
            $visitState->isLaden(),
            $sealOut,
            $validated['no_seal_reason'] ?? null
        )) {
            return $this->validationResponse($request, ['seal_no' => [$err]]);
        }

        // A laden box leaving with a different seal from the one it arrived
        // with: allowed, because seals are replaced (customs examination, a
        // broken seal), but only with a reason (D9). The form pre-fills the
        // arrival's seal, so this asks only when someone actually changed it.
        $sealChanged = $visitState->sealChangedTo($sealOut);

        if ($sealChanged && blank($validated['seal_change_reason'] ?? null)) {
            return $this->validationResponse($request, ['seal_change_reason' => [
                "Container {$container->container_no} arrived with seal {$visitState->sealNo}. "
                . 'Give the reason the seal is different at gate-out, or restore the original seal.',
            ]]);
        }

        // Resolve actual gate-out datetime — admin can override, others use now()
        $gateOutTime = (auth()->user()->can('yard.backdate') && !empty($validated['gate_out_time']))
            ? \Carbon\Carbon::parse($validated['gate_out_time'])
            : now();
        $gateOutDate = $gateOutTime->toDateString();

        // Rule B, using the gate-in the custody lookup just resolved — no extra
        // query, and the same gate-in the movement is about to be linked to.
        if ($err = $this->gateOutOrderError($gateOutTime, $visitGateIn?->gate_in_time)) {
            return $this->validationResponse($request, ['gate_out_time' => [$err]]);
        }

        // Record gate movement
        $movement = DB::transaction(function () use ($container, $validated, $gateOutTime, $purposeCode, $gateLine, $visitJobId, $visitCustomer, $departingReeferMode, $visitState, $sealChanged, $sealOut) {
            return GateMovement::create([
                'container_id'     => $container->id,
                'container_no'     => $container->container_no,
                'yard_job_id'      => $visitJobId,
                'customer_id'      => $visitCustomer,
                'transporter_id'   => $validated['transporter_id'] ?? null,
                'movement_type'    => 'out',
                'eir_no'           => app(NumberSequenceService::class)->generate('gate_out'),
                'size'             => $container->size,
                'container_type'   => $container->type_code,
                'ventilation_type' => $container->effective_ventilation_type,
                'vent_count'       => $container->effective_vent_count,
                'location_zone'   => $container->location_zone,
                'location_row'    => $container->location_row,
                'location_bay'    => $container->location_bay,
                'location_tier'   => $container->location_tier,
                'condition'       => $container->condition,
                'grade_id'        => $validated['grade_id'] ?? $container->grade_id,
                // From the visit (arrival, or a cargo transfer since), so the
                // departure and the CODECO sent from it agree with the arrival.
                'cargo_status'    => $visitState->cargoStatus,
                // How the box is leaving. The PTI gate above read this, and the
                // Daily Movements screen shows it, so a departure that differs
                // from its arrival is visible rather than inferred.
                'reefer_mode'     => $departingReeferMode,
                'vehicle_plate'   => $validated['vehicle_plate'],
                'driver_name'     => $validated['driver_name'],
                'driver_ic'       => $validated['driver_ic'],
                'driver_phone'    => $validated['driver_phone'] ?? null,
                'release_order'   => $validated['release_order'],
                'seal_no'         => $sealOut,
                'no_seal_reason'  => $validated['no_seal_reason'] ?? null,
                'seal_change_reason' => $sealChanged ? trim($validated['seal_change_reason']) : null,
                'gate_out_time'   => $gateOutTime,
                'movement_status' => 'done',
                'remarks'         => $validated['remarks'],
                'created_by'      => auth()->id(),
                // Export information
                'loading_vessel'  => $validated['loading_vessel'] ?? null,
                'loading_voyage'  => $validated['loading_voyage'] ?? null,
                'sailing_date'    => $validated['sailing_date'] ?? null,
                'shipper'         => $validated['shipper'] ?? null,
                // Purpose + booking fulfilled
                'gate_out_purpose'     => $purposeCode,
                'container_booking_id' => $gateLine?->container_booking_id ?? ($validated['container_booking_id'] ?? null),
            ]);
        });

        // Save OCR-captured images
        $this->saveMovementOcrImages($movement, $validated);

        // A changed seal gets its own audit line, so it can be found by
        // searching the trail rather than by diffing a creation snapshot.
        if ($sealChanged) {
            \App\Services\AuditService::log(
                event: 'gate-out',
                module: 'yard',
                description: "Seal changed at gate-out - {$container->container_no}: "
                    . "{$visitState->sealNo} at gate-in, " . ($movement->seal_no ?: 'none') . ' at gate-out. '
                    . "Reason: {$movement->seal_change_reason}",
                reference: $container->container_no,
                subject: $movement,
                properties: [
                    'old' => ['seal_no' => $visitState->sealNo, 'gate_in_movement_id' => $visitState->arrival?->id],
                    'new' => ['seal_no' => $movement->seal_no, 'seal_change_reason' => $movement->seal_change_reason],
                ],
            );
        }

        // Remember the driver in the master (best-effort — never break the gate flow).
        $this->rememberDriver($validated['driver_name'] ?? null, $validated['driver_ic'] ?? null, $validated['driver_phone'] ?? null);

        // Link guard capture if this gate-out originated from the Guard Post queue
        if ($request->filled('guard_capture_id')) {
            GuardCapture::where('id', $request->guard_capture_id)
                ->where('status', 'cleared')
                ->whereNull('linked_gate_movement_id')
                ->update(['linked_gate_movement_id' => $movement->id]);
        }

        // Save gate-out photos via DocumentManager
        $photoError = null;
        if (!empty($validated['photos'])) {
            try {
                $this->saveMovementPhotos($movement, $validated['photos']);
            } catch (\Throwable $e) {
                $photoError = 'Movement saved, but photo upload failed: ' . $e->getMessage();
            }
        }

        // Finalise open storage record — use actual gate-out date
        $storage = YardStorage::where('container_id', $container->id)
            ->whereNull('gate_out_date')
            ->whereIn('hire_type', ['normal', 'resumed'])
            ->latest('gate_in_date')
            ->first();

        if ($storage) {
            $gateOutCarbon = \Carbon\Carbon::parse($gateOutDate);
            // For resumed storage after off-hire, billing_gate_in_date is the original
            // physical gate-in date; free-days already consumed before hire must be
            // subtracted from the allowance so the customer isn't double-credited.
            $billingGateIn       = $storage->billing_gate_in_date;
            $daysConsumedBefore  = max(0, (int) $billingGateIn->diffInDays($storage->gate_in_date));
            $freeDaysRemaining   = max(0, $storage->free_days - $daysConsumedBefore);
            $totalDays           = max(1, (int) $storage->gate_in_date->diffInDays($gateOutCarbon));
            $chargeableDays      = max(0, $totalDays - $freeDaysRemaining);
            $subtotal       = $chargeableDays * $storage->daily_rate;

            $storage->update([
                'gate_out_date'   => $gateOutDate,
                'total_days'      => $totalDays,
                'chargeable_days' => $chargeableDays,
                'subtotal'        => $subtotal,
                'total_charge'    => $subtotal,
            ]);
        }

        // Auto-close any active reefer plug sessions for this container (non-blocking)
        try {
            \App\Models\ReeferPlugSession::where('container_id', $container->id)
                ->whereIn('status', ['pending', 'active'])
                ->each(function ($session) use ($movement, $gateOutTime) {
                    $updates = [
                        'gate_out_movement_id' => $movement->id,
                        'updated_by'           => auth()->id(),
                    ];
                    if ($session->isActive()) {
                        $updates['plug_out_at'] = $gateOutTime;
                        $updates['status']      = 'completed';
                    } else {
                        // Still pending: the box left without a plug-in ever being
                        // recorded. This used to close as `completed`, which read
                        // as "billed work finished" on the screen, inflated Ready
                        // to Bill, and reached ReeferBillingService only to be
                        // dropped for want of timestamps — a container missing
                        // from an electricity invoice with nothing said.
                        $updates['status'] = 'not_plugged';
                    }
                    $session->update($updates);
                });
        } catch (\Throwable $e) {
            \Log::warning('[GateOut] Reefer plug session auto-close failed: ' . $e->getMessage());
        }

        // Release yard slot
        YardLocation::where('container_id', $container->id)->update([
            'container_id'    => null,
            'status'          => 'empty',
            'last_updated_at' => now(),
        ]);

        // Release the container and record any booking fulfilment ATOMICALLY, so a
        // failure can't leave the box released with stale booking counters. A
        // pre-reserved container moves allocated → released and clears its link; a
        // reserve-at-gate release just increments the chosen line's released count.
        DB::transaction(function () use ($container, $gateOutDate, $reservedLine, $gateLine, $purposeCode) {
            $container->update([
                'status'            => 'released',
                'status_changed_at' => now(),
                'available_since'   => null,  // left the yard → out of the available pool
                'location_zone'     => null,
                'gate_out_date'     => $gateOutDate,
                'location_row'      => null,
                'location_bay'      => null,
                'location_tier'     => null,
            ]);

            if ($reservedLine) {
                app(\App\Services\BookingService::class)->recordRelease($container);
            } elseif ($gateLine) {
                app(\App\Services\BookingService::class)->recordReleaseForLine($gateLine);
            }

            // A Customs Release clears the container's customs hold(s) as it leaves.
            if ($purposeCode === 'CUSTOMS_RELEASE') {
                app(\App\Services\HoldService::class)->clearByType($container, 'customs', 'Cleared at customs release gate-out', auth()->id());
            }
        });

        // ── The visit's main job (Rule 5.2) ─────────────────────────────────
        // A box leaving for good completes its main job, or leaves it waiting
        // when a lease-in or rental beneath it is still open. A rental
        // departure is not the end of the visit: the box is out on a round trip
        // under the rental's own job. Never blocks the departure (D5); the
        // movement is already recorded, and a failure here is reported, not
        // thrown.
        $jobNote = null;
        if (! $hire->lettingJob) {
            try {
                [$jobOutcome, $jobNote] = app(\App\Services\JobLifecycleService::class)
                    ->settleAfterFinalGateOut($movement, auth()->id());
                if ($jobOutcome !== 'awaiting') {
                    $jobNote = null;
                }
            } catch (\Throwable $e) {
                \Log::warning('[GateOut] Job settle failed: ' . $e->getMessage());
                $jobNote = 'The gate-out was recorded, but its job could not be updated: ' . $e->getMessage();
            }
        }

        NotificationService::notifyAll(
            'Gate OUT - ' . $container->container_no,
            // $visitCustomer is what the movement recorded; naming the master
            // here would tell the yard a different party released the box.
            (Customer::whereKey($visitCustomer)->value('name') ?? 'Unknown') . ' · Container released',
            'info',
            route('yard.movements.edit', $movement)
        );

        $redirect = redirect()->route('yard.movements.gate-pass', $movement)
            ->with('gp_note', "Gate OUT recorded for {$container->container_no}.");

        $warnings = [];
        if ($photoError) {
            $warnings[] = $photoError;
        }
        if ($jobNote) {
            $warnings[] = $jobNote;
        }
        if ($w = $this->noGuardCaptureWarning($request)) {
            $warnings[] = $w;
        }
        if ($warnings) {
            $redirect->with('warning', implode('  ', $warnings));
        }

        return $redirect;
    }

    // -------------------------------------------------------------------------
    // Gate Movement Delete — pre-check + delete
    // -------------------------------------------------------------------------

    /** AJAX pre-check: returns blocks (hard stops) and warnings before deletion. */
    public function deleteCheck(GateMovement $movement): \Illuminate\Http\JsonResponse
    {
        [$blocks, $warnings] = $this->buildDeleteBlocks($movement);

        return response()->json([
            'safe'          => empty($blocks),
            'container_no'  => $movement->container_no,
            'movement_type' => $movement->movement_type,
            'movement_time' => ($movement->gate_in_time ?? $movement->gate_out_time)?->format('d M Y, H:i'),
            'blocks'        => $blocks,
            'warnings'      => $warnings,
        ]);
    }

    /** Validate dependencies then delete (server-side guard in addition to AJAX pre-check). */
    public function destroyMovement(GateMovement $movement)
    {
        [$blocks] = $this->buildDeleteBlocks($movement);

        if (!empty($blocks)) {
            return back()->with('error',
                'Cannot delete this movement: ' . collect($blocks)->pluck('message')->implode(' · '));
        }

        $ref = $movement->container_no . ' (' . strtoupper($movement->movement_type) . ')';
        $tab = $movement->movement_type === 'in' ? 'in' : 'out';

        // Cascade-delete auto-created pending reefer stub sessions that had no
        // plug details recorded (these downgraded from block → warning above).
        ReeferPlugSession::where('gate_movement_id', $movement->id)
            ->where('status', 'pending')
            ->whereNull('plug_in_at')
            ->whereDoesntHave('tempLogs')
            ->delete();

        // Cascade-delete raw storage billing record when no invoice has been issued
        // (downgraded from block → warning above; if issued invoice exists it would
        // have remained a hard block and we would not reach this point).
        if ($movement->movement_type === 'in' && $movement->container_id && $movement->gate_in_time) {
            $linked = YardStorage::where('gate_movement_id', $movement->id);

            if ($linked->exists()) {
                $linked->delete();
            } else {
                // Row predates the gate_movement_id link. Fall back to the date match,
                // but only when this container has a single stay starting that date —
                // otherwise we would delete the other stay's billing row too.
                $sameDate = YardStorage::where('container_id', $movement->container_id)
                    ->whereDate('gate_in_date', $movement->gate_in_time->toDateString());

                if ($sameDate->count() === 1) {
                    $sameDate->delete();
                }
            }
        }

        // Deleting a gate-out has to undo what recording it did, in one
        // transaction with the delete itself. Removing the movement while
        // leaving the container `released` strands it: the movements list still
        // shows it, the gate-out search — which reads `containers.status` — does
        // not, and its storage stops accruing. That state is invisible to every
        // check the system has, so it survives until someone needs the box.
        $restored = DB::transaction(function () use ($movement) {
            $restored = $this->restoreVisitAfterGateOutDelete($movement);

            // A final departure completed (or left waiting) its main job; the
            // box is back in the yard, so the job is open again.
            if ($movement->movement_type === 'out') {
                app(\App\Services\JobLifecycleService::class)->undoFinalGateOut($movement, auth()->id());
            }

            $movement->delete();

            return $restored;
        });

        $fallback  = route('yard.gate') . '?tab=' . $tab;
        $redirectTo = request('_redirect', $fallback);

        return redirect()
            ->to($redirectTo)
            ->with('success', $restored
                ? "Gate movement for {$ref} deleted. The container is back in the yard and its storage is accruing again."
                : "Gate movement for {$ref} deleted.");
    }

    /**
     * Put a container back in the yard after its gate-out is deleted.
     *
     * Recording a gate-out writes three things: the movement, `containers`
     * (status and gate_out_date), and the `yard_storage` stay (closed, with its
     * day counts). Deleting the movement used to reverse only the first.
     *
     * Safe to do here because an invoice makes the delete a hard block — a draft,
     * issued or paid line for this cycle stops it in `buildDeleteBlocks()` — so
     * reopening a stay can never contradict a live invoice.
     *
     * @return bool whether anything was restored, so the operator is told
     */
    private function restoreVisitAfterGateOutDelete(GateMovement $movement): bool
    {
        if ($movement->movement_type !== 'out' || ! $movement->container_id) {
            return false;
        }

        $container = Container::find($movement->container_id);

        if (! $container) {
            return false;
        }

        // The arrival this gate-out closed: the newest gate-in at or before it.
        $gateIn = GateMovement::where('container_id', $container->id)
            ->where('movement_type', 'in')
            ->whereNotNull('gate_in_time')
            ->when($movement->gate_out_time, fn ($q) => $q->where('gate_in_time', '<=', $movement->gate_out_time))
            ->orderByDesc('gate_in_time')
            ->first();

        // No arrival to come back to. `NO_GATE_IN` in Gate Data Check covers this
        // shape already, and inventing an in-yard container here would be worse
        // than leaving it for the operator to look at.
        if (! $gateIn) {
            return false;
        }

        // Another gate-out already closes the same visit, so the container did
        // leave and this row was a duplicate.
        $stillClosed = GateMovement::where('container_id', $container->id)
            ->where('movement_type', 'out')
            ->where('id', '!=', $movement->id)
            ->whereNotNull('gate_out_time')
            ->where('gate_out_time', '>=', $gateIn->gate_in_time)
            ->exists();

        if ($stillClosed) {
            return false;
        }

        $restored = false;

        // Only from `released`. A container someone has already put back by hand,
        // or moved to `in_repair`, is not this method's to overwrite.
        if ($container->status === 'released') {
            $container->update([
                'status'            => 'in_yard',
                'gate_out_date'     => null,
                'status_changed_at' => now(),
            ]);
            $restored = true;
        }

        // Reopen the stay this gate-out closed, back to the shape gate-in
        // creates: open, with the day counts at zero. `free_days` and
        // `daily_rate` were set at gate-in and are left alone.
        if ($movement->gate_out_time) {
            $storage = YardStorage::where('container_id', $container->id)
                ->whereIn('hire_type', ['normal', 'resumed'])
                ->whereDate('gate_out_date', $movement->gate_out_time->toDateString())
                ->latest('gate_in_date')
                ->first();

            if ($storage) {
                $storage->update([
                    'gate_out_date'   => null,
                    'total_days'      => 0,
                    'chargeable_days' => 0,
                    'subtotal'        => 0,
                    'total_charge'    => 0,
                ]);
                $restored = true;
            }
        }

        // Reopen the reefer plug sessions this gate-out closed. Without this the
        // box comes back to the yard carrying a closed session, and neither the
        // plug-in screen (`pending` only) nor the plug-out screen (`active`
        // only) will touch it — the container is in the yard drawing power with
        // no way to record it. `billed` is left alone; an invoice is a hard
        // block on the delete anyway, so it should not be reachable here.
        ReeferPlugSession::where('gate_out_movement_id', $movement->id)
            ->whereIn('status', ['completed', 'not_plugged'])
            ->each(function (ReeferPlugSession $session) use (&$restored) {
                $session->update([
                    'status'               => $session->plug_in_at ? 'active' : 'pending',
                    'plug_out_at'          => null,
                    'gate_out_movement_id' => null,
                    'updated_by'           => auth()->id(),
                ]);
                $restored = true;
            });

        return $restored;
    }

    /** Build the blocks/warnings arrays used by both deleteCheck and destroyMovement. */
    private function buildDeleteBlocks(GateMovement $movement): array
    {
        $blocks   = [];
        $warnings = [];
        $isIn     = $movement->movement_type === 'in';

        // ── Hard blocks ───────────────────────────────────────────────────────

        // Gate-In: cannot delete while a paired Gate-Out exists
        if ($isIn && $movement->container_id) {
            $pairedOut = GateMovement::where('movement_type', 'out')
                ->where('container_id', $movement->container_id)
                ->where('gate_out_time', '>', $movement->gate_in_time)
                ->orderBy('gate_out_time')
                ->first();
            if ($pairedOut) {
                $blocks[] = [
                    'icon'    => 'bi-arrow-up-circle-fill',
                    'message' => 'A paired Gate-Out exists for this container on '
                        . $pairedOut->gate_out_time->format('d M Y, H:i')
                        . '. Delete the Gate-Out movement first.',
                ];
            }
        }

        // Gate-In: cannot delete while an active hire is in effect — the hire split
        // references the original storage record via original_yard_storage_id; deleting
        // the gate-in would cascade-delete that storage record and break the hire trail.
        if ($isIn && $movement->container_id) {
            $activeHireExists = \App\Models\Container::where('id', $movement->container_id)
                ->whereHas('activeHire')
                ->exists();
            if ($activeHireExists) {
                $blocks[] = [
                    'icon'    => 'bi-arrow-left-right',
                    'message' => 'This container has an active hire. Complete or cancel the hire before deleting the gate-in movement.',
                ];
            }
        }

        // Reefer plug sessions (gate-in: gate_movement_id; gate-out: gate_out_movement_id)
        $reeferField    = $isIn ? 'gate_movement_id' : 'gate_out_movement_id';
        $reeferSessions = ReeferPlugSession::with('tempLogs')->where($reeferField, $movement->id)->get();
        if ($reeferSessions->isNotEmpty()) {
            // Separate auto-created stubs from sessions where reefer work has
            // actually been recorded. The test is the *data*, not the status: a
            // session gate-out closed as `not_plugged` carries no plug-in and no
            // temperature log, so blocking the delete for "recorded plug-in or
            // temperature data" would be simply untrue. Only a plug-in time or a
            // temperature reading means work was recorded.
            $stubSessions    = $reeferSessions->filter(
                fn($s) => is_null($s->plug_in_at) && $s->tempLogs->isEmpty()
            );
            $workedSessions  = $reeferSessions->diff($stubSessions);

            if ($workedSessions->isNotEmpty()) {
                // A gate-out delete reopens these rather than destroying them, so
                // recorded work is not lost and there is nothing to remove first.
                if ($isIn) {
                    $blocks[] = [
                        'icon'    => 'bi-thermometer-half',
                        'message' => $workedSessions->count() . ' reefer plug session(s) with recorded plug-in or temperature data are linked to this movement and must be removed first.',
                    ];
                } else {
                    $warnings[] = [
                        'icon'    => 'bi-thermometer-half',
                        'message' => $workedSessions->count() . ' reefer plug session(s) closed by this gate-out will be reopened, and their plug-out time cleared.',
                    ];
                }
            }

            if ($stubSessions->isNotEmpty()) {
                $warnings[] = [
                    'icon'    => 'bi-thermometer-half',
                    'message' => $isIn
                        ? $stubSessions->count() . ' auto-created reefer plug session(s) with no plug details recorded will be deleted along with this movement.'
                        : $stubSessions->count() . ' reefer plug session(s) with no plug details recorded will be reopened, awaiting a plug-in.',
                ];
            }
        }

        // Pending / approved approval request
        $approval = $movement->approvalRequest;
        if ($approval && in_array($approval->status, ['pending', 'approved'])) {
            $blocks[] = [
                'icon'    => 'bi-shield-check',
                'message' => 'This movement has a ' . ucfirst($approval->status) . ' approval request (#' . $approval->id . ') that must be cancelled first.',
            ];
        }

        // Survey linked directly to this gate-in movement
        $linkedSurveys = $isIn ? $movement->surveys()->get(['id', 'survey_no']) : collect();
        if ($linkedSurveys->isNotEmpty()) {
            $surveyIds = $linkedSurveys->pluck('id');
            $blocks[] = [
                'icon'    => 'bi-clipboard-check',
                'message' => 'Survey ' . $linkedSurveys->map(fn ($s) => $s->survey_no ?: '#' . $s->id)->implode(', ')
                    . ' ' . ($linkedSurveys->count() === 1 ? 'is' : 'are') . ' linked to this movement.',
            ];

            // Estimates under those surveys
            $estCount = \App\Models\Estimate::whereIn('survey_id', $surveyIds)->count();
            if ($estCount > 0) {
                $blocks[] = [
                    'icon'    => 'bi-file-earmark-text',
                    'message' => $estCount . ' estimate(s) exist under the linked survey.',
                ];
            }

            // Work orders under those estimates
            $woCount = \App\Models\WorkOrder::whereIn(
                'estimate_id',
                \App\Models\Estimate::whereIn('survey_id', $surveyIds)->pluck('id')
            )->count();
            if ($woCount > 0) {
                $blocks[] = [
                    'icon'    => 'bi-wrench-adjustable',
                    'message' => $woCount . ' work order(s) exist under the linked survey estimates.',
                ];
            }
        }

        // ── Warnings (non-blocking but important) ─────────────────────────────

        // Documents attached (photos, PDFs via HasDocuments trait)
        $docCount = $movement->documents()->count();
        if ($docCount > 0) {
            $warnings[] = [
                'icon'    => 'bi-paperclip',
                'message' => $docCount . ' attached document(s) / photo(s) will also be permanently deleted.',
            ];
        }

        // Guard post capture linked
        $guardCount = GuardCapture::where('linked_gate_movement_id', $movement->id)->count();
        if ($guardCount > 0) {
            $warnings[] = [
                'icon'    => 'bi-camera',
                'message' => $guardCount . ' guard post capture(s) are linked - the link will be cleared (captures kept).',
            ];
        }

        // Invoices — block if a draft, issued, or paid invoice exists for this cycle.
        // Only cancelled invoices are non-blocking.
        if ($invoiceTypes = $this->cycleBilling($movement)) {
            $blocks[] = [
                'icon'    => 'bi-receipt-cutoff',
                'message' => implode(', ', $invoiceTypes) . ' invoice(s) exist for this container cycle (draft, issued, or paid). Cancel the invoice(s) before removing the movement.',
            ];
        }

        // Raw storage billing record (yard_storage) — block if any non-cancelled invoice
        // references this cycle. If no such invoice exists, warn and auto-delete.
        if ($isIn && $movement->container_id && $movement->gate_in_time) {
            $storage = YardStorage::where('container_id', $movement->container_id)
                ->whereDate('gate_in_date', $movement->gate_in_time->toDateString())
                ->first();
            if ($storage) {
                $hasIssuedInvoice = \App\Models\StorageInvoiceDetail::where('container_id', $movement->container_id)
                    ->whereDate('gate_in_date', $movement->gate_in_time->toDateString())
                    ->whereHas('invoice', fn($q) => $q->whereIn('status', ['draft', 'issued', 'paid']))
                    ->exists();
                if ($hasIssuedInvoice) {
                    $blocks[] = [
                        'icon'    => 'bi-receipt',
                        'message' => 'A storage invoice (gate-in: ' . $storage->gate_in_date->format('d M Y')
                            . ') exists for this movement. Cancel the invoice before deleting.',
                    ];
                } else {
                    $warnings[] = [
                        'icon'    => 'bi-receipt',
                        'message' => 'A storage billing record (gate-in: ' . $storage->gate_in_date->format('d M Y')
                            . ') exists with no active invoice - it will be removed along with this movement.',
                    ];
                }
            }
        }

        return [$blocks, $warnings];
    }

    /**
     * Billing that is priced from the container's size or equipment type.
     *
     * Storage resolves its rate row by `equipment_type_id`; the lift rates on a
     * handling tariff resolve by `container_size`; a washing line on an estimate
     * resolved by size when it was raised. Everything else — reefer electricity,
     * the repair work itself — is priced by other things entirely, so a size
     * correction does not invalidate it.
     *
     * Keys of {@see cycleBilling()}, so the two cannot drift apart.
     */
    private const SIZE_PRICED_BILLING = ['storage_handling', 'storage', 'washing'];

    /**
     * The billing that already exists for this movement's cycle.
     *
     * Draft, issued and paid all count; a cancelled invoice does not, which is
     * what makes cancel-and-re-raise the way to correct one.
     *
     * Lifted out of `buildDeleteBlocks()` so the equipment-type correction can
     * ask the same question — because it *is* the same question, "has anything
     * been billed against this visit yet", and a second copy of it would be a
     * second copy to keep in step.
     *
     * @return array<string,string> code => label, empty when nothing is billed
     */
    private function cycleBilling(GateMovement $movement): array
    {
        return \App\Services\CycleBilling::for($movement);
    }

    /**
     * Whether this movement's equipment type may be corrected to the given one.
     *
     * Read-only, and the modal calls it on every change of the picker, so the
     * operator sees the consequences before the Apply button is live rather
     * than after pressing it.
     */
    public function equipmentCheck(Request $request, GateMovement $movement): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'equipment_type_id' => ['required', 'exists:equipment_types,id'],
        ]);

        $target    = EquipmentType::findOrFail($data['equipment_type_id']);
        $container = $movement->container;

        $result = app(\App\Services\EquipmentTypeCorrectionService::class)->check(
            $movement,
            $target,
            array_values(array_intersect_key(
                $this->cycleBilling($movement),
                array_flip(self::SIZE_PRICED_BILLING),
            )),
        );

        return response()->json($result + [
            'container_no' => $movement->container_no,
            'current'      => [
                'movement' => trim(($movement->size ?? '') . "' " . ($movement->container_type ?? '')),
                'master'   => $container
                    ? trim(($container->size ?? '') . "' " . ($container->type_code ?? ''))
                    : null,
            ],
            'target' => $target->eqt_code . ' - ' . $target->description,
        ]);
    }

    /**
     * Apply the correction, having checked it again on the server.
     *
     * The modal checked before offering the button; this checks before acting.
     * They are not the same moment, and the billing can have arrived in between.
     */
    public function equipmentUpdate(Request $request, GateMovement $movement)
    {
        $data = $request->validate([
            'equipment_type_id' => ['required', 'exists:equipment_types,id'],
            'reason'            => ['nullable', 'string', 'max:255'],
        ]);

        $target  = EquipmentType::findOrFail($data['equipment_type_id']);
        $service = app(\App\Services\EquipmentTypeCorrectionService::class);

        $result = $service->check(
            $movement,
            $target,
            array_values(array_intersect_key(
                $this->cycleBilling($movement),
                array_flip(self::SIZE_PRICED_BILLING),
            )),
        );

        if (! $result['safe']) {
            return back()->with('error', 'Equipment type not corrected: '
                . collect($result['blocks'])->pluck('message')->implode(' · '));
        }

        $touched = $service->apply($movement, $target, $data['reason'] ?? null);

        app(\App\Services\ContainerMrStatusService::class)->refresh($movement->container->fresh());

        return back()->with('success',
            'Equipment type corrected to ' . $target->eqt_code . ' - the container master and '
            . $touched . ' gate movement' . ($touched === 1 ? '' : 's') . ' were updated.');
    }

    // Gate Movement Edit
    // -------------------------------------------------------------------------
    public function editMovement(GateMovement $movement)
    {
        $movement->load(['container', 'customer', 'transporter', 'createdBy', 'approvalRequest.actions.actionedBy', 'approvalRequest.initiatedBy', 'approvalRequest.cancelledBy']);
        $customers      = Customer::selectable()->where('status', 'active')->orderBy('name')->get();
        $transporters   = Customer::whereHas('types', fn($q) => $q->where('name', 'Transporter'))
                            ->where('status', 'active')->orderBy('name')->get();
        $equipmentTypes = EquipmentType::active()->get();
        $zones = StorageZone::active()->withCount([
            'yardLocations',
            'yardLocations as empty_count'    => fn($q) => $q->where('status', 'empty'),
            'yardLocations as occupied_count' => fn($q) => $q->where('status', 'occupied'),
        ])->get();

        return view('yard.movement-edit', compact('movement', 'customers', 'transporters', 'equipmentTypes', 'zones'));
    }

    public function updateMovement(Request $request, GateMovement $movement)
    {
        $isAdmin = auth()->user()->can('yard.backdate');

        $rules = [
            'vehicle_plate'    => ['nullable', 'string', 'max:20'],
            'remarks'          => ['nullable', 'string'],
            'condition'        => ['nullable', 'in:sound,damaged,require_repair'],
            'cargo_status'     => ['nullable', 'in:empty,laden'],
            'seal_no'          => ['nullable', 'string', 'max:20'],
            // Editable here so a laden box with no seal is not a dead end: an
            // Empty → Laden correction on a box that truly has no seal needs
            // the documented reason the gates accept.
            'no_seal_reason'   => ['nullable', 'string', 'in:' . implode(',', self::NO_SEAL_REASONS)],
            'ventilation_type' => ['nullable', 'in:none,passive,cross,mechanical,reefer,controlled_atm'],
            'vent_count'       => ['nullable', 'integer', 'min:0', 'max:99'],
        ];

        if ($movement->movement_type === 'in') {
            $rules['customer_id']        = ['nullable', 'exists:customers,id'];
            $rules['transporter_id']     = ['nullable', 'exists:customers,id'];
            $rules['driver_name']        = ['nullable', 'string', 'max:255'];
            $rules['driver_ic']          = ['nullable', 'string', 'max:30'];
            $rules['driver_phone']       = ['nullable', 'string', 'max:20'];
            $rules['location_zone']      = ['nullable', 'string', 'max:10', 'exists:storage_zones,code'];
            $rules['location_row']       = ['nullable', 'string', 'max:5'];
            $rules['location_bay']       = ['nullable', 'integer', 'min:1', 'max:99'];
            $rules['location_tier']      = ['nullable', 'integer', 'min:1', 'max:10'];
            // Import shipment fields
            $rules['vessel_name']        = ['nullable', 'string', 'max:100'];
            $rules['voyage_no']          = ['nullable', 'string', 'max:50'];
            $rules['berthing_date']      = ['nullable', 'date'];
            $rules['bl_number']          = ['nullable', 'string', 'max:50'];
            $rules['do_expiry_date']     = ['nullable', 'date'];
            $rules['fcl_expiry_date']    = ['nullable', 'date'];
            $rules['consignee']          = ['nullable', 'string', 'max:150'];
            if ($isAdmin) {
                $rules['gate_in_time']  = ['nullable', 'string', 'max:20'];
            }
        } else {
            $rules['transporter_id']  = ['nullable', 'exists:customers,id'];
            $rules['driver_name']     = ['nullable', 'string', 'max:255'];
            $rules['driver_ic']       = ['nullable', 'string', 'max:30'];
            $rules['driver_phone']    = ['nullable', 'string', 'max:20'];
            $rules['release_order']   = ['nullable', 'string', 'max:50'];
            // Export information fields
            $rules['loading_vessel']  = ['nullable', 'string', 'max:100'];
            $rules['loading_voyage']  = ['nullable', 'string', 'max:50'];
            $rules['sailing_date']    = ['nullable', 'date'];
            $rules['shipper']         = ['nullable', 'string', 'max:150'];
            $rules['seal_change_reason'] = ['nullable', 'string', 'max:255'];
            if ($isAdmin) {
                $rules['gate_out_time'] = ['nullable', 'string', 'max:20'];
            }
        }

        $validated = $request->validate($rules);

        // The same seal policy the gates apply. It was never applied here, so
        // the laden-needs-a-seal rule could be stepped around by saving the
        // movement and then editing it — and an empty-with-a-seal correction
        // made on this screen has to be checked where it is made.
        //
        // Read from what is submitted, falling back to what is stored for a
        // field this form did not send.
        $sealAfter  = array_key_exists('seal_no', $validated) ? $validated['seal_no'] : $movement->seal_no;
        $cargoAfter = $validated['cargo_status'] ?? $movement->cargo_status;
        $noSealAfter = $request->has('no_seal_reason')
            ? ($validated['no_seal_reason'] ?? null)
            : $movement->no_seal_reason;

        if ($err = $this->sealPolicyError(
            $movement->movement_type === 'out' ? 'out' : 'in',
            $cargoAfter === 'laden',
            $sealAfter,
            $noSealAfter,
        )) {
            return back()->withInput()->withErrors(['seal_no' => $err]);
        }

        // The departure's seal against the arrival's, the rule gateOut()
        // applies (D9): a laden box leaving with a different seal says why.
        // Checked here too, or the reason could be stepped around by saving
        // the gate-out and then changing its seal.
        $sealChangeAfter = null;
        if ($movement->movement_type === 'out') {
            $sealChangeAfter = $request->has('seal_change_reason')
                ? (trim((string) ($validated['seal_change_reason'] ?? '')) ?: null)
                : $movement->seal_change_reason;

            $arrival = $this->visitCounterpart($movement)['gate_in'] ?? null;
            $arrival = $arrival ? GateMovement::find($arrival->id) : null;
            $arrivalSeal = ($arrival && $arrival->cargo_status === 'laden') ? trim((string) $arrival->seal_no) : '';
            $norm = fn ($s) => strtoupper(preg_replace('/\s+/', '', (string) $s));

            if ($cargoAfter === 'laden' && $arrivalSeal !== ''
                && $norm($sealAfter) !== $norm($arrivalSeal)
                && $sealChangeAfter === null) {
                return back()->withInput()->withErrors(['seal_change_reason' =>
                    "This box arrived with seal {$arrivalSeal}. Give the reason the seal is different at gate-out, or restore the original seal.",
                ]);
            }
        }

        $updateData = array_filter([
            'vehicle_plate'    => $validated['vehicle_plate'] ?? null,
            'remarks'          => $validated['remarks'] ?? null,
            'condition'        => $validated['condition'] ?? null,
            'cargo_status'     => $validated['cargo_status'] ?? null,
            'ventilation_type' => $validated['ventilation_type'] ?? null,
            'vent_count'       => isset($validated['vent_count']) ? (int) $validated['vent_count'] : null,
        ], fn ($v) => $v !== null);

        // The seal is handled apart from the filter above, because a blank one
        // has to mean "clear it" rather than "not submitted". Clearing the seal
        // is exactly the correction the empty-with-a-seal rule asks for, and
        // inside the filter it was impossible: the field arrives null, the
        // filter drops it, the stored seal survives — so the operator would do
        // as the message said, see the save succeed, and leave the movement in
        // the state the rule exists to prevent. Same pattern as the driver and
        // transporter fields below.
        if ($request->has('seal_no')) {
            $updateData['seal_no'] = $validated['seal_no'] ?: null;
        }
        if ($request->has('no_seal_reason')) {
            $updateData['no_seal_reason'] = $validated['no_seal_reason'] ?? null;
        }
        if ($movement->movement_type === 'out' && $request->has('seal_change_reason')) {
            $updateData['seal_change_reason'] = $sealChangeAfter;
        }

        if ($movement->movement_type === 'in') {
            // `equipment_type_id` is deliberately NOT accepted here. It used to
            // be, and it rewrote this movement's size with no check on whether
            // the visit had been billed and no corresponding change to the
            // container master — correcting one end of a record that has three.
            // No field on the form ever posted it, so it was reachable only by
            // constructing the request. It has its own endpoint now, which
            // checks first and writes all three: see `equipmentUpdate()`.
            // Correcting the customer moves the whole visit — the job and both
            // gate movements — not just this row. Editing one end is how the
            // gate-in and gate-out parties drifted apart in the first place.
            if (!empty($validated['customer_id'])) {
                app(\App\Services\ContainerCustodyService::class)
                    ->reassignVisit($movement, (int) $validated['customer_id']);

                unset($updateData['customer_id']);
            }
            // transporter and driver fields (allow clearing via empty string → null)
            foreach (['transporter_id', 'driver_name', 'driver_ic', 'driver_phone'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updateData[$field] = $validated[$field] ?: null;
                }
            }

            // Import shipment fields
            foreach (['vessel_name', 'voyage_no', 'berthing_date', 'bl_number', 'do_expiry_date', 'fcl_expiry_date', 'consignee'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updateData[$field] = $validated[$field] ?: null;
                }
            }

            // Handle location change — release old slot, occupy new slot
            $newZone = $validated['location_zone'] ?? null;
            $newRow  = $validated['location_row']  ?? null;
            $newBay  = $validated['location_bay']  ?? null;
            $newTier = $validated['location_tier'] ?? null;

            if ($newZone && $newRow && $newBay && $newTier) {
                $oldZone = $movement->location_zone;
                $oldRow  = $movement->location_row;
                $oldBay  = $movement->location_bay;
                $oldTier = $movement->location_tier;

                $locationChanged = ($oldZone !== $newZone || $oldRow !== $newRow
                    || (int)$oldBay !== (int)$newBay || (int)$oldTier !== (int)$newTier);

                if ($locationChanged) {
                    // Release the old slot
                    if ($oldRow) {
                        YardLocation::where([
                            'zone' => $oldZone,
                            'row'  => $oldRow,
                            'bay'  => $oldBay,
                            'tier' => $oldTier,
                        ])->update([
                            'container_id'    => null,
                            'status'          => 'empty',
                            'last_updated_at' => now(),
                        ]);
                    }
                    // Occupy the new slot
                    YardLocation::where([
                        'zone' => $newZone,
                        'row'  => $newRow,
                        'bay'  => $newBay,
                        'tier' => $newTier,
                    ])->update([
                        'container_id'    => $movement->container_id,
                        'status'          => 'occupied',
                        'last_updated_at' => now(),
                    ]);
                    // Sync Container location
                    Container::where('id', $movement->container_id)->update([
                        'location_zone' => $newZone,
                        'location_row'  => $newRow,
                        'location_bay'  => $newBay,
                        'location_tier' => $newTier,
                    ]);
                }

                $updateData['location_zone'] = $newZone;
                $updateData['location_row']  = $newRow;
                $updateData['location_bay']  = $newBay;
                $updateData['location_tier'] = $newTier;
            }

            if ($isAdmin && !empty($validated['gate_in_time'])) {
                $newGateInTime = \Carbon\Carbon::parse($validated['gate_in_time']);

                // Only a *changed* timestamp is validated. The live database
                // holds movements that already break these rules, and someone
                // will open one to fix a seal number long before anyone corrects
                // the date. Being blocked by an error about a field you did not
                // touch is the wrong first meeting with a new rule.
                if ($this->gateTimeChanged($movement->gate_in_time, $newGateInTime)) {
                    if ($err = $this->futureGateInError($newGateInTime)) {
                        return back()->withInput()->withErrors(['gate_in_time' => $err]);
                    }

                    // Moving an arrival later can push it past the gate-out that
                    // closed the visit, which is the same contradiction seen from
                    // the other end.
                    $pairedOut = $this->visitCounterpart($movement)['gate_out'] ?? null;

                    if ($err = $this->gateOutOrderError($pairedOut?->gate_out_time, $newGateInTime)) {
                        return back()->withInput()->withErrors(['gate_in_time' => $err]);
                    }
                }

                $updateData['gate_in_time'] = $newGateInTime;

                // Sync the date-only fields on Container and YardStorage so billing stays accurate
                $newGateInDate = $newGateInTime->toDateString();
                Container::where('id', $movement->container_id)
                    ->update(['gate_in_date' => $newGateInDate]);
                YardStorage::where('container_id', $movement->container_id)
                    ->whereNull('gate_out_date')
                    ->whereIn('hire_type', ['normal', 'resumed'])
                    ->update(['gate_in_date' => $newGateInDate]);
            }
        } else {
            foreach (['driver_name', 'driver_ic', 'release_order'] as $field) {
                if (!empty($validated[$field])) {
                    $updateData[$field] = $validated[$field];
                }
            }
            foreach (['transporter_id', 'driver_phone'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updateData[$field] = $validated[$field] ?: null;
                }
            }

            // Export information fields
            foreach (['loading_vessel', 'loading_voyage', 'sailing_date', 'shipper'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updateData[$field] = $validated[$field] ?: null;
                }
            }

            if ($isAdmin && !empty($validated['gate_out_time'])) {
                $newGateOutTime = \Carbon\Carbon::parse($validated['gate_out_time']);

                if ($this->gateTimeChanged($movement->gate_out_time, $newGateOutTime)) {
                    $pairedIn = $this->visitCounterpart($movement)['gate_in'] ?? null;

                    if ($err = $this->gateOutOrderError($newGateOutTime, $pairedIn?->gate_in_time)) {
                        return back()->withInput()->withErrors(['gate_out_time' => $err]);
                    }
                }

                $updateData['gate_out_time'] = $newGateOutTime;
            }
        }

        $movement->update($updateData);

        return redirect()->route('yard.movements.edit', $movement)
            ->with('success', "Gate movement #{$movement->id} updated successfully.");
    }

    public function gatePass(Request $request, GateMovement $movement)
    {
        $companySetting = \App\Models\CompanySetting::current();
        $defaultFormat  = $movement->movement_type === 'in'
            ? ($companySetting->default_gate_in_format  ?: 'full')
            : ($companySetting->default_gate_out_format ?: 'full');

        $format = in_array($request->query('format'), ['full', 'half', 'half-custom'])
            ? $request->query('format')
            : $defaultFormat;

        // `yardJob.heldBy` so the pass can name the party actually at the gate.
        // On a rental release that is the renter, not the shipping line whose
        // visit the box is on — and the driver holding this document works for
        // them, not the line.
        $movement->load([
            'container', 'customer', 'transporter', 'createdBy',
            'yardJob.heldBy', 'yardJob.customer',
            'approvalRequest.actions.actionedBy',
        ]);

        if ($movement->movement_type === 'in') {
            return view('yard.gate-pass-inward', compact('movement', 'format'));
        }

        // Pull the most recent Gate-In for this container to get import vessel / voyage
        $gateIn = GateMovement::where('container_id', $movement->container_id)
            ->where('movement_type', 'in')
            ->latest('gate_in_time')
            ->first();

        return view('yard.gate-pass', compact('movement', 'gateIn', 'format'));
    }

    public function verifyGatePass(Request $request, GateMovement $movement)
    {
        $movement->load(['customer', 'transporter']);
        $passType = $movement->movement_type;

        $gateIn = null;
        if ($passType === 'out') {
            $gateIn = GateMovement::where('container_id', $movement->container_id)
                ->where('movement_type', 'in')
                ->latest('gate_in_time')
                ->first();
        }

        // Cross-check URL params against the DB record to detect tampering
        $checks = [];

        if ($request->has('cn')) {
            $urlCn = strtoupper($request->query('cn'));
            $checks['Container No.'] = [
                'url'   => $urlCn,
                'db'    => $movement->container_no,
                'match' => $urlCn === $movement->container_no,
            ];
        }

        if ($request->has('sz')) {
            $urlSz = strtoupper($request->query('sz'));
            $dbSz  = $movement->size . $movement->container_type;
            $checks['Size / Type'] = [
                'url'   => $urlSz,
                'db'    => $dbSz,
                'match' => $urlSz === $dbSz,
            ];
        }

        if ($request->has('st')) {
            $urlSt  = strtoupper($request->query('st'));
            $dbSt   = strtolower($movement->cargo_status ?? '') === 'laden' ? 'L' : 'E';
            $checks['Status'] = [
                'url'   => $urlSt === 'L' ? 'LADEN' : 'EMPTY',
                'db'    => ucfirst(strtolower($movement->cargo_status ?? '-')),
                'match' => $urlSt === $dbSt,
            ];
        }

        if ($request->has('dt')) {
            $urlDt = $request->query('dt');
            $timeField = $passType === 'in' ? 'gate_in_time' : 'gate_out_time';
            $dbDt  = $movement->$timeField?->format('YmdHi');
            $label = $passType === 'in' ? 'Gate-In Time' : 'Gate-Out Time';
            $checks[$label] = [
                'url'   => $movement->$timeField
                    ? \Carbon\Carbon::createFromFormat('YmdHi', $urlDt)?->format('d M Y H:i')
                    : $urlDt,
                'db'    => $movement->$timeField?->format('d M Y H:i') ?? '-',
                'match' => $urlDt === $dbDt,
            ];
        }

        if ($request->has('vh')) {
            $normalize = fn($v) => preg_replace('/[^A-Z0-9]/', '', strtoupper($v ?? ''));
            $urlVh = $request->query('vh');
            $checks['Vehicle Plate'] = [
                'url'   => strtoupper($urlVh),
                'db'    => $movement->vehicle_plate ?? '-',
                'match' => $normalize($urlVh) === $normalize($movement->vehicle_plate),
            ];
        }

        if ($request->has('co') && $passType === 'in') {
            $urlCo  = strtoupper($request->query('co'));
            $dbCond = strtolower($movement->condition ?? 'sound');
            $dbCo   = match($dbCond) { 'damaged' => 'DAM', 'require_repair' => 'REQ', default => 'SOU' };
            $checks['Condition'] = [
                'url'   => match($urlCo) { 'DAM' => 'DAMAGED', 'REQ' => 'REQ. REPAIR', default => 'GOOD' },
                'db'    => match($dbCond) { 'damaged' => 'DAMAGED', 'require_repair' => 'REQ. REPAIR', default => 'GOOD' },
                'match' => $urlCo === $dbCo,
            ];
        }

        $allMatch = !empty($checks) && collect($checks)->every(fn($c) => $c['match']);
        $hasParams = !empty($checks);

        return view('yard.gate-pass-verify', compact('movement', 'gateIn', 'passType', 'checks', 'allMatch', 'hasParams'));
    }

    /**
     * Driver-facing paperless gate pass, reached via a temporary signed URL
     * (shared over WhatsApp). Renders the company's default print format —
     * exactly the same header/footer/QR layout as the staff printout — flagged
     * as driverView so staff-only toolbar links are hidden but the driver keeps
     * the Print / Save-PDF action.
     */
    public function driverGatePass(GateMovement $movement)
    {
        return $this->renderDriverPass($movement);
    }

    /**
     * Short branded link (/g/{code}) shared with the driver over WhatsApp —
     * resolves the movement by its unguessable share code, then renders the
     * same driver print view. Refuses access once the link's window has passed.
     */
    public function shortGatePass(string $code)
    {
        $movement = GateMovement::where('share_code', $code)->firstOrFail();

        if (! $movement->shareLinkIsValid()) {
            return response()->view('yard.gate-pass-expired', ['movement' => $movement], 410);
        }

        return $this->renderDriverPass($movement);
    }

    /**
     * Refresh the driver share link's validity window and hand off to WhatsApp
     * with a pre-filled message. Redirecting through the server means every
     * "Send" gives the driver a fresh window (like the old signed URL) without
     * writing to the DB on every gate-list render.
     */
    public function whatsappGatePass(GateMovement $movement)
    {
        $cs = \App\Models\CompanySetting::current();

        if (! $cs->enable_gatepass_whatsapp) {
            return back()->with('error', 'Gate pass WhatsApp sharing is turned off in Company Settings.');
        }
        if (! $movement->driver_phone) {
            return back()->with('error', 'This movement has no driver phone number to send to.');
        }

        $movement->refreshShareLink();

        $company = $cs->company_name ?: 'Container Yard';
        $link    = $cs->gatePassUrl($movement->share_code);
        $message = '*' . $company . '*' . "\n"
                 . 'Hello' . ($movement->driver_name ? ' ' . $movement->driver_name : '')
                 . ', your ' . ($movement->movement_type === 'out' ? 'outward' : 'inward')
                 . ' gate pass for container ' . $movement->container_no
                 . ' is ready (link valid ' . GateMovement::SHARE_LINK_DAYS . ' days). Tap to view, download or print:' . "\n"
                 . $link;

        $waUrl = \App\Services\WhatsAppLink::chatUrl($movement->driver_phone, $message);
        if (! $waUrl) {
            return back()->with('error', 'Could not build a WhatsApp link for this driver number.');
        }

        return redirect()->away($waUrl);
    }

    private function renderDriverPass(GateMovement $movement)
    {
        $companySetting = \App\Models\CompanySetting::current();
        $format = $movement->movement_type === 'in'
            ? ($companySetting->default_gate_in_format  ?: 'full')
            : ($companySetting->default_gate_out_format ?: 'full');

        // `yardJob.heldBy` so the pass can name the party actually at the gate.
        // On a rental release that is the renter, not the shipping line whose
        // visit the box is on — and the driver holding this document works for
        // them, not the line.
        $movement->load([
            'container', 'customer', 'transporter', 'createdBy',
            'yardJob.heldBy', 'yardJob.customer',
            'approvalRequest.actions.actionedBy',
        ]);

        if ($movement->movement_type === 'in') {
            return view('yard.gate-pass-inward', [
                'movement' => $movement, 'format' => $format, 'driverView' => true,
            ]);
        }

        $gateIn = GateMovement::where('container_id', $movement->container_id)
            ->where('movement_type', 'in')
            ->latest('gate_in_time')
            ->first();

        return view('yard.gate-pass', [
            'movement' => $movement, 'gateIn' => $gateIn, 'format' => $format, 'driverView' => true,
        ]);
    }

    public function destroyMovementPhoto(GateMovement $movement, GateMovementPhoto $photo)
    {
        if ($photo->gate_movement_id !== $movement->id) {
            abort(403);
        }
        // Legacy local photos still use public_path — remove if file exists
        if ($photo->photo_path && file_exists(public_path($photo->photo_path))) {
            @unlink(public_path($photo->photo_path));
        }
        $photo->delete();

        return back()->with('success', 'Photo removed.');
    }

    // -------------------------------------------------------------------------
    // Storage Calculator
    // -------------------------------------------------------------------------
    public function storage(Request $request)
    {
        $storageRecords = YardStorage::with(['container', 'customer'])
            ->nonHire()  // exclude on_hire records; those belong to the hire customer's ledger
            ->when($request->customer_id, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($request->status === 'active',   fn ($q) => $q->whereNull('gate_out_date'))
            ->when($request->status === 'completed', fn ($q) => $q->whereNotNull('gate_out_date'))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $customers      = Customer::selectable()->where('status', 'active')->orderBy('name')->get();
        $equipmentTypes = EquipmentType::active()->orderBy('sort_order')->get();

        return view('yard.storage', compact('storageRecords', 'customers', 'equipmentTypes'));
    }

    // -------------------------------------------------------------------------
    // Slot Grid for Zone (AJAX) — returns all slots in a zone for the picker
    // -------------------------------------------------------------------------
    public function slotsByZone(string $zoneCode)
    {
        $zone  = StorageZone::where('code', $zoneCode)->firstOrFail();
        $slots = YardLocation::where('zone', $zoneCode)
            ->with('container:id,container_no')
            ->orderBy('row')->orderBy('bay')->orderBy('tier')
            ->get()
            ->map(fn($s) => [
                'id'           => $s->id,
                'zone'         => $s->zone,
                'row'          => $s->row,
                'bay'          => $s->bay,
                'tier'         => $s->tier,
                'status'       => $s->status,
                'slot_code'    => "{$s->row}{$s->bay}-T{$s->tier}",
                'full_code'    => "{$zoneCode}-{$s->row}{$s->bay}-T{$s->tier}",
                'container_no' => $s->container?->container_no,
            ]);

        return response()->json([
            'zone'  => ['code' => $zone->code, 'name' => $zone->name, 'color' => $zone->color],
            'slots' => $slots,
        ]);
    }

    // -------------------------------------------------------------------------
    // Container Lookup for Gate Out (AJAX)
    // Returns in-yard container details including Gate In info and days in yard
    // -------------------------------------------------------------------------
    public function containerLookup(Request $request)
    {
        $no = strtoupper(trim($request->query('container_no', '')));

        if (! $no) {
            return response()->json(['found' => false, 'message' => 'Container number is required.']);
        }

        // The hire is loaded by HireGateService below, which also resolves the
        // lease and the job chain, so it is not eager-loaded here.
        $container = ContainerNumbers::find($no)?->load(['customer', 'equipmentType', 'grade']);

        if (! $container) {
            return response()->json(['found' => false, 'message' => "Container {$no} not found."]);
        }

        if (!in_array($container->status, Container::IN_YARD_STATUSES, true)) {
            return response()->json([
                'found'   => false,
                'message' => "Container {$no} is not in the yard (status: {$container->status}).",
            ]);
        }

        // Get the open normal/resumed storage record for days-in-yard calculation.
        // Exclude on_hire records so an on-hire container shows days from original gate-in.
        $storage = YardStorage::where('container_id', $container->id)
            ->whereNull('gate_out_date')
            ->whereIn('hire_type', ['normal', 'resumed'])
            ->latest('gate_in_date')
            ->first();

        // Get the linked Gate In movement (with job details)
        $visitCustomerId   = app(\App\Services\ContainerCustodyService::class)->visitCustomerId($container);
        $visitCustomerName = $visitCustomerId ? Customer::whereKey($visitCustomerId)->value('name') : null;

        $gateInMovement = GateMovement::with('yardJob')
            ->where('container_id', $container->id)
            ->where('movement_type', 'in')
            ->latest('gate_in_time')
            ->first();

        // Two different quantities under one label, and that is deliberate:
        // with a storage record this counts from the **free-day anchor**
        // (`billing_gate_in_date`, which on a resumed hire is earlier than the
        // physical arrival), because on the gate-out form what the operator
        // needs is how much free time has been consumed. Without one there is
        // no billing context, so it falls back to elapsed time since arrival.
        //
        // The fallback used a bare diffInDays(today()), which ignored
        // gate_out_date entirely and was unsigned -- Carbon 2 returns the
        // absolute distance, Carbon 3 a signed one, so a future-dated arrival
        // read 15 on one and -15 on the other. It now goes through the
        // calculation the rest of the yard shares.
        $visit = ContainerVisitDates::forContainer($container->id);

        $daysInYard = $storage
            ? max(0, (int) $storage->billing_gate_in_date->diffInDays(today()))
            : DaysInYard::between($visit['gate_in'], $visit['gate_out']);

        // The container's hire agreements, from the same service the gate-out
        // save uses — so what this form says about a rented container and what
        // the release actually does are one rule, not two.
        $hire = app(\App\Services\HireGateService::class)->forContainer($container);

        // Can this container actually be gated out right now? Mirrors the gate-out
        // validation so the form can warn at selection time instead of on save.
        $releaseBlock = null;
        if (! in_array($container->status, ['in_yard', 'available', 'reserved'], true)) {
            if ($container->status === 'in_repair') {
                $detail = app(\App\Services\ContainerMrStatusService::class)->repairBlockDetail($container);
                $releaseBlock = $detail
                    ? "It is under repair ({$detail}) - complete or close the work order first."
                    : 'It is under repair - complete or close the work order first.';
            } else {
                $releaseBlock = "Its status is '{$container->status}'.";
            }
        } elseif ($hireBlock = $hire->releaseBlock()) {
            // Only an internal letting blocks now. A letting with a renting
            // customer behind it is the reason the box is leaving, so it is
            // reported below as context rather than as an obstacle.
            $releaseBlock = $hireBlock;
        } elseif ($container->isHeld()) {
            $holds = $container->activeHolds()->pluck('hold_type')
                ->map(fn ($t) => str_replace('_', ' ', $t))->implode(', ');
            $releaseBlock = "It is on hold ({$holds}). Clear the hold first - a Customs Release clears a customs hold.";
        }

        // A plug session with no plug-in recorded. Surfaced here, before the
        // form is submitted, because that is while the operator can still
        // answer the question -- the truck is at the gate and somebody knows
        // whether the box was on power. Discovering it afterwards means going
        // back through the paperwork, which is how 310 container-days went
        // unbilled before anyone looked.
        //
        // Same rule as the gate-out check, from one method, so the form cannot
        // drift from what the release will actually do.
        $pendingPlug = $this->pendingPlugSession($container);
        $enforcePlug = (bool) (\App\Models\CompanySetting::current()->enforce_reefer_plug_session ?? false);

        $visitState = \App\Support\ContainerVisitState::for($container);

        if ($pendingPlug && $enforcePlug) {
            // A hard stop, so it belongs with the other blocks rather than as a
            // warning the operator can read past.
            $releaseBlock ??= 'Its reefer plug session has no plug-in recorded, so it cannot be billed '
                . 'for electricity. Record the times in Reefer Sessions, or cancel the session if it '
                . 'never ran on power.';
        }

        return response()->json([
            'found'            => true,
            'releasable'       => is_null($releaseBlock),
            'release_block'    => $releaseBlock,
            // Shown as a caution on the form when enforcement is off, so the
            // operator sees the consequence before releasing rather than in a
            // flash message afterwards. Null when it is already a hard block
            // above — the same point twice reads as two problems.
            'plug_warning'     => $pendingPlug && ! $enforcePlug
                ? 'No plug-in recorded for this reefer. Releasing now closes the session as '
                  . '"Not Plugged In" and it will not be billed for electricity.'
                : null,
            // The action, not just the diagnosis: one click to the form that
            // fixes it, so the operator does not have to go and find it.
            'plug_session_url' => $pendingPlug ? route('yard.reefer.plug-in', $pendingPlug) : null,
            'container_no'     => $container->container_no,
            'size'             => $container->size,
            'type_code'        => $container->type_code,
            'equipment_label'  => $container->equipmentType
                ? $container->equipmentType->eqt_code . ' - ' . $container->equipmentType->description
                : ($container->size . "' " . $container->type_code),
            // The visit's party, not the master's cached one — the panel a
            // supervisor checks before releasing has to name whoever the
            // gate-out will actually record.
            'customer'         => $visitCustomerName ?? ($container->customer?->name ?? '-'),
            'condition'        => $container->condition,
            // What the box is waiting on, so the gate form can show it beside
            // the disposition rather than making the operator infer it.
            'mr_status'        => $container->mr_status,
            'mr_status_label'  => $container->mr_status
                ? \App\Support\MrStatusCatalogue::label($container->mr_status, $container->mr_lane)
                : null,
            'export_ready'     => (bool) $container->export_ready && ! $container->mrStatusHasExpired(),
            // From the visit, the same resolver gateOut() decides with, so the
            // laden badge and the seal rule on the form match the save. The
            // seal is pre-filled from the arrival; the form asks for a reason
            // only if the clerk changes it.
            'cargo_status'     => $visitState->cargoStatus,
            'seal_no'          => $visitState->sealNo,
            'no_seal_reason'   => $visitState->noSealReason,
            'seal_source'      => $visitState->sealSourceLabel(),
            'cargo_from_transfer' => $visitState->source === \App\Support\ContainerVisitState::FROM_CARGO_TRANSFER,
            'location'         => implode(' ', array_filter([
                $container->location_zone ? 'Zone ' . $container->location_zone : null,
                $container->location_row,
                $container->location_bay  ? 'Bay ' . $container->location_bay  : null,
                $container->location_tier ? 'T'    . $container->location_tier : null,
            ])),
            // Both from the same movement. This payload used to answer with
            // the master's date here and the ledger's timestamp on the next
            // line, so one response could carry two different arrivals.
            'gate_in_date'     => $gateInMovement?->gate_in_time?->format('d M Y'),
            'gate_in_time'     => $gateInMovement?->gate_in_time?->format('d M Y, H:i'),
            'days_in_yard'     => $daysInYard,
            'gate_in_movement_id' => $gateInMovement?->id,
            'job_no'           => $gateInMovement?->yardJob?->job_no,
            'job_type'         => $gateInMovement?->yardJob?->job_type_code
                                    ?? $gateInMovement?->job_type_code,
            'job_status'       => $gateInMovement?->yardJob?->status,
            // Open sub jobs under the visit's main job (D5). The gate-out is
            // never blocked for them, but the clerk sees each one before
            // confirming. Not on a rental departure: that is a round trip
            // under the rental's own job, not the end of the visit.
            'open_sub_jobs'    => $hire->lettingJob ? [] : $this->openSubJobsFor($gateInMovement?->yardJob),
            'grade_id'         => $container->grade_id,
            'grade_name'       => $container->grade?->name,
            'grade_code'       => $container->grade?->code,
            'ventilation_type' => $container->effective_ventilation_type,
            'vent_count'       => $container->effective_vent_count,
            'ventilation_label'=> $container->effective_ventilation_type
                ? ((\App\Models\EquipmentType::VENTILATION_TYPES[$container->effective_ventilation_type] ?? $container->effective_ventilation_type)
                    . ($container->effective_vent_count > 0 ? ' · ' . $container->effective_vent_count . ' vents' : ''))
                : null,
            'on_hire'          => $hire->letting ? [
                'hire_party'   => $hire->letting->hire_party_name,
                'on_hire_date' => $hire->letting->on_hire_date->format('d M Y'),
                'hire_url'     => route('yard.hires.show', $hire->letting),
            ] : null,

            // ── Rental release context ──────────────────────────────────────
            // Everything the gate officer needs the moment the container number
            // is entered: that the box is on hire from its line, who is renting
            // it, and which purpose the release therefore is. Keyed on the
            // container number, because that is all the officer has when the
            // truck is at the barrier.
            //
            // `suggested_purpose` is not a hint the form may ignore. A container
            // leaving under an open letting is leaving with its renter, and
            // gateOut() settles the same value server-side, so the select is
            // preselected and locked to match rather than left to be got right.
            'hire_release'     => $hire->isCommercialLetting() ? [
                'renter'           => $hire->holderName(),
                'on_hire_date'     => $hire->letting->on_hire_date->format('d M Y'),
                'hire_url'         => route('yard.hires.show', $hire->letting),
                'rent_job_no'      => $hire->lettingJob?->job_no,
                'lease_job_no'     => $hire->lease?->yardJob?->job_no,
                'lessor'           => $hire->lease?->lessor?->name,
                'under_lease'      => $hire->isLeased(),
                'suggested_purpose'=> $hire->suggestedOutPurpose(),
                'job_chain'        => $hire->jobChain(),
            ] : null,

            // On hire from the line but not currently out with anyone — the box
            // is on the ground between lettings. Worth saying, because storage
            // is suspended and a release here is not a rental release.
            'lease_only'       => (! $hire->isCommercialLetting() && $hire->isLeased()) ? [
                'lessor'       => $hire->lease?->lessor?->name,
                'lease_job_no' => $hire->lease?->yardJob?->job_no,
                'on_hire_date' => $hire->lease?->on_hire_date?->format('d M Y'),
            ] : null,
        ]);
    }

    /**
     * The open sub jobs under a visit's main job, for the gate-out warning:
     * number, purpose, party, holder, opened on, last movement, link.
     */
    private function openSubJobsFor(?YardJob $job): array
    {
        if (! $job) {
            return [];
        }

        $open = app(\App\Services\JobLifecycleService::class)->openDescendants($job->rootJob());

        return $open->load(['jobType', 'customer', 'heldBy'])->map(function (YardJob $sub) {
            $last = GateMovement::where('yard_job_id', $sub->id)
                ->orderByRaw('COALESCE(gate_out_time, gate_in_time) DESC')
                ->first();

            return [
                'job_no'        => $sub->job_no,
                'purpose'       => $sub->jobType?->job_type_name ?? $sub->job_type_code,
                'status'        => YardJob::statusLabel($sub->status),
                'party'         => $sub->customer?->name,
                'holder'        => $sub->heldBy?->name,
                'opened_on'     => $sub->started_at?->format('d M Y'),
                'last_movement' => $last
                    ? ($last->movement_type === 'out' ? 'Out ' : 'In ')
                        . ($last->gate_out_time ?? $last->gate_in_time)?->format('d M Y H:i')
                    : null,
                'url'           => route('yard.jobs.show', $sub),
            ];
        })->values()->all();
    }

    /**
     * Does a Guard Post capture exist for this container + direction? Lets the
     * gate officer see the guard's clearance status while typing/scanning, and
     * link a cleared capture without going through the queue. No-op when the
     * Guard Post feature is off.
     */
    public function guardPostCheck(Request $request): \Illuminate\Http\JsonResponse
    {
        if (! \App\Models\CompanySetting::current()->enable_guard_post) {
            return response()->json(['enabled' => false, 'match' => false]);
        }

        $no  = strtoupper(trim($request->query('container_no', '')));
        $dir = $request->query('direction') === 'out' ? 'gate_out' : 'gate_in';

        if ($no === '') {
            return response()->json(['enabled' => true, 'match' => false]);
        }

        $base = GuardCapture::where('container_number', $no)->where('direction', $dir);

        // Prefer a cleared, not-yet-linked capture (the actionable one); otherwise
        // surface the latest capture so pending/hold/rejected are still visible.
        $cleared = (clone $base)->where('status', 'cleared')
            ->whereNull('linked_gate_movement_id')->latest('id')->first();
        $capture = $cleared ?? (clone $base)->latest('id')->first();

        if (! $capture) {
            return response()->json(['enabled' => true, 'match' => false]);
        }

        // Relations the verification panel reads (guard/officer names).
        $capture->loadMissing(['capturedBy', 'clearedBy', 'equipmentType']);

        return response()->json([
            'enabled'    => true,
            'match'      => true,
            'actionable' => (bool) $cleared,   // cleared + unlinked + right direction
            // The full verification panel (photos + driver/vehicle detail), rendered
            // from the same partial the queue-promote path @includes. No re-scan
            // buttons here — the officer keyed the number themselves.
            'panel_html' => view('yard.partials.guard-post-panel', [
                'guardCapture' => $capture,
                'rescan'       => false,
            ])->render(),
            'capture'    => [
                'id'           => $capture->id,
                'reference_no' => $capture->reference_no,
                'status'       => $capture->status,
                'status_label' => $capture->status_label,
                'direction'    => $capture->direction,
                'cleared_at'   => $capture->cleared_at?->format('d M Y H:i'),
                'linked'       => (bool) $capture->linked_gate_movement_id,
            ],
            'prefill'    => $cleared ? [
                'guard_capture_id'  => $cleared->id,
                'equipment_type_id' => $cleared->equipment_type_id,
                'vehicle_plate'     => $cleared->vehicle_number,
                'driver_name'       => $cleared->driver_name,
                'driver_ic'         => $cleared->nic_number,
                'driver_phone'      => $cleared->driver_phone,
            ] : null,
        ]);
    }

    // -------------------------------------------------------------------------
    // Gate-Out autocomplete: returns containers currently in yard matching query
    // Used by Select2 on the Gate-Out container number field.
    // -------------------------------------------------------------------------
    public function inYardSearch(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = strtoupper(trim($request->query('q', '')));

        $containers = Container::with(['customer', 'equipmentType'])
            ->whereIn('status', Container::IN_YARD_STATUSES)
            ->when($q, fn ($query) => $query->where('container_no', 'like', '%' . $q . '%'))
            ->orderBy('container_no')
            ->limit(25)
            ->get();

        // The party shown is the one the visit belongs to, not the one cached on
        // the container master. A gate-out records the gate-in's customer, so
        // the search that offers the container has to say the same thing —
        // otherwise the operator is shown one party and the system saves
        // another, which reads as a bug whichever of the two is right.
        $visitCustomers = app(\App\Services\ContainerCustodyService::class)->visitCustomerIdsFor($containers);
        $names = Customer::whereIn('id', array_filter($visitCustomers))->pluck('name', 'id');

        // Arrivals and departures from the ledger, batched for the page. Same
        // reasoning as the customer above: the master holds only the latest
        // visit and drifts when a gate write is missed.
        $visits = ContainerVisitDates::forCollection($containers);

        return response()->json([
            'results' => $containers->map(fn ($c) => [
                'id'       => $c->container_no,
                'text'     => $c->container_no,
                'customer' => $names[$visitCustomers[$c->id] ?? null] ?? ($c->customer->name ?? 'Unknown'),
                'eqt_code' => $c->equipmentType?->eqt_code,
                // Shared calculation, not a bare diffInDays(): the badge this
                // feeds sits beside others drawn from DaysInYard, and two of
                // them disagreeing on one screen is worse than either.
                'days'     => DaysInYard::between(
                    $visits[$c->id]['gate_in']  ?? null,
                    $visits[$c->id]['gate_out'] ?? null,
                ),
            ]),
        ]);
    }

    // -------------------------------------------------------------------------
    // Driver master typeahead: match previously-seen drivers by name / NIC /
    // phone so the operator can pick instead of re-keying. Used by the driver
    // autocomplete on the gate-in and gate-out forms.
    // -------------------------------------------------------------------------
    public function driverSearch(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $like = '%' . $q . '%';
        $drivers = \App\Models\Driver::query()
            ->where(fn ($w) => $w->where('name', 'like', $like)
                ->orWhere('nic_number', 'like', $like)
                ->orWhere('phone', 'like', $like))
            ->orderByDesc('last_seen_at')
            ->limit(10)
            ->get(['id', 'nic_number', 'name', 'phone', 'last_seen_at']);

        return response()->json([
            'results' => $drivers->map(fn ($d) => [
                'id'         => $d->id,
                'nic_number' => $d->nic_number,
                'name'       => $d->name,
                'phone'      => $d->phone,
                'last_seen'  => $d->last_seen_at?->format('d M Y'),
            ]),
        ]);
    }

    // -------------------------------------------------------------------------
    // Tariff Lookup (AJAX) — returns active tariff details for a customer
    // -------------------------------------------------------------------------
    public function tariffLookup(int $customerId)
    {
        $header = StorageMasterHeader::with('details.equipmentType')
            ->where('customer_id', $customerId)
            ->where('is_active', true)
            ->where('valid_from', '<=', today())
            ->where(function ($q) {
                $q->whereNull('valid_to')->orWhere('valid_to', '>=', today());
            })
            ->latest('valid_from')
            ->first();

        if (! $header) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found'         => true,
            'free_days'     => $header->default_free_days,
            'valid_from'    => $header->valid_from->toDateString(),
            'valid_to'      => $header->valid_to?->toDateString(),
            'rates'         => $header->details->map(fn ($d) => [
                'equipment_type_id' => $d->equipment_type_id,
                'eqt_code'          => $d->equipmentType?->eqt_code,
                'description'       => $d->equipmentType?->description,
                'storage_rate'      => (float) $d->storage_rate,
                'currency'          => $d->currency,
            ])->values(),
        ]);
    }

    public function calculate(Request $request)
    {
        $validated = $request->validate([
            'container_no' => ['required', 'string', 'exists:containers,container_no'],
            'to_date'      => ['nullable', 'date'],
        ]);

        $container = ContainerNumbers::findOrFail($validated['container_no'])->load('customer');

        $storage = YardStorage::where('container_id', $container->id)
            ->whereNull('gate_out_date')
            ->whereIn('hire_type', ['normal', 'resumed'])
            ->latest()
            ->first();

        if (!$storage) {
            return response()->json(['error' => 'No active storage record found.'], 404);
        }

        $toDate         = $validated['to_date'] ? now()->parse($validated['to_date']) : today();
        $totalDays      = max(1, $storage->gate_in_date->diffInDays($toDate));
        $chargeableDays = max(0, $totalDays - $storage->free_days);
        $subtotal       = $chargeableDays * $storage->daily_rate;

        return response()->json([
            'container_no'    => $container->container_no,
            'customer'        => $container->customer->name,
            'gate_in_date'    => $storage->gate_in_date->toDateString(),
            'to_date'         => $toDate->toDateString(),
            'total_days'      => $totalDays,
            'free_days'       => $storage->free_days,
            'chargeable_days' => $chargeableDays,
            'daily_rate'      => $storage->daily_rate,
            'subtotal'        => round($subtotal, 2),
        ]);
    }

    // -------------------------------------------------------------------------
    // Survey Lookup (AJAX) — returns survey data for gate-in auto-fill
    // -------------------------------------------------------------------------
    public function surveyLookup(Survey $survey)
    {
        $survey->load(['container', 'equipmentType', 'customer']);

        return response()->json([
            'id'                => $survey->id,
            'survey_no'         => $survey->survey_no,
            'container_no'      => $survey->container_no,
            'equipment_type_id' => $survey->equipment_type_id,
            'eqt_code'          => $survey->equipmentType?->eqt_code,
            'size'              => $survey->size,
            'type_code'         => $survey->type_code,
            'customer_id'       => $survey->customer_id,
            'customer_name'     => $survey->customer?->name,
            'condition'         => $survey->overall_condition,
        ]);
    }

    // -------------------------------------------------------------------------
    // Container Lookup (AJAX)
    // -------------------------------------------------------------------------
    public function lookup(string $containerNo)
    {
        $container = ContainerNumbers::find($containerNo)?->load('customer');

        if (!$container) {
            return response()->json(['found' => false]);
        }

        $container->load('equipmentType');

        // The customer belongs to the visit, not to the box. Gate-out records
        // the gate-in's party, so the form has to show that party — reading
        // `containers.customer_id` here is what made a correctly-saved gate-out
        // look wrong on screen, because the master can hold a different value
        // and nothing about the visit says so.
        $visitCustomerId = app(\App\Services\ContainerCustodyService::class)->visitCustomerId($container);
        $visitCustomer   = $visitCustomerId ? Customer::find($visitCustomerId) : null;

        return response()->json([
            'found'              => true,
            'id'                 => $container->id,
            'container_no'       => $container->container_no,
            'equipment_type_id'  => $container->equipment_type_id,
            'eqt_code'           => $container->equipmentType?->eqt_code,
            'eqt_description'    => $container->equipmentType?->description,
            'size'               => $container->size,
            'type_code'          => $container->type_code,
            'condition'          => $container->condition,
            // The visit's cargo status, as gate-out records it (Rule 4).
            'cargo_status'       => \App\Support\ContainerVisitState::for($container)->cargoStatus,
            'status'             => $container->status,
            'customer_id'        => $visitCustomerId ?? $container->customer_id,
            'customer_name'      => $visitCustomer?->name ?? $container->customer?->name,
            // True when the party came from the visit rather than from the
            // master's cached value. False means this container has no movement
            // history to read, which is the one case the master is still used.
            'customer_from_visit' => $visitCustomerId !== null
                && $visitCustomerId !== (int) $container->customer_id,
            'location'           => "{$container->location_zone}-{$container->location_row}{$container->location_bay}-T{$container->location_tier}",
            // From the gate ledger, like the customer above it: the master's
            // column is a `date`, holds only the latest visit, and drifts when
            // a gate write is missed.
            'gate_in_date'       => ContainerVisitDates::forContainer($container->id)['gate_in']?->toDateString(),
        ]);
    }
}
