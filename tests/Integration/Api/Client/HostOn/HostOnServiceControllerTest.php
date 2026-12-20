<?php

namespace Pterodactyl\Tests\Integration\Api\Client\HostOn;

use Ramsey\Uuid\Uuid;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Models\ProvisioningStep;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\Location;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

class HostOnServiceControllerTest extends ClientApiIntegrationTestCase
{
    /**
     * There is no factory for ResourceProfile, so test data is created directly.
     */
    private function createProfile(array $attributes = []): ResourceProfile
    {
        return ResourceProfile::create(array_merge([
            'uuid' => Uuid::uuid4()->toString(),
            'name' => 'Test Profile',
            'slug' => 'test-profile-' . Uuid::uuid4()->toString(),
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 60,
            'game_memory' => 2048,
            'infrastructure_type' => 'cloud',
            'price' => '12.50',
            'enabled' => true,
        ], $attributes));
    }

    /**
     * There is no factory for GameService, so test data is created directly.
     */
    private function createService(User $user, array $attributes = []): GameService
    {
        /** @var ResourceProfile $profile */
        $profile = $attributes['profile'] ??= $this->createProfile();

        return GameService::create(array_merge([
            'uuid' => Uuid::uuid4()->toString(),
            'user_id' => $user->id,
            'name' => 'My Game Cloud',
            'status' => GameService::STATUS_PENDING,
            'resource_profile_id' => $profile->id,
            'location_id' => Location::factory()->create()->id,
        ], array_diff_key($attributes, ['profile' => null])));
    }

    private function createInstance(array $attributes = []): ComputeInstance
    {
        return ComputeInstance::create(array_merge([
            'uuid' => Uuid::uuid4()->toString(),
            'name' => 'vm-test',
            'status' => ComputeInstance::STATUS_RUNNING,
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 60,
            'game_ip' => '203.0.113.10',
        ], $attributes));
    }

    private function createJob(GameService $service, array $attributes = []): ProvisioningJob
    {
        return ProvisioningJob::create(array_merge([
            'uuid' => Uuid::uuid4()->toString(),
            'game_service_id' => $service->id,
            'user_id' => $service->user_id,
            'status' => ProvisioningJob::STATUS_RUNNING,
            'current_step' => ProvisioningJob::STEP_CREATING_VM,
        ], $attributes));
    }

    private function createStep(ProvisioningJob $job, string $step, string $status): ProvisioningStep
    {
        return ProvisioningStep::create([
            'provisioning_job_id' => $job->id,
            'step' => $step,
            'status' => $status,
            'finished_at' => $status === ProvisioningStep::STATUS_SUCCESS ? now() : null,
        ]);
    }

    /**
     * Test that only the authenticated user's own game services are returned.
     */
    public function testIndexOnlyReturnsOwnServices(): void
    {
        [$user, $other] = [User::factory()->create(), User::factory()->create()];

        $own = $this->createService($user, ['name' => 'Own Service']);
        $foreign = $this->createService($other, ['name' => 'Foreign Service']);

        $response = $this->actingAs($user)
            ->getJson('/api/client/hoston/services')
            ->assertOk();

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($own->uuid, $data[0]['id']);
        $this->assertSame('Own Service', $data[0]['name']);
        $this->assertSame(GameService::STATUS_PENDING, $data[0]['status']);
        $this->assertSame($own->compute_instance_id, $data[0]['compute_instance_id']);
        $this->assertNotSame($foreign->uuid, $data[0]['id']);
        $this->assertNull($data[0]['provisioning']);
    }

