<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Demo\DemoClient;
use App\Services\Demo\DemoMasters;
use App\Services\Demo\DemoScenario;
use App\Services\Demo\DemoStepFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Rebuild a demonstration database: clear every transaction, the old demo's
 * customers, containers and tariffs, switch M&R to IICL / CEDEX, create fresh
 * masters, then play a few months of yard life through the screens (gate,
 * jobs, storage, reefers, M&R, hire, billing) up to today.
 *
 * Refuses unless the database name contains "demo". E-mail, notifications
 * and outside HTTP calls are faked for the whole run, and no file is
 * uploaded, so nothing reaches a mail server or cloud storage.
 *
 *   php artisan demo:build --dry-run          what would be cleared, the plan
 *   php artisan demo:build --force            rebuild (no questions)
 */
class DemoBuildCommand extends Command
{
    protected $signature = 'demo:build
        {--from=2026-08-01 : first day of the demo story}
        {--boxes=140 : how many containers}
        {--seed=2026 : the plan is the same for the same seed}
        {--dry-run : show the plan, change nothing}
        {--force : no confirmation}';

    protected $description = 'Rebuild a demo database: clear transactions, fresh masters, months of yard activity through the screens (demo databases only)';

    public function handle(): int
    {
        $db = (string) DB::getDatabaseName();
        if (! str_contains(strtolower($db), 'demo')) {
            $this->error("Refused: database \"{$db}\" is not a demo database (its name must contain \"demo\").");
            return self::FAILURE;
        }

        $from = Carbon::parse($this->option('from'))->startOfDay();
        $to   = now();
        $this->info("Demo build on {$db}: {$from->toDateString()} to {$to->toDateString()}, " . (int) $this->option('boxes') . ' boxes.');

        if ($this->option('dry-run')) {
            Artisan::call('cyms:reset-transactions', ['--dry-run' => true, '--reset-containers' => true]);
            $this->line(Artisan::output());
            $this->warn('Dry run: nothing changed.');
            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm("This DELETES every transaction, customer and container in {$db}. Continue?", false)) {
            return self::SUCCESS;
        }

        // Every transport the app's mailers can pick (ConfiguredMailer reads the
        // database's e-mail settings) delivers nowhere for this run.
        foreach (['smtp', 'smtp-no-verify', 'sendmail', 'mailgun', 'ses', 'postmark', 'microsoft365', 'log'] as $transport) {
            Mail::extend($transport, fn () => new \Symfony\Component\Mailer\Transport\NullTransport());
        }
        // In-app notifications are stored as usual (the demo's users see them);
        // nothing is broadcast and no outside HTTP call is made.
        config(['mail.default' => 'array', 'broadcasting.default' => 'null', 'queue.default' => 'sync', 'session.driver' => 'array']);
        Http::fake();

        $say = fn (string $m) => $this->line($m);
        $started = microtime(true);

        try {
            $this->step('Clearing transactions');
            if (Artisan::call('cyms:reset-transactions', ['--force' => true, '--reset-containers' => true]) !== 0) {
                throw new DemoStepFailed('cyms:reset-transactions failed: ' . Artisan::output());
            }

            $masters = new DemoMasters($say);
            $masters->wipe();
            $this->step('M&R codes');
            $masters->mrCodes();
            $this->step('Masters');
            $customers = $masters->customers();
            $masters->tariffs($customers, $from);

            $users = $this->users();
            $client = new DemoClient($users['admin'], $users['admin']);
            $scenario = new DemoScenario($client, $customers, $users, $from, $to,
                (int) $this->option('boxes'), $say);
            $this->step('Planning');
            $scenario->plan((int) $this->option('seed'));
            $this->step('Playing the story through the screens');
            $scenario->play();

            // A working yard has read its older notifications; the last few days stay unread.
            $read = DB::table('notifications')->whereNull('read_at')->where('created_at', '<', now()->subDays(3))
                ->update(['read_at' => DB::raw('DATE_ADD(created_at, INTERVAL 2 HOUR)')]);
            $this->line("Notifications older than three days marked read: {$read}.");
        } catch (DemoStepFailed $e) {
            $this->error($e->getMessage());
            $this->warn('Stopped. The database is part-built: run demo:build again after fixing the cause.');
            return self::FAILURE;
        } finally {
            if (isset($client) && $client->fallbacks) {
                $this->newLine();
                $this->warn('Done by ' . $users['admin']->name . ' because the role was refused (grant these to the role if they should do it):');
                foreach ($client->fallbacks as $what => $n) {
                    $this->line("  {$what}: {$n}");
                }
            }
        }

        $this->info(sprintf('Done in %.0f s.', microtime(true) - $started));

        return self::SUCCESS;
    }

    /** The yard's staff who do each part, falling back to an administrator. */
    private function users(): array
    {
        $admin = User::where('role', 'system_administrator')->first() ?? User::where('role', 'administrator')->firstOrFail();
        $by = fn (string $role) => User::where('role', $role)->where('status', 'active')->orderBy('id')->first() ?? $admin;

        return [
            'admin'      => $admin,
            'gate'       => $by('gate_officer'),
            'supervisor' => $by('yard_supervisor'),
            'inspector'  => $by('inspector'),
            'billing'    => $by('billing_clerk'),
            'manager'    => $by('administrator'),
        ];
    }

    private function step(string $title): void
    {
        $this->newLine();
        $this->info("== {$title}");
    }
}
