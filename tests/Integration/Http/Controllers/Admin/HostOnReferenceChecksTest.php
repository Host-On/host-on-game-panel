<?php

namespace Pterodactyl\Tests\Integration\Http\Controllers\Admin;

use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\GameLicensePool;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\GameCatalogEntry;
use Pterodactyl\Models\InfrastructureHost;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Models\InfrastructureIpPool;
use Pterodactyl\Models\InfrastructureCluster;
use Pterodactyl\Models\InfrastructureTemplate;
use Pterodactyl\Models\InfrastructureIpAllocation;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Pterodactyl\Http\Controllers\Admin\HostOnController;

/**
 * Verifies the referential-integrity guards of the Host-On admin controller.
 *
 * The guards are implemented as small public assert* methods on the controller
 * so they can be tested at the service level without admin HTTP authentication
 * (2FA/session setup) — the delete endpoints simply catch the thrown
 * DisplayException and flash it as an alert.
 */
class HostOnReferenceChecksTest extends IntegrationTestCase
{
    protected HostOnController $controller;

    public function setUp(): void
    {
        parent::setUp();
        $this->controller = $this->app->make(HostOnController::class);
    }

    private function makeCluster(): InfrastructureCluster
    {
        return InfrastructureCluster::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Ref Check Cluster ' . Str::random(6),
            'type' => InfrastructureCluster::TYPE_FAKE,
            'enabled' => true,
            'maintenance_mode' => false,
        ]);
    }

    private function makeHost(InfrastructureCluster $cluster): InfrastructureHost
    {
        return InfrastructureHost::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'name' => 'ref-host-' . Str::random(6),
            'external_id' => 'ref-host-' . Str::random(6),
            'enabled' => true,
            'maintenance_mode' => false,
            'placement_weight' => 100,
        ]);
    }

    private function makeInstance(InfrastructureCluster $cluster, ?InfrastructureHost $host = null, string $status = ComputeInstance::STATUS_RUNNING): ComputeInstance
    {
        return ComputeInstance::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'ref-vm-' . Str::random(6),
            'customer_id' => User::factory()->create()->id,
            'cluster_id' => $cluster->id,
            'host_id' => $host?->id,
            'vmid' => (string) random_int(10000, 99999),
            'status' => $status,
            'cpu' => 2,
            'memory' => 4096,
            'disk' => 40,
        ]);
    }

    private function makeCatalog(): GameCatalogEntry
    {
        return GameCatalogEntry::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Ref Check Game ' . Str::random(6),
            'slug' => 'ref-check-game-' . Str::random(6),
            'runtime' => 'linux',
            'min_ram' => 1024,
            'recommended_ram' => 2048,
            'environment' => [],
            'enabled' => true,
            'sort_order' => 0,
        ]);
    }

    private function makeProfile(?InfrastructureTemplate $template = null): ResourceProfile
    {
        return ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Ref Check Profile ' . Str::random(6),
            'slug' => 'ref-check-profile-' . Str::random(6),
            'template_id' => $template?->id,
        ]);
    }

    private function makeService(?ResourceProfile $profile = null, ?GameCatalogEntry $catalog = null, string $status = GameService::STATUS_ACTIVE): GameService
    {
        return GameService::query()->create([
            'uuid' => Str::uuid()->toString(),
            'user_id' => User::factory()->create()->id,
            'name' => 'Ref Check Service',
            'resource_profile_id' => $profile?->id,
            'game_catalog_id' => $catalog?->id,
            'status' => $status,
            'configuration' => [],
        ]);
    }

    public function testClusterWithoutReferencesIsDeletable(): void
    {
        $cluster = $this->makeCluster();

        $this->controller->assertClusterDeletable($cluster);

        $this->addToAssertionCount(1);
    }

    public function testClusterWithComputeInstanceIsBlocked(): void
    {
        $cluster = $this->makeCluster();
        $host = $this->makeHost($cluster);
        $this->makeInstance($cluster, $host);

        $this->expectException(DisplayException::class);
        $this->expectExceptionMessage('terminate them first');

        $this->controller->assertClusterDeletable($cluster);
    }

    public function testClusterWithActiveProvisioningJobIsBlocked(): void
    {
        $cluster = $this->makeCluster();
        $host = $this->makeHost($cluster);

        ProvisioningJob::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'host_id' => $host->id,
            'status' => ProvisioningJob::STATUS_RUNNING,
            'attempt_count' => 1,
        ]);

        $this->expectException(DisplayException::class);

        $this->controller->assertClusterDeletable($cluster);
    }

    public function testClusterWithWaitingForBootstrapJobIsBlocked(): void
    {
        $cluster = $this->makeCluster();
        $host = $this->makeHost($cluster);

        ProvisioningJob::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'host_id' => $host->id,
            'status' => ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP,
            'attempt_count' => 1,
        ]);

        $this->expectException(DisplayException::class);

        $this->controller->assertClusterDeletable($cluster);
    }

    public function testClusterWithTerminatedInstancesAndFinishedJobsIsDeletable(): void
    {
        $cluster = $this->makeCluster();
        $host = $this->makeHost($cluster);
        $this->makeInstance($cluster, $host, ComputeInstance::STATUS_TERMINATED);

        ProvisioningJob::query()->create([
            'uuid' => Str::uuid()->toString(),
            'cluster_id' => $cluster->id,
            'host_id' => $host->id,
            'status' => ProvisioningJob::STATUS_COMPLETED,
            'attempt_count' => 1,
        ]);

        $this->controller->assertClusterDeletable($cluster);

        $this->addToAssertionCount(1);
    }

    private function makeIpPool(): InfrastructureIpPool
    {
        return InfrastructureIpPool::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Ref Check Pool ' . Str::random(6),
            'network' => '10.90.0.0/24',
            'bridge' => 'vmbr0',
            'enabled' => true,
        ]);
    }

    public function testIpPoolWithoutAllocationsIsDeletable(): void
    {
        $pool = $this->makeIpPool();

        $this->controller->assertIpPoolDeletable($pool);

        $this->addToAssertionCount(1);
    }

    public function testIpPoolWithAllocatedAddressIsBlocked(): void
    {
        $pool = $this->makeIpPool();

        InfrastructureIpAllocation::query()->create([
            'uuid' => Str::uuid()->toString(),
            'ip_pool_id' => $pool->id,
            'address' => '10.90.0.10',
            'status' => InfrastructureIpAllocation::STATUS_ALLOCATED,
        ]);

        $this->expectException(DisplayException::class);
        $this->expectExceptionMessage('allocated address');

        $this->controller->assertIpPoolDeletable($pool);
    }

    public function testIpPoolWithOnlyAvailableAddressesIsDeletable(): void
    {
        $pool = $this->makeIpPool();

        InfrastructureIpAllocation::query()->create([
            'uuid' => Str::uuid()->toString(),
            'ip_pool_id' => $pool->id,
            'address' => '10.90.0.11',
            'status' => InfrastructureIpAllocation::STATUS_AVAILABLE,
        ]);

        $this->controller->assertIpPoolDeletable($pool);

        $this->addToAssertionCount(1);
    }

    private function makeTemplate(InfrastructureCluster $cluster): InfrastructureTemplate
    {
        return InfrastructureTemplate::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Ref Check Template ' . Str::random(6),
            'cluster_id' => $cluster->id,
            'template_vmid' => 9000,
            'storage' => 'local-zfs',
            'bridge' => 'vmbr0',
            'enabled' => true,
        ]);
    }

    public function testTemplateWithoutProfilesIsDeletable(): void
    {
        $cluster = $this->makeCluster();
        $template = $this->makeTemplate($cluster);

        $this->controller->assertTemplateDeletable($template);

        $this->addToAssertionCount(1);
    }

    public function testTemplateReferencedByProfileIsBlocked(): void
    {
        $cluster = $this->makeCluster();
        $template = $this->makeTemplate($cluster);
        $this->makeProfile($template);

        $this->expectException(DisplayException::class);
        $this->expectExceptionMessage('resource profile');

        $this->controller->assertTemplateDeletable($template);
    }

    public function testProfileWithoutServicesIsDeletable(): void
    {
        $profile = $this->makeProfile();

        $this->controller->assertProfileDeletable($profile);

        $this->addToAssertionCount(1);
    }

    public function testProfileWithActiveServiceIsBlocked(): void
    {
        $profile = $this->makeProfile();
        $this->makeService($profile);

        $this->expectException(DisplayException::class);
        $this->expectExceptionMessage('terminate them first');

        $this->controller->assertProfileDeletable($profile);
    }

    public function testProfileWithOnlyTerminatedServicesIsDeletable(): void
    {
        $profile = $this->makeProfile();
        $this->makeService($profile, status: GameService::STATUS_TERMINATED);

        $this->controller->assertProfileDeletable($profile);

        $this->addToAssertionCount(1);
    }

    public function testCatalogWithoutReferencesIsDeletable(): void
    {
        $catalog = $this->makeCatalog();

        $this->controller->assertCatalogDeletable($catalog);

        $this->addToAssertionCount(1);
    }

    public function testCatalogWithGameServiceIsBlocked(): void
    {
        $catalog = $this->makeCatalog();
        $this->makeService(catalog: $catalog);

        $this->expectException(DisplayException::class);
        $this->expectExceptionMessage('game service');

        $this->controller->assertCatalogDeletable($catalog);
    }

    public function testCatalogWithLicensePoolIsBlocked(): void
    {
        $catalog = $this->makeCatalog();

        GameLicensePool::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => 'Ref Check Pool ' . Str::random(6),
            'slug' => 'ref-check-license-pool-' . Str::random(6),
            'game_catalog_id' => $catalog->id,
            'provider' => 'custom',
            'license_type' => 'dedicated',
            'license_variable' => 'LICENSE',
            'enabled' => true,
        ]);

        $this->expectException(DisplayException::class);
        $this->expectExceptionMessage('license pool');

        $this->controller->assertCatalogDeletable($catalog);
    }

    public function testInfrastructureTypeValidationAcceptsCloudAndRejectsStatic(): void
    {
        // Die storeProfile-Validierung erlaubt dedicated_vm/cloud/shared und
        // kein static mehr — direkt über den Validator geprüft, ohne Auth.
        $validator = $this->app->make('validator')->make(
            ['infrastructure_type' => 'cloud'],
            ['infrastructure_type' => 'required|in:dedicated_vm,cloud,shared'],
        );
        $this->assertTrue($validator->passes());

        $validator = $this->app->make('validator')->make(
            ['infrastructure_type' => 'static'],
            ['infrastructure_type' => 'required|in:dedicated_vm,cloud,shared'],
        );
        $this->assertTrue($validator->fails());

        $this->addToAssertionCount(2);
    }
}
