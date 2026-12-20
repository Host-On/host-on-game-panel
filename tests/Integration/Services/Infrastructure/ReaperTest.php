<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Pterodactyl\Models\BootstrapToken;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

/**
 * Verifies the reaper command: expired bootstrap callbacks and stalled
 * running jobs are failed, everything else is left untouched. The reaper
 * deliberately NEVER deletes VMs.
 */
class ReaperTest extends IntegrationTestCase
{
    protected function makeJob(string $status): ProvisioningJob
    {
        $user = User::query()->where('username', 'demo')->firstOrFail();

        return ProvisioningJob::query()->create([
            'uuid' => Str::uuid()->toString(),
            'external_id' => 'HO-REAP-' . Str::random(6),
            'user_id' => $user->id,
            'status' => $status,
            'attempt_count' => 1,
        ]);
    }

    protected function makeToken(ProvisioningJob $job, array $overrides = []): BootstrapToken
    {
        return BootstrapToken::query()->create(array_merge([
            'uuid' => Str::uuid()->toString(),
            'token_hash' => hash('sha256', Str::random(64)),
            'provisioning_job_id' => $job->id,
            'expires_at' => now()->addMinutes(60),
            'revoked' => false,
        ], $overrides));
    }

    public function test_expired_bootstrap_token_revokes_token_and_fails_job(): void
    {
        $job = $this->makeJob(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP);
        $token = $this->makeToken($job, ['expires_at' => now()->subMinutes(5)]);

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $token = $token->fresh();
        $job = $job->fresh();

        $this->assertTrue($token->revoked, 'The expired token must be revoked.');
        $this->assertNull($token->used_at, 'The expired token must stay unused.');

        $this->assertSame(ProvisioningJob::STATUS_FAILED, $job->status);
        $this->assertSame('Bootstrap callback not received within TTL; VM may need manual review.', $job->error);
        $this->assertNotNull($job->failed_at);
    }

    public function test_fresh_bootstrap_token_leaves_job_untouched(): void
    {
        $job = $this->makeJob(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP);
        $token = $this->makeToken($job);

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $this->assertFalse($token->fresh()->revoked);
        $this->assertSame(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP, $job->fresh()->status);
        $this->assertNull($job->fresh()->error);
    }

    public function test_used_or_revoked_tokens_are_ignored(): void
    {
        $usedJob = $this->makeJob(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP);
        $this->makeToken($usedJob, ['expires_at' => now()->subMinutes(5), 'used_at' => now()->subMinutes(10)]);

        $revokedJob = $this->makeJob(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP);
        $this->makeToken($revokedJob, ['expires_at' => now()->subMinutes(5), 'revoked' => true]);

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $this->assertSame(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP, $usedJob->fresh()->status);
        $this->assertSame(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP, $revokedJob->fresh()->status);
    }

    public function test_expired_token_for_completed_job_is_not_reaped(): void
    {
        $job = $this->makeJob(ProvisioningJob::STATUS_COMPLETED);
        $token = $this->makeToken($job, ['expires_at' => now()->subMinutes(5), 'used_at' => now()]);

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $this->assertSame(ProvisioningJob::STATUS_COMPLETED, $job->fresh()->status);
    }

    public function test_stalled_running_job_is_failed(): void
    {
        $job = $this->makeJob(ProvisioningJob::STATUS_RUNNING);
        $job->forceFill(['updated_at' => now()->subMinutes(45)])->save();

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $job = $job->fresh();
        $this->assertSame(ProvisioningJob::STATUS_FAILED, $job->status);
        $this->assertSame('Job stalled (worker crash?). Retry available.', $job->error);
    }

    public function test_active_running_job_is_not_touched(): void
    {
        $job = $this->makeJob(ProvisioningJob::STATUS_RUNNING);
        $job->forceFill(['updated_at' => now()->subMinutes(2)])->save();

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $this->assertSame(ProvisioningJob::STATUS_RUNNING, $job->fresh()->status);
        $this->assertNull($job->fresh()->error);
    }

    public function test_reaper_does_not_touch_the_game_service_status(): void
    {
        // The reaper only fails the job; any service state decision stays with
        // the administrator (the VM may still be bootstrappable by hand).
        $user = User::query()->where('username', 'demo')->firstOrFail();

        $service = GameService::query()->create([
            'uuid' => Str::uuid()->toString(),
            'user_id' => $user->id,
            'name' => 'Reaper Test Service',
            'status' => GameService::STATUS_PROVISIONING,
        ]);

        $job = $this->makeJob(ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP);
        $job->update(['game_service_id' => $service->id]);
        $this->makeToken($job, ['expires_at' => now()->subMinutes(5)]);

        $this->artisan('hoston:reap-provisioning')->assertExitCode(0);

        $this->assertSame(ProvisioningJob::STATUS_FAILED, $job->fresh()->status);
        $this->assertSame(GameService::STATUS_PROVISIONING, $service->fresh()->status, 'The reaper must not change the game service status.');
    }
}
