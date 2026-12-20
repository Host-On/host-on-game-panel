<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Services\Infrastructure\BootstrapTokenService;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;

/**
 * Tests the bootstrap token service: one-time consume semantics, rejection
 * logging for invalid tokens and the job-wide revoke used when a job is
 * reaped or retried.
 */
class BootstrapTokenServiceTest extends IntegrationTestCase
{
    protected BootstrapTokenService $service;

    public function setUp(): void
    {
        parent::setUp();
        $this->service = $this->app->make(BootstrapTokenService::class);
    }

    protected function makeJob(): ProvisioningJob
    {
        $user = User::query()->where('username', 'demo')->firstOrFail();

        return ProvisioningJob::query()->create([
            'uuid' => Str::uuid()->toString(),
            'external_id' => 'HO-BST-' . Str::random(6),
            'user_id' => $user->id,
            'status' => ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP,
            'attempt_count' => 1,
        ]);
    }

    public function testIssueAndConsumeRoundtrip(): void
    {
        $job = $this->makeJob();

        ['token' => $plain, 'model' => $model] = $this->service->issue($job);

        // The plaintext is never persisted, only its hash.
        $this->assertNotSame($plain, $model->token_hash);
        $this->assertSame(hash('sha256', $plain), $model->token_hash);

        $resolved = $this->service->consume($plain);

        $this->assertSame($job->id, $resolved->id);
        $this->assertNotNull($model->fresh()->used_at);
    }

    public function testConsumeRejectsAnUnknownToken(): void
    {
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage('Invalid, expired or already used bootstrap token.');

        $this->service->consume(Str::random(64));
    }

    public function testConsumeIsOneTimeOnly(): void
    {
        $job = $this->makeJob();
        ['token' => $plain] = $this->service->issue($job);

        $this->service->consume($plain);

        $this->expectException(InfrastructureException::class);
        $this->service->consume($plain);
    }

    public function testConsumeRejectsExpiredTokens(): void
    {
        $job = $this->makeJob();
        ['token' => $plain, 'model' => $model] = $this->service->issue($job, ttlMinutes: 60);

        $model->update(['expires_at' => now()->subMinutes(1)]);

        $this->expectException(InfrastructureException::class);
        $this->service->consume($plain);
    }

    public function testConsumeRejectsRevokedTokens(): void
    {
        $job = $this->makeJob();
        ['token' => $plain] = $this->service->issue($job);

        $this->service->revoke($plain);

        $this->expectException(InfrastructureException::class);
        $this->service->consume($plain);
    }

    public function testConsumeLogsAWarningOnInvalidTokens(): void
    {
        Log::spy();

        try {
            $this->service->consume(Str::random(64));
            $this->fail('consume() must throw for invalid tokens.');
        } catch (InfrastructureException) {
            // expected
        }

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'Bootstrap token rejected')
                && array_key_exists('ip', $context);
        });
    }

    public function testRevokeForJobRevokesOnlyThatJobsTokens(): void
    {
        $jobA = $this->makeJob();
        $jobB = $this->makeJob();

        ['token' => $plainA, 'model' => $tokenA] = $this->service->issue($jobA);
        ['model' => $tokenA2] = $this->service->issue($jobA);
        ['token' => $plainB, 'model' => $tokenB] = $this->service->issue($jobB);

        $this->service->revokeForJob($jobA->id);

        $this->assertTrue($tokenA->fresh()->revoked, 'All tokens of the job must be revoked.');
        $this->assertTrue($tokenA2->fresh()->revoked, 'All tokens of the job must be revoked.');
        $this->assertFalse($tokenB->fresh()->revoked, 'Tokens of OTHER jobs must stay usable.');

        // The revoked token must no longer be consumable.
        $this->expectException(InfrastructureException::class);
        $this->service->consume($plainA);
    }
}
