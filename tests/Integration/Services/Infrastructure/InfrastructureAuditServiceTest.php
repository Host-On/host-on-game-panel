<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\InfrastructureCluster;
use Pterodactyl\Models\InfrastructureAuditLog;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Services\Infrastructure\InfrastructureAuditService;

/**
 * Tests the central infrastructure audit trail: entries are written with the
 * contextual identifiers, failures are recorded, and a broken audit insert
 * never breaks the calling operation (it is logged structurally instead).
 */
class InfrastructureAuditServiceTest extends IntegrationTestCase
{
    protected InfrastructureAuditService $service;

    public function setUp(): void
    {
        parent::setUp();
        $this->service = $this->app->make(InfrastructureAuditService::class);
    }

    /**
     * Audit log columns carry foreign keys — always write against REAL rows
     * so the happy-path insert cannot trip on FK violations.
     */
    protected function makeCluster(): InfrastructureCluster
    {
        return InfrastructureCluster::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Audit Test Cluster ' . Str::random(4),
            'type' => InfrastructureCluster::TYPE_FAKE,
        ]);
    }

    protected function makeInstance(): ComputeInstance
    {
        return ComputeInstance::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Audit Test VM ' . Str::random(4),
            'status' => ComputeInstance::STATUS_CREATING,
            'cpu' => 2,
            'memory' => 4096,
            'disk' => 40,
        ]);
    }

    public function testRecordWritesAnAuditEntryWithContext(): void
    {
        $cluster = $this->makeCluster();
        $instance = $this->makeInstance();

        $this->service->record('vm.create', [
            'cluster_id' => $cluster->id,
            'compute_instance_id' => $instance->id,
            'vmid' => '101',
            'target_type' => 'compute_instance',
            'target_id' => $instance->id,
        ], before: ['status' => 'old'], after: ['status' => 'new']);

        $entry = InfrastructureAuditLog::query()->where('compute_instance_id', $instance->id)->first();

        $this->assertNotNull($entry);
        $this->assertSame($cluster->id, $entry->cluster_id);
        $this->assertSame($instance->id, $entry->compute_instance_id);
        $this->assertSame('101', $entry->vmid);
        $this->assertSame('compute_instance', $entry->target_type);
        $this->assertSame((string) $instance->id, $entry->target_id);
        $this->assertSame(['status' => 'old'], $entry->before);
        $this->assertSame(['status' => 'new'], $entry->after);
        $this->assertSame('success', $entry->result);
    }

    public function testRecordAcceptsTheOptionalContextParameter(): void
    {
        $cluster = $this->makeCluster();

        // The context is only used for structured error logging; a valid
        // insert must succeed and not choke on extra context data.
        $this->service->record('cluster.sync', ['cluster_id' => $cluster->id], context: ['note' => 'manual sync']);

        $this->assertSame(1, InfrastructureAuditLog::query()->where('cluster_id', $cluster->id)->count());
    }

    public function testFailureRecordsAFailureResult(): void
    {
        $cluster = $this->makeCluster();

        $this->service->failure('provisioning.rollback', ['cluster_id' => $cluster->id], 'boom');

        $entry = InfrastructureAuditLog::query()->where('cluster_id', $cluster->id)->first();

        $this->assertNotNull($entry);
        $this->assertSame('failure', $entry->result);
        $this->assertSame('boom', $entry->error);
    }

    public function testRecordSwallowsInsertFailuresAndLogsStructurally(): void
    {
        Log::spy();

        $operation = 'vm.create.' . Str::random(6);

        // Force the audit insert to fail via an Eloquent event — proving that
        // auditing never breaks the operation it wraps.
        InfrastructureAuditLog::creating(function () {
            throw new \RuntimeException('audit storage down');
        });

        $this->service->record($operation, ['cluster_id' => 1, 'secret' => 'ignored'], context: ['step' => 'creating_vm']);

        $this->assertSame(0, InfrastructureAuditLog::query()->where('operation', $operation)->count());
        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($operation): bool {
            return str_contains($message, 'audit log entry could not be written')
                && $context['operation'] === $operation
                && $context['attribute_keys'] === ['cluster_id', 'secret']
                && $context['context'] === ['step' => 'creating_vm']
                && str_contains($context['exception'], 'audit storage down');
        });
    }
}
