<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Mockery;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Models\InfrastructureAuditLog;
use Pterodactyl\Models\InfrastructureIpAllocation;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Services\Nodes\NodeDeletionService;
use Pterodactyl\Services\Infrastructure\IpPoolService;
use Pterodactyl\Services\Servers\ServerDeletionService;
use Pterodactyl\Services\Infrastructure\InfrastructureProviderManager;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningRollbackService;

/**
 * Verifies that the rollback service destroys the resources of a failed
 * provisioning job in reverse order (server → node → VM → IP) and that it
 * NEVER deletes anything when ownership/state is ambiguous.
 */
class ProvisioningRollbackServiceTest extends IntegrationTestCase
{
    protected ProvisioningJob $job;

    public function test_rollback_deletes_resources_in_reverse_order(): void
    {
        $status = $this->provisionFully();

        $this->assertSame(ProvisioningJob::STATUS_COMPLETED, $status);

        $job = $this->job->fresh();
        $serverId = $job->server_id;
        $nodeId = $job->wings_node_id;
        $instance = $job->computeInstance;
        $vmid = $job->vmid;

        $this->assertNotNull($serverId);
        $this->assertNotNull($nodeId);
        $this->assertNotNull($vmid);
        $this->assertNotNull($instance->game_ip);

        // Simulate the state right after an early-phase failure.
        $job->update(['status' => ProvisioningJob::STATUS_FAILED, 'attempt_count' => 1]);

        // Record the call order AND really delete by delegating to the real
        // services.
        $calls = [];

        $realServerDeletion = $this->app->make(ServerDeletionService::class);
        $serverDeletion = Mockery::mock(ServerDeletionService::class);
        $serverDeletion->shouldReceive('withForce')->andReturnSelf();
        $serverDeletion->shouldReceive('handle')->once()->andReturnUsing(function ($server) use (&$calls, $realServerDeletion) {
            $calls[] = 'server';
            $realServerDeletion->withForce()->handle($server);
        });
        $this->app->instance(ServerDeletionService::class, $serverDeletion);

        $realNodeDeletion = $this->app->make(NodeDeletionService::class);
        $nodeDeletion = Mockery::mock(NodeDeletionService::class);
        $nodeDeletion->shouldReceive('handle')->once()->andReturnUsing(function ($node) use (&$calls, $realNodeDeletion) {
            $calls[] = 'node';

            return $realNodeDeletion->handle($node);
        });
        $this->app->instance(NodeDeletionService::class, $nodeDeletion);

        $realIpPool = $this->app->make(IpPoolService::class);
        $ipPool = Mockery::mock(IpPoolService::class);
        $ipPool->shouldReceive('releaseForInstance')->once()->andReturnUsing(function ($instance) use (&$calls, $realIpPool) {
            $calls[] = 'ip';
            $realIpPool->releaseForInstance($instance);
        });
        $this->app->instance(IpPoolService::class, $ipPool);

        // The provider records the VM deletion (order position 3).
        $providerManager = new class ($calls) extends InfrastructureProviderManager {
            public function __construct(private array &$calls)
            {
            }

            public function for($cluster): \Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface
            {
                return new RecordingFakeProvider($this->calls);
            }
        };
        $this->app->instance(InfrastructureProviderManager::class, $providerManager);

        $this->app->make(ProvisioningRollbackService::class)->handle($job->fresh());

        $job = $job->fresh();
        $this->assertSame(ProvisioningJob::STATUS_ROLLED_BACK, $job->status, 'Job error: ' . ($job->error ?? 'none') . ' | calls: ' . implode(',', $calls));

        // Reverse order: game server → Wings node → Proxmox VM → IP allocation.
        $this->assertSame(['server', 'node', 'vm', 'ip'], $calls);
        $this->assertSame('complete', $job->rollback_state);

        // The Pterodactyl records must really be gone.
        $this->assertNull(\Pterodactyl\Models\Server::query()->find($serverId), 'The game server must be deleted.');
        $this->assertNull(Node::query()->find($nodeId), 'The Wings node must be deleted.');
        $this->assertFalse(ComputeInstance::query()->where('id', $instance->id)->where('status', '!=', ComputeInstance::STATUS_TERMINATED)->exists(), 'The compute instance must be marked terminated.');
        $this->assertNotNull(ComputeInstance::query()->find($instance->id)?->terminated_at, 'The compute instance must record the termination date.');

        // The IP allocation must be back in the pool.
        $allocation = InfrastructureIpAllocation::query()->where('compute_instance_id', $instance->id)->exists();
        $this->assertFalse($allocation, 'The IP allocation must be detached from the instance.');

        $released = InfrastructureIpAllocation::query()
            ->where('status', InfrastructureIpAllocation::STATUS_AVAILABLE)
            ->where('address', $instance->game_ip)
            ->exists();
        $this->assertTrue($released, 'The public IP must be released back into the pool.');
    }

