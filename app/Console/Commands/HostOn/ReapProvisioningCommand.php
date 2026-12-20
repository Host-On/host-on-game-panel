<?php

namespace Pterodactyl\Console\Commands\HostOn;

use Illuminate\Console\Command;
use Pterodactyl\Models\BootstrapToken;
use Pterodactyl\Models\ProvisioningJob;

/**
 * Reaps stuck provisioning jobs on a schedule:
 *
 * - Jobs parked in "waiting_for_bootstrap" whose bootstrap token has expired
 *   without ever being used: the VM either never booted or could not reach
 *   the panel. The token is revoked and the job is failed — the VM itself is
 *   deliberately NOT deleted (it may still come up later and needs manual
 *   review by an administrator).
 * - Jobs stuck in "running" for more than 30 minutes: the queue worker most
 *   likely crashed mid-run. The job is failed and can be retried.
 */
class ReapProvisioningCommand extends Command
{
    protected $signature = 'hoston:reap-provisioning';

    protected $description = 'Fail provisioning jobs that never received their bootstrap callback or stalled mid-run.';

    /**
     * A running job without any progress for this long is considered stalled.
     */
    protected const STALL_MINUTES = 30;

    public function handle(): int
    {
        $reapedCallbacks = $this->reapExpiredBootstrapCallbacks();
        $reapedStalled = $this->reapStalledRunningJobs();

        if ($reapedCallbacks > 0 || $reapedStalled > 0) {
            $this->info(sprintf(
                'Reaped %d expired bootstrap job(s) and %d stalled job(s).',
                $reapedCallbacks,
                $reapedStalled
            ));
        } else {
            $this->info('No stuck provisioning jobs found.');
        }

        return 0;
    }

    /**
     * Fail "waiting_for_bootstrap" jobs whose one-time bootstrap token
     * expired unused. The VM is NOT deleted automatically.
     */
    protected function reapExpiredBootstrapCallbacks(): int
    {
        $tokens = BootstrapToken::query()
            ->where('revoked', false)
            ->whereNull('used_at')
            ->where('expires_at', '<', now())
            ->with('job')
            ->get();

        $reaped = 0;

        foreach ($tokens as $token) {
            $job = $token->job;

            if (!$job || $job->status !== ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP) {
                continue;
            }

            $token->update(['revoked' => true]);

            $job->update([
                'status' => ProvisioningJob::STATUS_FAILED,
                'error' => 'Bootstrap callback not received within TTL; VM may need manual review.',
                'failed_at' => now(),
            ]);

            ++$reaped;
        }

        return $reaped;
    }

    /**
     * Fail jobs that have been "running" without any update (no step change,
     * no status change) for longer than the stall threshold.
     */
    protected function reapStalledRunningJobs(): int
    {
        $jobs = ProvisioningJob::query()
            ->where('status', ProvisioningJob::STATUS_RUNNING)
            ->where('updated_at', '<', now()->subMinutes(self::STALL_MINUTES))
            ->get();

        foreach ($jobs as $job) {
            $job->update([
                'status' => ProvisioningJob::STATUS_FAILED,
                'error' => 'Job stalled (worker crash?). Retry available.',
                'failed_at' => now(),
            ]);
        }

        return $jobs->count();
    }
}
