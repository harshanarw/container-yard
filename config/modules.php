<?php

/**
 * Module Registry — single source of truth for all access-controlled modules.
 *
 * Each entry defines:
 *   label   — human-readable name used in the Access Control UI
 *   section — sidebar/grouping label for the permission matrix UI
 *   actions — ordered list of actions available on the module
 *
 * Running `php artisan permissions:sync` will create any missing Permission
 * records and leave existing assignments untouched.
 *
 * ADDING A NEW MODULE:
 *   1. Add an entry here.
 *   2. Run: php artisan permissions:sync
 *   3. Assign the new permissions to roles in the Access Control UI.
 */

return [

    // ── Billing ───────────────────────────────────────────────────────────────

    'billing.storage' => [
        'label'   => 'Storage Billing',
        'section' => 'Billing',
        'actions' => ['view', 'create', 'edit', 'delete', 'approve', 'pdf', 'email'],
    ],

    'billing.storage-handling' => [
        'label'   => 'Storage & Handling Billing',
        'section' => 'Billing',
        // 'manual' is deliberately separate from 'create': it prices a bill
        // outside the customer's agreed tariff, so holding it is a decision
        // rather than a consequence of being allowed to raise invoices.
        'actions' => ['view', 'create', 'manual', 'edit', 'delete', 'approve', 'pdf'],
    ],

    'billing.reefer' => [
        'label'   => 'Reefer Electricity Billing',
        'section' => 'Billing',
        'actions' => ['view', 'create', 'edit', 'delete', 'approve', 'pdf'],
    ],

    'billing.repair' => [
        'label'   => 'Repair Invoices',
        'section' => 'Billing',
        'actions' => ['view', 'create', 'edit', 'delete', 'approve', 'pdf'],
    ],

    'billing.general' => [
        'label'   => 'General Invoicing',
        'section' => 'Billing',
        'actions' => ['view', 'create', 'edit', 'delete', 'post', 'void', 'pdf', 'email'],
    ],

    // ── Yard Operations ───────────────────────────────────────────────────────

    'yard' => [
        'label'   => 'Yard Gate Operations',
        'section' => 'Yard',
        'actions' => ['view', 'gate-in', 'gate-out', 'movement-edit', 'movement-delete', 'backdate', 'equipment-type-change'],
    ],

    'yard.jobs' => [
        'label'   => 'Yard Jobs',
        'section' => 'Yard',
        // 'complete' (complete or cancel) and 'reopen' are separate from
        // 'edit' (Rule 5.3): closing a job ends its costing, and reopening a
        // closed one is a supervisor's decision, so both are granted apart.
        'actions' => ['view', 'edit', 'complete', 'reopen'],
    ],

    'yard.reefer' => [
        'label'   => 'Reefer Sessions',
        'section' => 'Yard',
        // 'amend' is separate from plug-in/plug-out on purpose: correcting a
        // chargeable quantity after the fact is a supervisor's decision, not a
        // gate clerk's, so it is granted to fewer people.
        'actions' => ['view', 'plug-in', 'plug-out', 'temp-log', 'amend'],
    ],

    'yard.hire' => [
        'label'   => 'Container Hires',
        'section' => 'Yard',
        'actions' => ['view', 'create', 'off_hire', 'cancel'],
    ],

    'yard.cargo-transfer' => [
        'label'   => 'Cargo Transfers (Container Substitution)',
        'section' => 'Yard',
        'actions' => ['view', 'create', 'complete'],
    ],

    'yard.lessor-hire' => [
        'label'   => 'Lessor On-Hire (yard as lessee)',
        'section' => 'Yard',
        'actions' => ['view', 'create', 'off_hire'],
    ],

    // ── Operations ────────────────────────────────────────────────────────────

    'surveys' => [
        'label'   => 'Surveys',
        'section' => 'Operations',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'estimates' => [
        'label'   => 'Repair Estimates',
        'section' => 'Operations',
        'actions' => ['view', 'create', 'edit', 'delete', 'approve'],
    ],

    'work-orders' => [
        'label'   => 'Work Orders',
        'section' => 'Operations',
        'actions' => ['view', 'create', 'edit', 'delete', 'approve'],
    ],

    'approvals' => [
        'label'   => 'Approvals',
        'section' => 'Operations',
        'actions' => ['view', 'approve', 'reject'],
    ],

    'guard-post' => [
        'label'   => 'Guard Post',
        'section' => 'Operations',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    // ── Customers & Containers ────────────────────────────────────────────────

    'customers' => [
        'label'   => 'Customers',
        'section' => 'Customers & Containers',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'containers' => [
        'label'   => 'Containers',
        'section' => 'Customers & Containers',
        'actions' => ['view', 'create', 'edit', 'delete', 'hold', 'pti'],
    ],

    'container-bookings' => [
        'label'   => 'Container Bookings',
        'section' => 'Customers & Containers',
        'actions' => ['view', 'create', 'edit', 'allocate', 'cancel', 'delete'],
    ],

    // ── Masters — Tariffs ─────────────────────────────────────────────────────

    'masters.reefer-tariff' => [
        'label'   => 'Reefer Electricity Tariff',
        'section' => 'Masters - Tariffs',
        'actions' => ['view', 'create', 'edit', 'delete', 'toggle'],
    ],

    'masters.storage-tariff' => [
        'label'   => 'Storage Tariff',
        'section' => 'Masters - Tariffs',
        'actions' => ['view', 'create', 'edit', 'delete', 'toggle'],
    ],

    'masters.handling-tariff' => [
        'label'   => 'Handling Tariff',
        'section' => 'Masters - Tariffs',
        'actions' => ['view', 'create', 'edit', 'delete', 'toggle'],
    ],

    'masters.mr-tariff' => [
        'label'   => 'M&R Tariff',
        'section' => 'Masters - Tariffs',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.washing-tariff' => [
        'label'   => 'Washing / Cleaning Tariff',
        'section' => 'Masters - Tariffs',
        'actions' => ['view', 'create', 'edit', 'delete', 'toggle'],
    ],

    // ── Masters — Operations ─────────────────────────────────────────────────

    'masters.job-types' => [
        'label'   => 'Gate-In Job Types',
        'section' => 'Masters - Operations',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    // The driver master. DriverController gated on `users.role` — the label
    // column — because these were never seeded, while every other screen
    // resolves permissions from the `user_roles` pivot. The two can disagree,
    // and a menu item that appears for one and 403s on the other is how that
    // shows up.
    'masters.drivers' => [
        'label'   => 'Drivers',
        'section' => 'Masters - Operations',
        'actions' => ['view', 'edit', 'delete'],
    ],

    // ── Masters — Reference Data ──────────────────────────────────────────────

    'masters.charge-codes' => [
        'label'   => 'Charge Codes',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.tax-codes' => [
        'label'   => 'Tax Codes',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.currencies' => [
        'label'   => 'Currencies',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.banks' => [
        'label'   => 'Banks',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.exchange-rates' => [
        'label'   => 'Exchange Rates',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.equipment-types' => [
        'label'   => 'Equipment Types',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.container-grades' => [
        'label'   => 'Container Grades',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.storage-zones' => [
        'label'   => 'Storage Zones & Slots',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.customer-types' => [
        'label'   => 'Customer Types',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.mr-codes' => [
        'label'   => 'M&R Codes',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.repair-categories' => [
        'label'   => 'Repair Categories',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.damage-rules' => [
        'label'   => 'Damage Assessment Rules',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.checklist-items' => [
        'label'   => 'Checklist Items',
        'section' => 'Masters - Reference',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'masters.countries' => [
        'label'       => 'Countries & States',
        'section'     => 'Masters - Reference',
        'system_only' => true,
        'actions'     => ['view', 'create', 'edit', 'delete'],
    ],

    // ── Finance ───────────────────────────────────────────────────────────────

    'finance.setup' => [
        'label'   => 'Finance Setup (Fiscal Years)',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'finance.periods' => [
        'label'   => 'Accounting Periods',
        'section' => 'Finance',
        'actions' => ['view', 'close', 'reopen'],
    ],

    'finance.coa' => [
        'label'   => 'Chart of Accounts',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'finance.mappings' => [
        'label'   => 'Account Mappings',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'finance.gl' => [
        'label'   => 'General Ledger',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'post', 'void'],
    ],

    'finance.ar' => [
        'label'   => 'AR / Invoice Posting',
        'section' => 'Finance',
        'actions' => ['view', 'post', 'void'],
    ],

    'finance.receipts' => [
        'label'   => 'Receipts',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'confirm', 'void', 'delete', 'pdf', 'email'],
    ],

    'finance.vouchers' => [
        'label'   => 'Payment Vouchers',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'confirm', 'void', 'pdf', 'email'],
    ],

    'finance.ar-credit-notes' => [
        'label'   => 'AR Credit Notes',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'approve', 'delete', 'pdf', 'email'],
    ],

    'finance.ap-credit-notes' => [
        'label'   => 'AP Credit Notes',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'approve', 'delete', 'pdf', 'email'],
    ],

    'finance.ap' => [
        'label'   => 'AP / Supplier Invoices',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'post', 'void', 'delete'],
    ],

    'finance.bank-reconciliation' => [
        'label'   => 'Bank Reconciliation',
        'section' => 'Finance',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    // ── Reports ───────────────────────────────────────────────────────────────

    'reports' => [
        'label'   => 'Reports',
        'section' => 'Reports',
        'actions' => ['view'],
    ],

    // Separate from reports.view on purpose, like gate-check below: this screen
    // shows what every customer is worth, week by week. The people who read
    // throughput are not automatically the people who should read revenue.
    'weekly-revenue' => [
        'label'   => 'Weekly Performance - Revenue',
        'section' => 'Reports',
        'actions' => ['view'],
    ],

    // Separate from reports.view on purpose: the people who correct gate data
    // are a smaller group than the people who read reports, and this screen
    // links straight to the movement edit form.
    'gate-check' => [
        'label'   => 'Gate Data Check',
        'section' => 'Reports',
        'actions' => ['view', 'review'],
    ],

    // Separate from reports.view: this one is sent to shipping lines as a
    // statement of what they had in the yard on a date, so it reads more like
    // an account than an operations screen.
    'container-stock' => [
        'label'   => 'Container Stock (As At)',
        'section' => 'Reports',
        'actions' => ['view'],
    ],

    'container-inquiry' => [
        'label'   => 'Container Inquiry',
        'section' => 'Reports',
        'actions' => ['view'],
    ],

    // ── Settings ──────────────────────────────────────────────────────────────

    'settings.users' => [
        'label'   => 'User Management',
        'section' => 'Settings',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'settings.company' => [
        'label'       => 'Company Settings',
        'section'     => 'Settings',
        'system_only' => true,
        'actions'     => ['view', 'edit'],
    ],

    'settings.cloud-storage' => [
        'label'       => 'Document Storage',
        'section'     => 'Settings',
        'system_only' => true,
        'actions'     => ['view', 'edit'],
    ],

    // M&R choices of the yard (App\Support\MrSettings): Admin and System
    // Administrator always; grant to e.g. an M&R manager.
    'settings.mr' => [
        'label'   => 'M&R Settings',
        'section' => 'Settings',
        'actions' => ['view', 'edit'],
    ],

    'settings.approval-workflows' => [
        'label'   => 'Approval Workflows',
        'section' => 'Settings',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'access-control' => [
        'label'   => 'Access Control',
        'section' => 'Settings',
        'actions' => ['view', 'create', 'edit', 'delete'],
    ],

    'audit-log' => [
        'label'   => 'Audit Log',
        'section' => 'Settings',
        'actions' => ['view'],
    ],

    // ── Overtime (OT) Billing ─────────────────────────────────────────────────

    'ot.settings' => [
        'label'   => 'OT Working Hours, Holidays & Tariff',
        'section' => 'Settings',
        'actions' => ['view', 'edit', 'approve'],
    ],

    'ot.receipt' => [
        'label'   => 'Overtime Receipts',
        'section' => 'Billing',
        'actions' => ['view', 'generate', 'approve', 'cancel', 'override-amount', 'pdf'],
    ],

    'gatein.ot' => [
        'label'   => 'Gate-In Overtime',
        'section' => 'Yard Operations',
        'actions' => ['select', 'override'],
    ],

    'ot.reports' => [
        'label'   => 'Overtime Reports',
        'section' => 'Reports',
        'actions' => ['view'],
    ],

];
