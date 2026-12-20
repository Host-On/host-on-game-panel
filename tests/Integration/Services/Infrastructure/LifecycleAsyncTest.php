<?php

namespace Pterodactyl\Tests\Integration\Services\Infrastructure;

use Illuminate\Support\Str;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\InfrastructureHost;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Jobs\ProcessLifecycleAction;
use Pterodactyl\Models\InfrastructureIpPool;
use Pterodactyl\Models\InfrastructureCluster;
use Pterodactyl\Models\InfrastructureAuditLog;
use Pterodactyl\Models\InfrastructureTemplate;
use Pterodactyl\Models\InfrastructureIpAllocation;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Services\Infrastructure\InfrastructureProviderManager;
use Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;
use Pterodactyl\Services\Infrastructure\Provisioning\ServiceLifecycleService;

/**
 * Verifies that ProcessLifecycleAction executes suspend / terminate /
 * resize through the ServiceLifecycleService and translates failures into
 * a visible state ("failed" status + audit entry).
 *
 * The fixture is fully self-contained (own location, cluster, host, pool,
 * profile, user): the Client-API suite force-deletes users/locations after
 * each of its tests, so the demo seed data cannot be relied upon when suites
 * are executed in one PHPUnit process.
 */
class LifecycleAsyncTest extends IntegrationTestCase
{
    protected ProvisioningService $provisioning;

    public function setUp(): void
    {
        parent::setUp();
        $this->provisioning = $this->app->make(ProvisioningService::class);
    }

