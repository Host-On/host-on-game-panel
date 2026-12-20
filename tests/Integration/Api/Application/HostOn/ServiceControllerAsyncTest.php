<?php

namespace Pterodactyl\Tests\Integration\Api\Application\HostOn;

use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Pterodactyl\Models\GameService;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Jobs\ProcessLifecycleAction;
use Pterodactyl\Models\InfrastructureCluster;
use Pterodactyl\Tests\Integration\Api\Application\ApplicationApiIntegrationTestCase;

/**
 * Verifies that the Billing-API dispatches lifecycle actions asynchronously
 * (HTTP 202 + queued job) instead of blocking the request with Proxmox calls.
 */
class ServiceControllerAsyncTest extends ApplicationApiIntegrationTestCase
{
    /**
     * Create a game service (optionally with a compute instance) directly,
     * without running the full provisioning flow.
     */
    private function makeService(string $status = GameService::STATUS_ACTIVE, ?int $instanceDiskGb = 40): GameService
    {
        $user = User::factory()->create();

        $instance = null;
        if ($instanceDiskGb !== null) {
            $cluster = InfrastructureCluster::query()->create([
                'uuid' => Str::uuid()->toString(),
                'name' => 'Async Test Cluster ' . Str::random(6),
                'type' => InfrastructureCluster::TYPE_FAKE,
                'enabled' => true,
                'maintenance_mode' => false,
            ]);

            $instance = ComputeInstance::query()->create([
                'uuid' => Str::uuid()->toString(),
                'name' => 'vm-async-test',
                'cluster_id' => $cluster->id,
                'vmid' => (string) random_int(10000, 99999),
                'status' => ComputeInstance::STATUS_RUNNING,
                'cpu' => 2,
                'memory' => 4096,
                'disk' => $instanceDiskGb,
            ]);
        }

        return GameService::query()->create([
            'uuid' => Str::uuid()->toString(),
            'user_id' => $user->id,
            'name' => 'Async Test Service',
            'compute_instance_id' => $instance?->id,
            'status' => $status,
            'configuration' => [],
        ]);
    }

    public function testSuspendReturns202AndDispatchesJob(): void
    {
        Queue::fake();

        $service = $this->makeService();

        $this->postJson('/api/application/hoston/services/' . $service->uuid . '/suspend')
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted', 'action' => 'suspend']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_SUSPEND;
        });
    }

    public function testUnsuspendReturns202AndDispatchesJob(): void
    {
        Queue::fake();

        $service = $this->makeService();

        $this->postJson('/api/application/hoston/services/' . $service->uuid . '/unsuspend')
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted', 'action' => 'unsuspend']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_UNSUSPEND;
        });
    }

    public function testDestroyReturns202AndDispatchesJob(): void
    {
        Queue::fake();

        $service = $this->makeService();

        $this->deleteJson('/api/application/hoston/services/' . $service->uuid)
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted', 'action' => 'terminate']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_TERMINATE;
        });
    }

    public function testResizeReturns202AndDispatchesJobWithPayload(): void
    {
        Queue::fake();

        $service = $this->makeService();

        $this->postJson('/api/application/hoston/services/' . $service->uuid . '/resize', [
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 60,
        ])->assertStatus(202)
            ->assertJson(['status' => 'accepted', 'action' => 'resize']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_RESIZE
                && $job->payload === ['cpu' => 4, 'memory' => 8192, 'disk' => 60];
        });
    }

    public function testResizeWithDiskShrinkIsRejectedWith422(): void
    {
        Queue::fake();

        // Instance currently has 40 GB — requesting 20 GB must be rejected
        // synchronously, before any job is dispatched.
        $service = $this->makeService(instanceDiskGb: 40);

        $this->postJson('/api/application/hoston/services/' . $service->uuid . '/resize', [
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 20,
        ])->assertStatus(422)
            // Das Panel rendert Validierungsfehler im eigenen API-Format
            // ({errors: [{code, detail, meta}]}) statt im Laravel-Standard-Shape.
            ->assertJsonPath('errors.0.code', 'ValidationException')
            ->assertJsonPath('errors.0.detail', 'Disk shrinking is not supported.')
            ->assertJsonPath('errors.0.meta.source_field', 'disk');

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }

    public function testResizeValidationErrorsRemain422(): void
    {
        Queue::fake();

        $service = $this->makeService();

        $this->postJson('/api/application/hoston/services/' . $service->uuid . '/resize', [
            'cpu' => 4,
            // memory and disk missing
        ])->assertStatus(422);

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }
}
