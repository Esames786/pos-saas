<?php

namespace App\Console\Commands;

use App\Models\Master\Tenant;
use App\Services\Edge\EdgeAlertWatchService;
use App\Services\Tenancy\TenancyManager;
use Illuminate\Console\Command;

/**
 * EDGE 0.9.1 (W8) — the Branch Server email alert watch, every minute from the Cloud-only scheduler block. Iterates ACTIVE
 * tenants (TenancyManager::activate — the reports:dispatch-scheduled pattern) and lets EdgeAlertWatchService decide, per
 * paired branch, whether a SILENT / SICK / RECOVERED email is due (one per episode, sent inline). NOT on the Branch Server's
 * CLI allowlist (edge.cli_allowlist), so the appliance's default-deny console boundary refuses it there.
 */
class EdgeAlertsWatchCommand extends Command
{
    protected $signature = 'edge:alerts:watch {--tenant= : Only this tenant_code}';

    protected $description = 'Email the owner when a Branch Server goes silent while the shop is open, or reports a sick database (and when it is fine again).';

    public function handle(TenancyManager $tenancy, EdgeAlertWatchService $watch): int
    {
        $tenants = Tenant::where('status', 'active')
            ->when($this->option('tenant'), fn ($q) => $q->where('tenant_code', $this->option('tenant')))
            ->orderBy('id')->get();

        $totals = [];
        try {
            foreach ($tenants as $tenant) {
                try {
                    $tenancy->activate($tenant);
                } catch (\Throwable $e) {
                    $this->warn("[{$tenant->tenant_code}] activate failed: {$e->getMessage()}");

                    continue;
                }
                if (! $watch->ready()) {
                    continue;
                }
                foreach ($watch->watch($tenant) as $outcome => $n) {
                    $totals[$outcome] = ($totals[$outcome] ?? 0) + $n;
                    if (str_ends_with($outcome, '_sent') || $outcome === 'send_failed') {
                        $this->line("[{$tenant->tenant_code}] {$outcome}: {$n}");
                    }
                }
            }
        } finally {
            try {
                $tenancy->deactivate();
            } catch (\Throwable) {
            }
        }
        ksort($totals);
        $this->info('done: ' . ($totals === [] ? 'nothing to watch' : http_build_query($totals, '', ', ')));

        return ($totals['send_failed'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