    public function test_failed_new_job_is_rolled_back_automatically_via_fail(): void
    {
        $user = User::query()->where('username', 'demo')->firstOrFail();
        $profile = \Pterodactyl\Models\ResourceProfile::query()->where('slug', 'minecraft-performance')->firstOrFail();

        // Simulate a failure AFTER the VM was created: node registration blows
        // up. The VM, its IP allocation and the compute instance exist at that
        // point; the game server does not.
        // Bind the mock BEFORE resolving ProvisioningService so the service
        // actually holds it.
        $nodeCreation = Mockery::mock(\Pterodactyl\Services\Nodes\NodeCreationService::class);
        $nodeCreation->shouldReceive('handle')->once()->andThrow(
            new \Pterodactyl\Exceptions\Infrastructure\InfrastructureException('Node registration simulated failure.')
        );
        $this->app->instance(\Pterodactyl\Services\Nodes\NodeCreationService::class, $nodeCreation);

        $service = $this->app->make(ProvisioningService::class);

        $job = $service->create([
            'user_id' => $user->id,
            'product' => $profile->slug,
            'location' => 'fra',
            'name' => 'Auto Rollback Test',
        ]);

        $status = $service->run($job->fresh());

        // The auto-rollback heuristic (first attempt, < 5 min old, VM created,
        // no installed server) must have cleaned up the job completely.
        $job = $job->fresh();
        $this->assertSame(ProvisioningJob::STATUS_ROLLED_BACK, $status, 'Job error: ' . ($job->error ?? 'none'));
        $this->assertSame(ProvisioningJob::STATUS_ROLLED_BACK, $job->status);
        $this->assertSame('complete', $job->rollback_state);

        $instanceId = $job->compute_instance_id;
        $vmid = $job->vmid;
        $this->assertNotNull($vmid, 'The VM was created before the failure.');
        $this->assertNull($job->server_id, 'No game server was ever created.');
        $this->assertSame(GameService::STATUS_FAILED, $job->service?->status, 'The game service is failed.');

        $this->assertTrue(
            ComputeInstance::query()->where('id', $instanceId)->where('status', ComputeInstance::STATUS_TERMINATED)->exists(),
            'The compute instance must be terminated.'
        );
        $this->assertFalse(
            InfrastructureIpAllocation::query()->where('compute_instance_id', $instanceId)->exists(),
            'The IP allocation must be released.'
        );
        $this->assertTrue(
            InfrastructureAuditLog::query()->where('operation', 'provisioning.rollback')->where('result', 'success')->exists(),
            'A successful rollback must be audited.'
        );
    }

    public function test_rollback_with_missing_vmid_does_not_delete_and_requests_manual_review(): void
    {
        $this->provisionFully();

        $job = $this->job->fresh();
        $serverId = $job->server_id;
        $nodeId = $job->wings_node_id;
        $instanceId = $job->compute_instance_id;

        // Simulate an ambiguous state: the job claims no VMID while a compute
        // instance (and all other resources) exist.
        $job->forceFill(['status' => ProvisioningJob::STATUS_FAILED, 'attempt_count' => 1, 'vmid' => null])->save();

        $this->app->make(ProvisioningRollbackService::class)->handle($job->fresh());

        // Nothing must be deleted — the rollback aborts before any phase.
        $this->assertNotNull(\Pterodactyl\Models\Server::query()->find($serverId), 'No resources may be deleted when ownership is ambiguous.');
        $this->assertNotNull(Node::query()->find($nodeId));
        $this->assertNotNull(ComputeInstance::query()->find($instanceId));
        $this->assertNotNull(InfrastructureIpAllocation::query()->where('compute_instance_id', $instanceId)->first(), 'The IP must stay allocated.');

        $job = $job->fresh();
        $this->assertSame(ProvisioningJob::STATUS_FAILED, $job->status);
        $this->assertStringContainsString('manual review required', $job->error);

        // The ambiguity must be auditable.
        $this->assertTrue(
            InfrastructureAuditLog::query()->where('operation', 'provisioning.rollback')->where('result', 'failure')->exists(),
            'The aborted rollback must leave a failure audit entry.'
        );
    }

    public function test_rollback_is_idempotent_for_already_rolled_back_jobs(): void
    {
        $this->provisionFully();

        $job = $this->job->fresh();
        $job->forceFill(['status' => ProvisioningJob::STATUS_ROLLED_BACK, 'rollback_state' => 'complete'])->save();

        $this->app->make(ProvisioningRollbackService::class)->handle($job->fresh());

        // Status untouched, no audit spam.
        $this->assertSame(ProvisioningJob::STATUS_ROLLED_BACK, $job->fresh()->status);
    }

    /**
     * Run a full demo provisioning and remember the resulting job.
     */
    protected function provisionFully(): string
    {
        $user = User::query()->where('username', 'demo')->firstOrFail();
        $profile = \Pterodactyl\Models\ResourceProfile::query()->where('slug', 'minecraft-performance')->firstOrFail();

        $service = $this->app->make(ProvisioningService::class);

        $this->job = $service->create([
            'user_id' => $user->id,
            'product' => $profile->slug,
            'location' => 'fra',
            'name' => 'Rollback Test Server',
        ]);

        return $service->run($this->job->fresh());
    }
}

/**
 * Fake provider that records the deleteInstance call while still exercising
 * the demo provider's in-memory VM registry.
 */
class RecordingFakeProvider extends \Pterodactyl\Services\Infrastructure\Fake\FakeInfrastructureProvider
{
    public function __construct(private array &$calls)
    {
        parent::__construct('recording');
    }

    public function deleteInstance(string $vmid, ?string $node = null): void
    {
        $this->calls[] = 'vm';

        parent::deleteInstance($vmid, $node);
    }
}
