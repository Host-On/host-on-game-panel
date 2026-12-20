<?php

namespace Pterodactyl\Tests\Integration\Api\Client\HostOn;

use Ramsey\Uuid\Uuid;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\GameService;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Jobs\ProcessLifecycleAction;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

/**
 * Verifies the customer self-service lifecycle endpoints
 * (POST /api/client/hoston/services/{service}/delete|suspend|unsuspend):
 * ownership enforcement, status guards and asynchronous dispatch (202 + job).
 */
class HostOnServiceActionTest extends ClientApiIntegrationTestCase
{
    /**
     * There is no factory for ResourceProfile/GameService, so test data is
     * created directly.
     */
    private function createService(User $user, array $attributes = []): GameService
    {
        /** @var ResourceProfile $profile */
        $profile = $attributes['profile'] ??= ResourceProfile::create([
            'uuid' => Uuid::uuid4()->toString(),
            'name' => 'Action Test Profile',
            'slug' => 'action-test-' . Uuid::uuid4()->toString(),
            'cpu' => 4,
            'memory' => 8192,
            'disk' => 60,
            'game_memory' => 2048,
            'infrastructure_type' => 'dedicated_vm',
            'enabled' => true,
        ]);

        return GameService::create(array_merge([
            'uuid' => Uuid::uuid4()->toString(),
            'user_id' => $user->id,
            'name' => 'Action Test Service',
            'status' => GameService::STATUS_ACTIVE,
            'resource_profile_id' => $profile->id,
            'location_id' => Location::factory()->create()->id,
            'configuration' => [],
        ], array_diff_key($attributes, ['profile' => null])));
    }

    public function testDeleteReturns202AndDispatchesTerminateJob(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/delete')
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_TERMINATE;
        });
    }

    public function testDeleteIsForbiddenForForeignServices(): void
    {
        Queue::fake();

        [$user, $other] = [User::factory()->create(), User::factory()->create()];
        $service = $this->createService($other);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/delete')
            ->assertForbidden();

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }

    public function testDeleteOfTerminatedServiceIsRejectedWith422(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user, ['status' => GameService::STATUS_TERMINATED]);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/delete')
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }

    public function testDeleteOfTerminatingServiceIsRejectedWith422(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user, ['status' => GameService::STATUS_TERMINATING]);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/delete')
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }

    public function testDeleteAllowsPendingProvisioningAndFailedServices(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        foreach ([GameService::STATUS_PENDING, GameService::STATUS_PROVISIONING, GameService::STATUS_FAILED] as $status) {
            $service = $this->createService($user, ['name' => 'Deletable ' . $status, 'status' => $status]);

            $this->actingAs($user)
                ->postJson('/api/client/hoston/services/' . $service->uuid . '/delete')
                ->assertStatus(202);
        }

        Queue::assertPushedTimes(ProcessLifecycleAction::class, 3);
    }

    public function testSuspendReturns202AndDispatchesJobForActiveService(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/suspend')
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_SUSPEND;
        });
    }

    public function testSuspendOfNonActiveServiceIsRejectedWith422(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user, ['status' => GameService::STATUS_PENDING]);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/suspend')
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }

    public function testSuspendIsForbiddenForForeignServices(): void
    {
        Queue::fake();

        [$user, $other] = [User::factory()->create(), User::factory()->create()];
        $service = $this->createService($other);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/suspend')
            ->assertForbidden();

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }

    public function testUnsuspendReturns202AndDispatchesJobForSuspendedService(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user, ['status' => GameService::STATUS_SUSPENDED]);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/unsuspend')
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        Queue::assertPushed(ProcessLifecycleAction::class, function (ProcessLifecycleAction $job) use ($service) {
            return $job->gameServiceId === $service->id
                && $job->action === ProcessLifecycleAction::ACTION_UNSUSPEND;
        });
    }

    public function testUnsuspendOfActiveServiceIsRejectedWith422(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $service = $this->createService($user);

        $this->actingAs($user)
            ->postJson('/api/client/hoston/services/' . $service->uuid . '/unsuspend')
            ->assertStatus(422);

        Queue::assertNotPushed(ProcessLifecycleAction::class);
    }
}