    /**
     * Provision a real dedicated-VM game service through the (fake) provider
     * using a self-contained fixture, so the service has a server, compute
     * instance and node.
     */
    private function provisionService(string $name = 'Lifecycle Test Service'): GameService
    {
        $user = User::factory()->create();

        $location = Location::factory()->create([
            'short' => 'lct' . Str::random(3),
            'long' => 'Lifecycle Test ' . Str::random(6),
        ]);

        $cluster = InfrastructureCluster::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Cluster ' . Str::random(6),
            'type' => InfrastructureCluster::TYPE_FAKE,
            'location_id' => $location->id,
            'enabled' => true,
            'maintenance_mode' => false,
        ]);

        $template = InfrastructureTemplate::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Template ' . Str::random(6),
            'cluster_id' => $cluster->id,
            'template_vmid' => 9100,
            'storage' => 'local-zfs',
            'bridge' => 'vmbr0',
            'enabled' => true,
        ]);

        InfrastructureHost::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'location_id' => $location->id,
            'name' => 'lifecycle-pve' . Str::random(4),
            'external_id' => 'lifecycle-pve' . Str::random(4),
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
            'name' => 'Lifecycle Pool ' . Str::random(6),
            'network' => '10.61.' . random_int(10, 250) . '.0/24',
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
                'address' => sprintf('10.61.%d.%d', $pool->id % 250, $suffix),
                'status' => InfrastructureIpAllocation::STATUS_AVAILABLE,
            ]);
        }

        // Eggs survive the Client-API wipe and are seeded by the bootstrap —
        // reuse the canonical Pterodactyl egg for the game server mapping.
        $egg = Egg::query()
            ->where('author', 'support@pterodactyl.io')
            ->where('name', 'Bungeecord')
            ->firstOrFail();

        $profile = ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Profile ' . Str::random(6),
            'slug' => 'lifecycle-test-' . Str::random(8),
            'egg_id' => $egg->id,
            'nest_id' => $egg->nest_id,
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 80,
            'game_cpu' => 4,
            'game_memory' => 7168,
            'game_disk' => 70000,
            'system_reserve' => 1024,
            'infrastructure_type' => ResourceProfile::INFRA_DEDICATED_VM,
            'template_id' => $template->id,
            'location_id' => $location->id,
            'enabled' => true,
        ]);

        $job = $this->provisioning->create([
            'user_id' => $user->id,
            'product' => $profile->slug,
            'location' => $location->short,
            'name' => $name,
        ]);

        $status = $this->provisioning->run($job->fresh());
        $this->assertSame('completed', $status, 'Provisioning of the test service must succeed.');

        return $job->fresh()->service;
    }

    private function runJob(GameService $service, string $action, array $payload = []): void
    {
        $job = new ProcessLifecycleAction($service->id, $action, $payload);

        $job->handle(
            $this->app->make(ServiceLifecycleService::class),
            $this->app->make(\Pterodactyl\Services\Infrastructure\InfrastructureAuditService::class),
        );
    }

    public function testJobExecutesSuspendAndUpdatesAllStatuses(): void
    {
        $service = $this->provisionService();
        $this->assertSame(GameService::STATUS_ACTIVE, $service->status);

        $this->runJob($service, ProcessLifecycleAction::ACTION_SUSPEND);

        $service = $service->fresh();
        $this->assertSame(GameService::STATUS_SUSPENDED, $service->status);
        $this->assertNotNull($service->server, 'The test service must have a game server.');
        $this->assertSame(Server::STATUS_SUSPENDED, $service->server->status);
        $this->assertSame(ComputeInstance::STATUS_SUSPENDED, $service->computeInstance->status);

        $this->assertNotNull(
            InfrastructureAuditLog::query()
                ->where('operation', 'service.suspend')
                ->where('result', 'success')
                ->where('target_id', (string) $service->id)
                ->first(),
            'A suspend audit entry must be recorded.'
        );
    }

    public function testJobExecutesTerminateAndRemovesAllResources(): void
    {
        $service = $this->provisionService();

        $nodeId = $service->computeInstance->wings_node_id;
        $this->assertNotNull($nodeId, 'The test service must have a registered Wings node.');

        $this->runJob($service, ProcessLifecycleAction::ACTION_TERMINATE);

        $service = $service->fresh();
        $this->assertSame(GameService::STATUS_TERMINATED, $service->status);
        $this->assertNull($service->server, 'The game server must be deleted.');
        $this->assertSame(ComputeInstance::STATUS_TERMINATED, $service->computeInstance->status);
        $this->assertNull(Node::query()->find($nodeId), 'The dedicated Wings node must be cleaned up.');

        $this->assertNotNull(
            InfrastructureAuditLog::query()
                ->where('operation', 'service.terminate')
                ->where('result', 'success')
                ->where('target_id', (string) $service->id)
                ->first()
        );
    }

    public function testJobExecutesResizeViaBuildModificationService(): void
    {
        $service = $this->provisionService();
        $reserve = $service->profile?->system_reserve ?? 0;

        // Einheiten: VM-Disk in GB, Game-Server-Disk-Limit in MB.
        $newDiskGb = $service->computeInstance->disk + 20;
        $expectedServerDisk = $service->server->disk + 20 * 1024;

        $this->runJob($service, ProcessLifecycleAction::ACTION_RESIZE, [
            'cpu' => 4,
            'memory' => 8192,
            'disk' => $newDiskGb,
        ]);

        $service = $service->fresh();
        $this->assertSame(GameService::STATUS_ACTIVE, $service->status);
        $this->assertSame(4, $service->computeInstance->cpu);
        $this->assertSame(8192, $service->computeInstance->memory);
        $this->assertSame($newDiskGb, $service->computeInstance->disk);
        $this->assertSame(4, $service->server->cpu, 'Server limits must be applied via the BuildModificationService.');
        $this->assertSame(max(0, 8192 - $reserve), $service->server->memory);
        $this->assertSame($expectedServerDisk, $service->server->disk, 'The server disk limit must scale in MB while keeping the disk reserve.');

        $this->assertNotNull(
            InfrastructureAuditLog::query()
                ->where('operation', 'service.resize')
                ->where('result', 'success')
                ->where('target_id', (string) $service->id)
                ->first()
        );
    }

    public function testResizeRejectsDiskShrinkAsValidationError(): void
    {
        $service = $this->provisionService();
        $currentDisk = $service->computeInstance->disk;
        $currentServerDisk = $service->server->disk;

        try {
            $this->runJob($service, ProcessLifecycleAction::ACTION_RESIZE, [
                'cpu' => 2,
                'memory' => 4096,
                'disk' => max(1, $currentDisk - 10),
            ]);
            $this->fail('Expected ValidationException for disk shrinking was not thrown.');
        } catch (\Illuminate\Validation\ValidationException) {
            // Expected.
        }

        // Nothing must have been changed on the resources.
        $service = $service->fresh();
        $this->assertSame($currentDisk, $service->computeInstance->disk);
        $this->assertSame($currentServerDisk, $service->server->disk);

        // Job semantics: any failure (including validation) marks the service
        // as failed so the Billing-API sees a terminal state. The normal API
        // path rejects shrinking earlier with 422 (see ServiceControllerAsyncTest).
        $this->assertSame(GameService::STATUS_FAILED, $service->status);
    }

    public function testJobMarksServiceFailedAndAuditsOnProviderFailure(): void
    {
        $service = $this->provisionService();

        // Replace the provider manager with a mock whose provider always
        // fails, simulating an unreachable Proxmox. The binding must happen
        // BEFORE the lifecycle service is resolved (done inside runJob).
        $provider = $this->createMock(InfrastructureProviderInterface::class);
        $provider->method('stopInstance')
            ->willThrowException(new InfrastructureException('Proxmox is unreachable.'));

        $manager = $this->createMock(InfrastructureProviderManager::class);
        $manager->method('for')->willReturn($provider);
        $this->app->instance(InfrastructureProviderManager::class, $manager);

        try {
            $this->runJob($service, ProcessLifecycleAction::ACTION_SUSPEND);
            $this->fail('Expected InfrastructureException was not thrown.');
        } catch (InfrastructureException $exception) {
            $this->assertSame('Proxmox is unreachable.', $exception->getMessage());
        }

        $service = $service->fresh();
        $this->assertSame(GameService::STATUS_FAILED, $service->status);
        // The rollback-Update in suspend() must not leave the VM suspended.
        $this->assertSame(ComputeInstance::STATUS_RUNNING, $service->computeInstance->status);

        $this->assertNotNull(
            InfrastructureAuditLog::query()
                ->where('operation', 'service.suspend')
                ->where('result', 'failure')
                ->where('target_id', (string) $service->id)
                ->first(),
            'A failure audit entry must be recorded.'
        );
    }

    public function testJobMarksServiceFailedWhenNodeCleanupFails(): void
    {
        $service = $this->provisionService();

        // Simulate a node that cannot be deleted (e.g. other servers still
        // attached): the VM/server cleanup must still succeed, the node
        // failure is handled INSIDE terminate (logged + audited, no rethrow)
        // and the service must be flagged for manual review instead of
        // silently ending up "terminated".
        $nodeDeletion = $this->createMock(\Pterodactyl\Services\Nodes\NodeDeletionService::class);
        $nodeDeletion->method('handle')
            ->willThrowException(new \Pterodactyl\Exceptions\Service\HasActiveServersException('node has active servers'));
        $this->app->instance(\Pterodactyl\Services\Nodes\NodeDeletionService::class, $nodeDeletion);

        $this->runJob($service, ProcessLifecycleAction::ACTION_TERMINATE);

        $service = $service->fresh();
        $this->assertSame(GameService::STATUS_FAILED, $service->status, 'A node cleanup failure must flag the service for manual review.');
        $this->assertSame(ComputeInstance::STATUS_TERMINATED, $service->computeInstance->status, 'The VM itself must still be terminated.');

        $failure = InfrastructureAuditLog::query()
            ->where('operation', 'service.terminate')
            ->where('result', 'failure')
            ->where('target_id', (string) $service->id)
            ->first();
        $this->assertNotNull($failure, 'A failure audit entry must be recorded.');
        $this->assertStringContainsString('node has active servers', (string) $failure->error);
    }

    public function testJobIgnoresUnknownServicesAndTerminatedServices(): void
    {
        // Non-existent service ID: must be a silent no-op.
        $job = new ProcessLifecycleAction(999999999, ProcessLifecycleAction::ACTION_SUSPEND);
        $job->handle(
            $this->app->make(ServiceLifecycleService::class),
            $this->app->make(\Pterodactyl\Services\Infrastructure\InfrastructureAuditService::class),
        );

        $this->assertTrue(true, 'Unknown service IDs must not throw.');

        // Terminated service: must not be processed again.
        $service = $this->provisionService();
        $service->update(['status' => GameService::STATUS_TERMINATED]);

        $provider = $this->createMock(InfrastructureProviderInterface::class);
        $provider->expects($this->never())->method('stopInstance');

        $manager = $this->createMock(InfrastructureProviderManager::class);
        $manager->method('for')->willReturn($provider);
        $this->app->instance(InfrastructureProviderManager::class, $manager);

        $this->runJob($service, ProcessLifecycleAction::ACTION_SUSPEND);

        $this->assertSame(GameService::STATUS_TERMINATED, $service->fresh()->status);
    }

    public function testJobThrowsForUnknownAction(): void
    {
        $service = $this->provisionService();

        try {
            $this->runJob($service, 'explode');
            $this->fail('Expected InvalidArgumentException for unknown action was not thrown.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('explode', $exception->getMessage());
        }

        $this->assertSame(GameService::STATUS_FAILED, $service->fresh()->status);
    }

    /*
    |--------------------------------------------------------------------------
    | Shared-Game / Game-Cloud Lifecycle (Shared-Guard)
    |--------------------------------------------------------------------------
    |
    | Ein "Shared"-Game läuft auf der Cloud-VM des Kunden — terminate/suspend
    | dürfen dort nur den Game-Server treffen, niemals die gesamte VM.
    |
    */

    /**
     * Provisioniert eine echte Game Cloud (VM + Wings-Node, kein Game-Server)
     * über den Fake-Provider als selbst-enthaltene Fixture.
     */
    private function provisionCloud(string $name = 'Lifecycle Cloud', int $memory = 8192): GameService
    {
        $fixture = $this->createCloudFixture($memory);

        $job = $this->provisioning->create([
            'user_id' => $fixture['user']->id,
            'product' => $fixture['profile']->slug,
            'location' => $fixture['location']->short,
            'name' => $name,
        ]);

        $status = $this->provisioning->run($job->fresh());
        $this->assertSame('completed', $status, 'Provisioning of the game cloud must succeed.');

        return $job->fresh()->service;
    }

    /**
     * Installiert ein Shared-Game auf die einzige Game Cloud des Kunden
     * (resolveSharedCloud-Fallback: neueste laufende Cloud des Users).
     */
    private function provisionSharedGame(int $userId, int $gameMemory, string $name = 'Shared Game'): GameService
    {
        // Eggs überleben den Client-API-Wipe und sind vom Bootstrap gesseedt.
        $egg = Egg::query()
            ->where('author', 'support@pterodactyl.io')
            ->where('name', 'Bungeecord')
            ->firstOrFail();

        $profile = ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Shared ' . Str::random(6),
            'slug' => 'lifecycle-shared-' . Str::random(8),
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
        $this->assertSame('completed', $status, 'Provisioning of the shared game must succeed.');

        return $job->fresh()->service;
    }

    /**
     * Selbst-enthaltene Cloud-Fixture: eigene Location, Fake-Cluster, Host,
     * IP-Pool und ein Cloud-Profil mit dem gegebenen VM-RAM.
     */
    private function createCloudFixture(int $memory): array
    {
        $user = User::factory()->create();

        $location = Location::factory()->create([
            'short' => 'cld' . Str::random(3),
            'long' => 'Lifecycle Cloud ' . Str::random(6),
        ]);

        $cluster = InfrastructureCluster::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Cloud Cluster ' . Str::random(6),
            'type' => InfrastructureCluster::TYPE_FAKE,
            'location_id' => $location->id,
            'enabled' => true,
            'maintenance_mode' => false,
        ]);

        $template = InfrastructureTemplate::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Cloud Template ' . Str::random(6),
            'cluster_id' => $cluster->id,
            'template_vmid' => 9200,
            'storage' => 'local-zfs',
            'bridge' => 'vmbr0',
            'enabled' => true,
        ]);

        InfrastructureHost::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'location_id' => $location->id,
            'name' => 'lifecycle-cloud-pve' . Str::random(4),
            'external_id' => 'lifecycle-cloud-pve' . Str::random(4),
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
            'name' => 'Lifecycle Cloud Pool ' . Str::random(6),
            'network' => '10.62.' . random_int(10, 250) . '.0/24',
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
                'address' => sprintf('10.62.%d.%d', $pool->id % 250, $suffix),
                'status' => InfrastructureIpAllocation::STATUS_AVAILABLE,
            ]);
        }

        // Cloud-Profil: VM-Ressourcen zählen, game_* bleibt ungenutzt (keine
        // Game-Server werden auf dem Cloud-Profil selbst erzeugt).
        $profile = ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Lifecycle Cloud Profile ' . Str::random(6),
            'slug' => 'lifecycle-cloud-' . Str::random(8),
            'cpu' => 4,
            'memory' => $memory,
            'disk' => 80,
            'game_cpu' => 0,
            'game_memory' => 0,
            'game_disk' => 0,
            'system_reserve' => 1024,
            'infrastructure_type' => ResourceProfile::INFRA_CLOUD,
            'template_id' => $template->id,
            'location_id' => $location->id,
            'enabled' => true,
        ]);

        return ['user' => $user, 'location' => $location, 'profile' => $profile];
    }

    public function testTerminateSharedGameOnlyRemovesTheGameServer(): void
    {
        $cloud = $this->provisionCloud('Shared Guard Cloud');
        $instanceId = $cloud->compute_instance_id;
        $this->assertNotNull($instanceId, 'Die Cloud muss eine Compute-Instanz haben.');

        $gameA = $this->provisionSharedGame($cloud->user_id, 3072, 'Shared Game A');
        $gameB = $this->provisionSharedGame($cloud->user_id, 3072, 'Shared Game B');

        $this->assertSame($instanceId, $gameA->compute_instance_id, 'Das Shared-Game muss auf der Cloud-VM laufen.');

        $vmid = $gameA->computeInstance->vmid;
        $nodeId = $gameA->computeInstance->wings_node_id;
        $gameIp = $gameA->computeInstance->game_ip;

        $this->runJob($gameA, ProcessLifecycleAction::ACTION_TERMINATE);

        // Das Shared-Game selbst ist vollständig entfernt...
        $gameA = $gameA->fresh();
        $this->assertSame(GameService::STATUS_TERMINATED, $gameA->status);
        $this->assertNull($gameA->server, 'Der Pterodactyl-Game-Server muss gelöscht sein.');

        // ...aber die Cloud-VM des Kunden bleibt UNBERÜHRT.
        $instance = ComputeInstance::query()->find($instanceId);
        $this->assertNotNull($instance, 'Die Cloud-VM darf nicht gelöscht werden.');
        $this->assertSame(ComputeInstance::STATUS_RUNNING, $instance->status, 'Die Cloud-VM läuft weiter.');
        $this->assertSame($vmid, $instance->vmid, 'Die VMID der Cloud darf sich nicht ändern.');
        $this->assertSame($gameIp, $instance->game_ip, 'Die öffentliche IP bleibt der Cloud erhalten.');
        $this->assertNotNull(Node::query()->find($nodeId), 'Der Wings-Node der Cloud bleibt bestehen.');

        // Das zweite Shared-Game läuft unangetastet weiter.
        $gameB = $gameB->fresh();
        $this->assertSame(GameService::STATUS_ACTIVE, $gameB->status);
        $this->assertNotNull($gameB->server, 'Das zweite Game darf nicht berührt werden.');

        // Audit mit Shared-Kontext.
        $audit = InfrastructureAuditLog::query()
            ->where('operation', 'service.terminate')
            ->where('result', 'success')
            ->where('target_id', (string) $gameA->id)
            ->first();
        $this->assertNotNull($audit, 'Ein Terminate-Audit-Eintrag muss existieren.');
        $this->assertTrue($audit->after['shared'] ?? false, 'Der Audit-Eintrag muss den Shared-Kontext tragen.');
    }

    public function testTerminateCloudWithInstalledGamesIsRejected(): void
    {
        $cloud = $this->provisionCloud('Guarded Cloud');
        $game = $this->provisionSharedGame($cloud->user_id, 3072, 'Shared Game');

        $instanceId = $cloud->compute_instance_id;
        $vmid = $cloud->computeInstance->vmid;
        $nodeId = $cloud->computeInstance->wings_node_id;
        $serverId = $game->server_id;
        $this->assertNotNull($serverId);

        try {
            $this->runJob($cloud, ProcessLifecycleAction::ACTION_TERMINATE);
            $this->fail('Expected DisplayException for a cloud with installed games was not thrown.');
        } catch (DisplayException $exception) {
            $this->assertStringContainsString('still has games installed', $exception->getMessage());
        }

        // NICHTS gelöscht: VM läuft, Node existiert, Game-Server existiert.
        $instance = ComputeInstance::query()->find($instanceId);
        $this->assertNotNull($instance, 'Die Cloud-VM darf nicht gelöscht werden.');
        $this->assertSame(ComputeInstance::STATUS_RUNNING, $instance->status);
        $this->assertSame($vmid, $instance->vmid);
        $this->assertNotNull(Node::query()->find($nodeId), 'Der Wings-Node darf nicht gelöscht werden.');
        $this->assertNotNull(Server::query()->find($serverId), 'Der Game-Server darf nicht gelöscht werden.');

        // Job-Semantik: der Fehler markiert den Service als "failed" — aber
        // das installierte Spiel bleibt aktiv und unberührt.
        $this->assertSame(GameService::STATUS_FAILED, $cloud->fresh()->status);
        $this->assertSame(GameService::STATUS_ACTIVE, $game->fresh()->status);
    }

    public function testTerminateCloudWithoutGamesRemovesAllResources(): void
    {
        $cloud = $this->provisionCloud('Empty Cloud');

        $instanceId = $cloud->compute_instance_id;
        $nodeId = $cloud->computeInstance->wings_node_id;
        $this->assertNotNull($nodeId);

        $allocation = InfrastructureIpAllocation::query()
            ->where('compute_instance_id', $instanceId)
            ->first();
        $this->assertNotNull($allocation, 'Die Cloud muss eine öffentliche IP haben.');

        $this->runJob($cloud, ProcessLifecycleAction::ACTION_TERMINATE);

        $cloud = $cloud->fresh();
        $this->assertSame(GameService::STATUS_TERMINATED, $cloud->status);

        // Bestehendes Verhalten: VM terminiert, Node aufgeräumt, IP zurück
        // in den Pool.
        $instance = ComputeInstance::query()->find($instanceId);
        $this->assertSame(ComputeInstance::STATUS_TERMINATED, $instance->status);
        $this->assertNull(Node::query()->find($nodeId), 'Der Wings-Node der Cloud muss aufgeräumt werden.');

        $allocation = $allocation->fresh();
        $this->assertSame(InfrastructureIpAllocation::STATUS_AVAILABLE, $allocation->status, 'Die IP muss wieder im Pool verfügbar sein.');
        $this->assertNull($allocation->compute_instance_id);
    }

    public function testSuspendSharedGameKeepsTheCloudRunning(): void
    {
        $cloud = $this->provisionCloud('Suspend Cloud');
        $game = $this->provisionSharedGame($cloud->user_id, 3072, 'Shared Game');
        $instanceId = $cloud->compute_instance_id;
        $this->assertNotNull($game->server_id);

        $this->runJob($game, ProcessLifecycleAction::ACTION_SUSPEND);

        $game = $game->fresh();
        $this->assertSame(GameService::STATUS_SUSPENDED, $game->status);
        $this->assertSame(
            Server::STATUS_SUSPENDED,
            $game->server->status,
            'Nur der Pterodactyl-Game-Server wird suspended.'
        );

        // Die Cloud-VM läuft weiter — Suspension darf die VM nicht stoppen.
        $instance = ComputeInstance::query()->find($instanceId);
        $this->assertNotNull($instance);
        $this->assertSame(
            ComputeInstance::STATUS_RUNNING,
            $instance->status,
            'Die Cloud-VM darf bei einem Shared-Game nicht gestoppt werden.'
        );

        $this->assertNotNull(
            InfrastructureAuditLog::query()
                ->where('operation', 'service.suspend')
                ->where('result', 'success')
                ->where('target_id', (string) $game->id)
                ->first()
        );
    }
}
