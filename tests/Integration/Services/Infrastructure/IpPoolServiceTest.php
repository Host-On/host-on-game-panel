<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\InfrastructureIpPool;
use Pterodactyl\Models\InfrastructureIpAllocation;
use Pterodactyl\Services\Infrastructure\IpPoolService;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;

class IpPoolServiceTest extends IntegrationTestCase
{
    protected IpPoolService $service;

    public function setUp(): void
    {
        parent::setUp();
        $this->service = $this->app->make(IpPoolService::class);
    }

    private function makePool(array $attributes = []): InfrastructureIpPool
    {
        return InfrastructureIpPool::query()->create(array_merge([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Test Pool',
            'network' => '203.0.113.0/24',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'allocation_start' => '203.0.113.10',
            'allocation_end' => '203.0.113.12',
            'enabled' => true,
        ], $attributes));
    }

    private function makeInstance(): ComputeInstance
    {
        return ComputeInstance::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Test VM',
            'status' => ComputeInstance::STATUS_CREATING,
            'cpu' => 2,
            'memory' => 4096,
            'disk' => 40,
        ]);
    }

    public function testSyncGeneratesAddressesInRange(): void
    {
        $pool = $this->makePool();

        $created = $this->service->sync($pool);

        $this->assertSame(3, $created);
        $this->assertSame(3, InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->count());
        $this->assertSame(
            ['203.0.113.10', '203.0.113.11', '203.0.113.12'],
            InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->pluck('address')->sort()->values()->all()
        );
    }

    public function testSyncIsIdempotent(): void
    {
        $pool = $this->makePool();

        $this->service->sync($pool);
        $created = $this->service->sync($pool);

        $this->assertSame(0, $created);
        $this->assertSame(3, InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->count());
    }

    public function testAllocateAssignsFirstAvailableAddress(): void
    {
        $pool = $this->makePool();
        $this->service->sync($pool);

        $allocation = $this->service->allocate($pool);

        $this->assertSame('203.0.113.10', $allocation->address);
        $this->assertSame(InfrastructureIpAllocation::STATUS_ALLOCATED, $allocation->status);
    }

    public function testAllocateLinksAddressToInstance(): void
    {
        $pool = $this->makePool();
        $this->service->sync($pool);
        $instance = $this->makeInstance();

        $allocation = $this->service->allocate($pool, $instance);

        $this->assertSame($instance->id, $allocation->compute_instance_id);
    }

    public function testAllocateThrowsWhenNoAddressesAvailable(): void
    {
        $pool = $this->makePool(['allocation_start' => '203.0.113.10', 'allocation_end' => '203.0.113.10']);
        $this->service->sync($pool);

        $this->service->allocate($pool);

        $this->expectException(InfrastructureException::class);
        $this->service->allocate($pool);
    }

    public function testReleaseForInstanceReturnsAddressToPool(): void
    {
        $pool = $this->makePool();
        $this->service->sync($pool);
        $instance = $this->makeInstance();

        $allocation = $this->service->allocate($pool, $instance);
        $this->assertSame(InfrastructureIpAllocation::STATUS_ALLOCATED, $allocation->status);

        $this->service->releaseForInstance($instance);

        $allocation = $allocation->fresh();
        $this->assertSame(InfrastructureIpAllocation::STATUS_AVAILABLE, $allocation->status);
        $this->assertNull($allocation->compute_instance_id);
    }

    public function testAllocateIsNestedTransactionSafe(): void
    {
        // allocate() wraps itself in DB::transaction(); calling it inside an
        // outer transaction must still work (savepoints) and keep the row
        // locked semantics intact.
        $pool = $this->makePool();
        $this->service->sync($pool);

        $allocation = DB::transaction(function () use ($pool) {
            return $this->service->allocate($pool);
        });

        $this->assertSame(InfrastructureIpAllocation::STATUS_ALLOCATED, $allocation->fresh()->status);
    }

    public function testAllocateParticipatesInAnOuterTransactionRollback(): void
    {
        // Proof that allocate() really runs INSIDE the surrounding
        // transaction: when the outer transaction aborts, the allocation is
        // rolled back and the address returns to the pool.
        $pool = $this->makePool();
        $this->service->sync($pool);

        try {
            DB::transaction(function () use ($pool) {
                $this->service->allocate($pool);

                throw new \RuntimeException('outer abort');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $allocation = InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->first();
        $this->assertSame(InfrastructureIpAllocation::STATUS_AVAILABLE, $allocation->status);
        $this->assertNull($allocation->compute_instance_id);
    }

    public function testAllocateThrowsCleanlyInsideATransactionWhenPoolIsEmpty(): void
    {
        // Two parallel workers must never get the same address: allocate()
        // relies on lockForUpdate() inside its own transaction, and an empty
        // pool fails closed even when already wrapped by an outer transaction.
        $pool = $this->makePool();

        $this->expectException(InfrastructureException::class);

        DB::transaction(function () use ($pool) {
            $this->service->allocate($pool);
        });
    }

    public function testNetmaskAndPrefixFromCidr(): void
    {
        $this->assertSame(24, $this->service->prefixFromCidr('203.0.113.0/24'));
        $this->assertSame('255.255.255.0', $this->service->netmaskFromCidr('203.0.113.0/24'));
    }
}
