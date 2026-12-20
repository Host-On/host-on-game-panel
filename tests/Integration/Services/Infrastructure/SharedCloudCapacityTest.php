<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Illuminate\Support\Str;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\InfrastructureHost;
use Pterodactyl\Models\InfrastructureIpPool;
use Pterodactyl\Models\InfrastructureCluster;
use Pterodactyl\Models\InfrastructureTemplate;
use Pterodactyl\Models\InfrastructureIpAllocation;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;

/**
 * Verifies the capacity guard for shared games: a game cloud only accepts
 * games whose game_memory still fits into the VM's RAM alongside the already
 * installed games. Overbooking fails with a clear "capacity" error.
 *
 * The fixture is fully self-contained (own location, fake cluster, host, pool,
 * profiles) — the same Fake-Provider approach as GameCloudProvisioningTest,
 * but without relying on the demo seed profiles.
 */
class SharedCloudCapacityTest extends IntegrationTestCase
{
    protected ProvisioningService $provisioning;

    public function setUp(): void
    {
        parent::setUp();
        $this->provisioning = $this->app->make(ProvisioningService::class);
    }

    /**
     * Erstellt User, Location, Fake-Cluster (Fake-Provider), Host, IP-Pool und
     * ein Cloud-Profil mit dem gegebenen VM-RAM.
     */
    private function createCloudFixture(int $memory): array
    {
        $user = User::factory()->create();

        $location = Location::factory()->create([
            'short' => 'cap' . Str::random(3),
            'long' => 'Capacity Test ' . Str::random(6),
        ]);

        $cluster = InfrastructureCluster::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Capacity Cluster ' . Str::random(6),
            'type' => InfrastructureCluster::TYPE_FAKE,
            'location_id' => $location->id,
            'enabled' => true,
            'maintenance_mode' => false,
        ]);

        $template = InfrastructureTemplate::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Capacity Template ' . Str::random(6),
            'cluster_id' => $cluster->id,
            'template_vmid' => 9300,
            'storage' => 'local-zfs',
            'bridge' => 'vmbr0',
            'enabled' => true,
        ]);

        InfrastructureHost::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'location_id' => $location->id,
            'name' => 'capacity-pve' . Str::random(4),
            'external_id' => 'capacity-pve' . Str::random(4),
            'status' => 'online',
            'enabled' => true,
            'maintenance_mode' => false,
            'placement_weight' => 100,
            'cpu_cores' => 32,
            'max_memory' => 131072,
            'max_disk' => 2048,
        ]);

        $pool = InfrastructureIpPool::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Capacity Pool ' . Str::random(6),
            'network' => '10.63.' . random_int(10, 250) . '.0/24',
            'gateway' => null,
            'bridge' => 'vmbr0',
            'dns' => '1.1.1.1',
            'location_id' => $location->id,
            'enabled' => true,
        ]);

        foreach ([10, 11, 12] as $suffix) {
            InfrastructureIpAllocation::query()->create([
                'uuid' => Str::uuid()->toString(),
                'ip_pool_id' => $pool->id,
                'address' => sprintf('10.63.%d.%d', $pool->id % 250, $suffix),
                'status' => InfrastructureIpAllocation::STATUS_AVAILABLE,
            ]);
        }

        $profile = ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Capacity Cloud Profile ' . Str::random(6),
            'slug' => 'capacity-cloud-' . Str::random(8),
            'cpu' => 2,
            'memory' => $memory,
            'disk' => 40,
            'game_cpu' => 0,
            'game_memory' => 0,
            'game_disk' => 0,
            'system_reserve' => 0,
            'infrastructure_type' => ResourceProfile::INFRA_CLOUD,
            'template_id' => $template->id,
            'location_id' => $location->id,
            'enabled' => true,
        ]);

        return ['user' => $user, 'location' => $location, 'profile' => $profile];
    }

    /**
     * Provisioniert die Game Cloud (VM + Wings-Node) für den Fixture-Kunden.
     */
    private function provisionCloud(array $fixture): GameService
    {
        $job = $this->provisioning->create([
            'user_id' => $fixture['user']->id,
            'product' => $fixture['profile']->slug,
            'location' => $fixture['location']->short,
            'name' => 'Capacity Test Cloud',
        ]);

        $status = $this->provisioning->run($job->fresh());
        $this->assertSame('completed', $status, 'Provisioning of the game cloud must succeed.');

        return $job->fresh()->service;
    }

    /**
     * Bestellt ein Shared-Game mit dem gegebenen game_memory auf die einzige
     * Cloud des Kunden. Liefert [status, job].
     */
    private function orderSharedGame(int $userId, int $gameMemory, string $name): array
    {
        $egg = Egg::query()
            ->where('author', 'support@pterodactyl.io')
            ->where('name', 'Bungeecord')
            ->firstOrFail();

        $profile = ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Capacity Shared ' . Str::random(6),
            'slug' => 'capacity-shared-' . Str::random(8),
            'egg_id' => $egg->id,
            'nest_id' => $egg->nest_id,
            'cpu' => 2,
            'memory' => $gameMemory,
            'disk' => 40,
            'game_cpu' => 2,
            'game_memory' => $gameMemory,
            'game_disk' => 30000,
            'system_reserve' => 0,
            'infrastructure_type' => ResourceProfile::INFRA_SHARED,
            'enabled' => true,
        ]);

        $job = $this->provisioning->create([
            'user_id' => $userId,
            'product' => $profile->slug,
            'name' => $name,
        ]);

        $status = $this->provisioning->run($job->fresh());

        return [$status, $job->fresh()];
    }

    public function testSharedGameFitsIntoCloudCapacity(): void
    {
        $fixture = $this->createCloudFixture(4096);
        $cloud = $this->provisionCloud($fixture);

        [$status, $job] = $this->orderSharedGame($fixture['user']->id, 3072, 'Fitting Game');

        $this->assertSame('completed', $status);
        $this->assertNotNull($job->server_id, 'Das passende Shared-Game muss einen Game-Server erhalten.');
        $this->assertSame(GameService::STATUS_ACTIVE, $job->service->status);
        $this->assertSame(
            ComputeInstance::STATUS_RUNNING,
            $cloud->computeInstance->status,
            'Die Cloud-VM bleibt unverändert.'
        );
    }

    public function testSharedGameExceedingCloudCapacityFailsWithCapacityError(): void
    {
        $fixture = $this->createCloudFixture(4096);
        $cloud = $this->provisionCloud($fixture);

        // Erstes Game passt (3072 MB von 4096 MB).
        [$status, $firstJob] = $this->orderSharedGame($fixture['user']->id, 3072, 'Fitting Game');
        $this->assertSame('completed', $status);

        // Zweites Game (2048 MB) überbucht die Cloud: 3072 + 2048 > 4096.
        [$status, $secondJob] = $this->orderSharedGame($fixture['user']->id, 2048, 'Oversized Game');

        $this->assertSame('failed', $status);
        $this->assertStringContainsString(
            'capacity',
            strtolower((string) $secondJob->error),
            'Der Fehler muss die Kapazität nennen.'
        );
        $this->assertNull($secondJob->server_id, 'Das überbuchende Game darf keinen Game-Server erhalten.');
        $this->assertSame(GameService::STATUS_FAILED, $secondJob->service->status);

        // Die Cloud und das erste Game bleiben unangetastet.
        $this->assertSame(
            ComputeInstance::STATUS_RUNNING,
            $cloud->fresh()->computeInstance->status
        );
        $this->assertSame(GameService::STATUS_ACTIVE, $firstJob->service->status);
        $this->assertNotNull($firstJob->fresh()->server_id);
    }
}
