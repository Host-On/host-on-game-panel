<?php

namespace Pterodactyl\Tests\Integration\Api\Client\HostOn;

use Ramsey\Uuid\Uuid;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\GameService;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Jobs\ProcessProvisioningJob;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

/**
 * Verifies the optional `compute_instance` (target game cloud) selection on
 * the customer order endpoint: ownership/state validation and passthrough of
 * the cloud UUID into the service configuration for the provisioning.
 */
class HostOnOrderComputeInstanceTest extends ClientApiIntegrationTestCase
{
    /**
     * There is no factory for ResourceProfile, so test data is created directly.
     */
    private function createProfile(string $infrastructureType = 'shared'): ResourceProfile
    {
        return ResourceProfile::create([
            'uuid' => Uuid::uuid4()->toString(),
            'name' => 'Order Test Profile',
            'slug' => 'order-test-' . Uuid::uuid4()->toString(),
            'cpu' => 2,
            'memory' => 4096,
            'disk' => 40,
            'game_memory' => 3072,
            'infrastructure_type' => $infrastructureType,
            'enabled' => true,
        ]);
    }

    /**
     * A running game cloud of the given user, with a registered Wings node.
     */
    private function createCloud(User $user): ComputeInstance
    {
        $location = Location::factory()->create();
        $node = Node::factory()->create(['location_id' => $location->id]);

        return ComputeInstance::create([
            'uuid' => Uuid::uuid4()->toString(),
            'name' => 'vm-order-test',
            'customer_id' => $user->id,
            'vmid' => (string) random_int(10000, 99999),
            'status' => ComputeInstance::STATUS_RUNNING,
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 60,
            'game_ip' => '203.0.113.10',
            'wings_node_id' => $node->id,
        ]);
    }

    private function orderPayload(ResourceProfile $profile, array $extra = []): array
    {
        return array_merge([
            'product' => $profile->slug,
            'name' => 'Ordered Shared Game',
        ], $extra);
    }

    public function testOrderWithOwnRunningCloudStoresComputeInstanceInConfiguration(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $cloud = $this->createCloud($user);
        $profile = $this->createProfile();

        $response = $this->actingAs($user)
            ->postJson('/api/client/hoston/order', $this->orderPayload($profile, [
                'compute_instance' => $cloud->uuid,
            ]))
            ->assertStatus(202)
            ->assertJson(['status' => 'pending']);

        $service = GameService::query()->findOrFail(
            GameService::query()->where('uuid', $response->json('service_id'))->firstOrFail()->id
        );

        $this->assertSame($cloud->uuid, $service->configuration['compute_instance'] ?? null);
        $this->assertSame($profile->id, $service->resource_profile_id);

        Queue::assertPushed(ProcessProvisioningJob::class);
    }

    public function testOrderWithoutComputeInstanceLeavesConfigurationUntouched(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $this->createCloud($user);
        $profile = $this->createProfile();

        $response = $this->actingAs($user)
            ->postJson('/api/client/hoston/order', $this->orderPayload($profile))
            ->assertStatus(202);

        $service = GameService::query()->where('uuid', $response->json('service_id'))->firstOrFail();

        // Ohne Auswahl wird die Konfiguration NICHT mit einem leeren
        // compute_instance überschrieben — der Provisioning-Fallback (neueste
        // Cloud des Kunden) greift später.
        $this->assertNull($service->configuration['compute_instance'] ?? null);
    }

    public function testOrderWithForeignCloudIsRejectedWith422(): void
    {
        Queue::fake();

        [$user, $other] = [User::factory()->create(), User::factory()->create()];
        $foreignCloud = $this->createCloud($other);
        $profile = $this->createProfile();

        $this->actingAs($user)
            ->postJson('/api/client/hoston/order', $this->orderPayload($profile, [
                'compute_instance' => $foreignCloud->uuid,
            ]))
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessProvisioningJob::class);
    }

    public function testOrderWithStoppedCloudIsRejectedWith422(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $cloud = $this->createCloud($user);
        $cloud->update(['status' => ComputeInstance::STATUS_STOPPED]);
        $profile = $this->createProfile();

        $this->actingAs($user)
            ->postJson('/api/client/hoston/order', $this->orderPayload($profile, [
                'compute_instance' => $cloud->uuid,
            ]))
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessProvisioningJob::class);
    }

    public function testOrderWithUnknownCloudUuidIsRejectedWith422(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $profile = $this->createProfile();

        $this->actingAs($user)
            ->postJson('/api/client/hoston/order', $this->orderPayload($profile, [
                'compute_instance' => Uuid::uuid4()->toString(),
            ]))
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessProvisioningJob::class);
    }
}