    /**
     * Test that the index response contains the profile, location, server and
     * provisioning details expected by the "My Services" page.
     */
    public function testIndexContainsProvisioningAndServerDetails(): void
    {
        $user = User::factory()->create();

        /** @var Server $server */
        $server = $this->createServerModel();
        $service = $this->createService($user, ['name' => 'Minecraft Server', 'status' => GameService::STATUS_ACTIVE]);
        $service->update(['server_id' => $server->id]);

        $job = $this->createJob($service, ['status' => ProvisioningJob::STATUS_COMPLETED]);
        $this->createStep($job, ProvisioningJob::STEP_SELECTING_HOST, ProvisioningStep::STATUS_SUCCESS);
        $this->createStep($job, ProvisioningJob::STEP_CREATING_VM, ProvisioningStep::STATUS_SKIPPED);
        $this->createStep($job, ProvisioningJob::STEP_CREATING_GAME_SERVER, ProvisioningStep::STATUS_SUCCESS);

        $response = $this->actingAs($user)
            ->getJson('/api/client/hoston/services')
            ->assertOk();

        $serviceData = $response->json('data.0');

        $this->assertSame($service->uuid, $serviceData['id']);
        $this->assertSame(GameService::STATUS_ACTIVE, $serviceData['status']);
        $this->assertSame($server->uuidShort, $serviceData['server']['identifier']);
        $this->assertSame($server->uuid, $serviceData['server']['uuid']);

        $this->assertSame('cloud', $serviceData['profile']['infrastructure_type']);
        $this->assertSame(4, $serviceData['profile']['cpu']);
        $this->assertSame('12.50', $serviceData['profile']['price']);
        $this->assertNotEmpty($serviceData['location']['short']);

        $this->assertSame('completed', $serviceData['provisioning']['status']);
        $this->assertCount(3, $serviceData['provisioning']['steps']);
        $this->assertSame(ProvisioningStep::STATUS_SKIPPED, $serviceData['provisioning']['steps'][1]['status']);
        $this->assertNotNull($serviceData['provisioning']['steps'][0]['finished_at']);
    }

    /**
     * Test that a customer cannot view another customer's game service.
     */
    public function testShowIsForbiddenForForeignService(): void
    {
        [$user, $other] = [User::factory()->create(), User::factory()->create()];

        $service = $this->createService($other);

        $this->actingAs($user)
            ->getJson('/api/client/hoston/services/' . $service->uuid)
            ->assertForbidden();
    }

    /**
     * Test that a customer can view their own service with infrastructure
     * details, and that no infrastructure internals (VMID, cluster or host
     * identifiers) are exposed.
     */
    public function testShowReturnsCustomerSafeInfrastructure(): void
    {
        $user = User::factory()->create();

        $instance = $this->createInstance(['vmid' => '1125']);
        $service = $this->createService($user, ['status' => GameService::STATUS_ACTIVE, 'compute_instance_id' => $instance->id]);

        $response = $this->actingAs($user)
            ->getJson('/api/client/hoston/services/' . $service->uuid)
            ->assertOk();

        $infrastructure = $response->json('infrastructure');

        $this->assertSame($instance->cpu, $infrastructure['cpu']);
        $this->assertSame($instance->memory, $infrastructure['memory_mb']);
        $this->assertSame($instance->disk, $infrastructure['disk_gb']);
        $this->assertSame('203.0.113.10', $infrastructure['public_ip']);
        $this->assertSame('running', $infrastructure['vm_status']);
        $this->assertSame('cloud', $infrastructure['infrastructure_type']);
        $this->assertNotEmpty($infrastructure['location']);

        // Customers must never see infrastructure internals.
        $this->assertSame(
            ['location', 'cpu', 'memory_mb', 'disk_gb', 'public_ip', 'vm_status', 'infrastructure_type'],
            array_keys($infrastructure)
        );
    }

    /**
     * Test that infrastructure is null when no virtual machine exists yet, for
     * example for a pending order.
     */
    public function testShowInfrastructureIsNullBeforeInstanceExists(): void
    {
        $user = User::factory()->create();

        $service = $this->createService($user);

        $this->actingAs($user)
            ->getJson('/api/client/hoston/services/' . $service->uuid)
            ->assertOk()
            ->assertJsonPath('infrastructure', null);
    }
}
