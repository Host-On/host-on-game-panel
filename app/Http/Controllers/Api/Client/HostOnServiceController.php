<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Models\ProvisioningStep;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Customer-facing "My Services" endpoints. Customers see their own game
 * services, their provisioning progress and only customer-safe infrastructure
 * facts (location, CPU, RAM, disk, public IP, VM status) — never infrastructure
 * internals such as VMIDs, cluster, host or node identifiers.
 */
class HostOnServiceController extends ClientApiController
{
    /**
     * Lists all game services owned by the authenticated customer, including
     * the provisioning progress of the most recent job for every service.
     */
    public function index(): JsonResponse
    {
        $services = GameService::query()
            ->where('user_id', $this->request->user()->id)
            ->orderBy('id')
            ->with(['profile', 'location', 'server:id,uuid,uuidShort,name', 'provisioningJobs.steps'])
            ->get();

        return new JsonResponse([
            'data' => $services->map(fn (GameService $service) => $this->transform($service))->values(),
        ]);
    }

    /**
     * Returns a single game service owned by the authenticated customer,
     * including customer-safe infrastructure information from the underlying
     * compute instance.
     *
     * @throws AuthorizationException when the service belongs to another customer
     */
    public function show(GameService $service): JsonResponse
    {
        if ($service->user_id !== $this->request->user()->id) {
            throw new AuthorizationException();
        }

        $service->load([
            'profile',
            'location',
            'server:id,uuid,uuidShort,name',
            'computeInstance',
            'provisioningJobs.steps',
        ]);

        return new JsonResponse(
            $this->transform($service) + [
                'infrastructure' => $this->transformInfrastructure($service),
            ]
        );
    }

    /**
     * Transforms a game service into its customer-facing representation.
     */
    protected function transform(GameService $service): array
    {
        return [
            'id' => $service->uuid,
            'name' => $service->name,
            'status' => $service->status,
            'compute_instance_id' => $service->compute_instance_id,
            'created_at' => $service->created_at->toIso8601String(),
            'profile' => $service->profile ? [
                'name' => $service->profile->name,
                'slug' => $service->profile->slug,
                'infrastructure_type' => $service->profile->infrastructure_type,
                'cpu' => $service->profile->cpu,
                'memory' => $service->profile->memory,
                'disk' => $service->profile->disk,
                'game_memory' => $service->profile->game_memory,
                'price' => $service->profile->price,
            ] : null,
            'location' => $service->location ? [
                'short' => $service->location->short,
                'long' => $service->location->long,
            ] : null,
            'server' => $service->server ? [
                'identifier' => $service->server->uuidShort,
                'uuid' => $service->server->uuid,
                'name' => $service->server->name,
            ] : null,
            'provisioning' => $this->transformProvisioning($service),
        ];
    }

    /**
     * Returns the provisioning state of the most recent job for a service, or
     * null when the service has never been provisioned.
     */
    protected function transformProvisioning(GameService $service): ?array
    {
        /** @var ProvisioningJob|null $job */
        $job = $service->provisioningJobs->sortByDesc('id')->first();

        if (!$job) {
            return null;
        }

        return [
            'status' => $job->status,
            'current_step' => $job->current_step,
            'error' => $job->error,
            'steps' => $job->steps->map(fn (ProvisioningStep $step) => [
                'step' => $step->step,
                'status' => $step->status,
                'message' => $step->message,
                'finished_at' => $step->finished_at?->toIso8601String(),
            ])->values()->toArray(),
        ];
    }

    /**
     * Returns customer-safe infrastructure details for a service, or null when
     * no virtual machine has been created yet. Deliberately excludes internal
     * identifiers (VMID, cluster, host, node) — customers only see the
     * location, the resource sizes and the VM status.
     */
    protected function transformInfrastructure(GameService $service): ?array
    {
        $instance = $service->computeInstance;

        if (!$instance) {
            return null;
        }

        return [
            'location' => $service->location?->short,
            'cpu' => $instance->cpu,
            'memory_mb' => $instance->memory,
            'disk_gb' => $instance->disk,
            'public_ip' => $instance->game_ip,
            'vm_status' => $instance->status,
            'infrastructure_type' => $service->profile?->infrastructure_type,
        ];
    }
}
