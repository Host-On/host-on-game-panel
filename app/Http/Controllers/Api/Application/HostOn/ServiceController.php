<?php

namespace Pterodactyl\Http\Controllers\Api\Application\HostOn;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\GameService;
use Pterodactyl\Jobs\ProcessLifecycleAction;
use Pterodactyl\Jobs\ProcessProvisioningJob;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;
use Pterodactyl\Http\Controllers\Api\Application\ApplicationApiController;

/**
 * External provisioning API used by the Host-On.Games shop/billing system.
 *
 * This is a clean, high-level API: the billing system triggers provisioning
 * by product slug + location and never talks to Proxmox directly.
 *
 * Lifecycle operations (suspend / unsuspend / resize / destroy) are executed
 * asynchronously via ProcessLifecycleAction on the "standard" queue and are
 * therefore answered immediately with HTTP 202.
 *
 * Endpoint: /api/application/hoston/services
 */
class ServiceController extends ApplicationApiController
{
    public function __construct(
        protected ProvisioningService $provisioning,
    ) {
        parent::__construct();
    }

    public function index(): JsonResponse
    {
        $services = GameService::query()
            ->when($this->request->filled('user_id'), fn ($q) => $q->where('user_id', $this->request->integer('user_id')))
            ->with(['server', 'computeInstance', 'profile', 'catalog', 'location'])
            ->paginate($this->request->query('per_page') ?? 50);

        return new JsonResponse([
            'data' => $services->through(fn (GameService $service) => [
                'service_id' => $service->uuid,
                'external_id' => $service->external_id,
                'name' => $service->name,
                'status' => $service->status,
                'user_id' => $service->user_id,
                'product' => $service->profile?->slug,
                'location' => $service->location?->short,
                'server_id' => $service->server?->uuid,
                'created_at' => $service->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'pagination' => [
                    'total' => $services->total(),
                    'per_page' => $services->perPage(),
                    'current_page' => $services->currentPage(),
                    'total_pages' => $services->lastPage(),
                ],
            ],
        ]);
    }

    public function store(): JsonResponse
    {
        $data = $this->request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'product' => 'required|string',
            'location' => 'nullable|string',
            'name' => 'nullable|string|max:191',
            'configuration' => 'nullable|array',
        ]);

        try {
            $job = $this->provisioning->create($data);
        } catch (InfrastructureException $exception) {
            // Strukturierter Fehler für das Billing-System: die
            // Infrastruktur kann aktuell nicht bedient werden.
            return new JsonResponse([
                'error' => [
                    'code' => 'infrastructure_unavailable',
                    'message' => $exception->getMessage(),
                ],
            ], 502);
        } catch (ModelNotFoundException) {
            // Unbekanntes Produkt (Slug nicht gefunden) → strukturiertes 404.
            return new JsonResponse([
                'error' => [
                    'code' => 'not_found',
                    'message' => 'The requested product does not exist.',
                ],
            ], 404);
        }

        ProcessProvisioningJob::dispatch($job->id);

        return new JsonResponse([
            'service_id' => $job->service?->uuid,
            'service_external_id' => $job->service?->external_id,
            'provisioning_id' => $job->uuid,
            'provisioning_external_id' => $job->external_id,
            'status' => $job->status,
        ], 202);
    }

    public function show(GameService $service): JsonResponse
    {
        $job = $service->provisioningJobs()->latest()->first();

        return new JsonResponse([
            'service_id' => $service->uuid,
            'external_id' => $service->external_id,
            'status' => $service->status,
            'name' => $service->name,
            'server_id' => $service->server?->uuid,
            'compute_instance' => $service->computeInstance?->uuid,
            'provisioning' => $job ? [
                'id' => $job->uuid,
                'external_id' => $job->external_id,
                'status' => $job->status,
                'current_step' => $job->current_step,
                'error' => $job->error,
                'created_at' => $job->created_at?->toIso8601String(),
            ] : null,
        ]);
    }

    public function suspend(GameService $service): JsonResponse
    {
        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_SUSPEND);

        return new JsonResponse(['status' => 'accepted', 'action' => 'suspend'], 202);
    }

    public function unsuspend(GameService $service): JsonResponse
    {
        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_UNSUSPEND);

        return new JsonResponse(['status' => 'accepted', 'action' => 'unsuspend'], 202);
    }

    public function resize(GameService $service): JsonResponse
    {
        $data = $this->request->validate([
            'cpu' => 'required|integer|min:1',
            'memory' => 'required|integer|min:1',
            'disk' => 'required|integer|min:1',
        ]);

        // Disk-Shrinking synchron ablehnen (422, Laravel-Standard), bevor der
        // Job dispatchiert wird — der Provider würde die Verkleinerung erst
        // asynchron bemerken und der Service würde dann als "failed"
        // enden. Der Service prüft denselben Fall ein zweites Mal
        // (Defense-in-Depth, falls der DB-Wert veraltet ist).
        if ($service->computeInstance && $data['disk'] < $service->computeInstance->disk) {
            throw ValidationException::withMessages(['disk' => ['Disk shrinking is not supported.']]);
        }

        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_RESIZE, [
            'cpu' => (int) $data['cpu'],
            'memory' => (int) $data['memory'],
            'disk' => (int) $data['disk'],
        ]);

        return new JsonResponse(['status' => 'accepted', 'action' => 'resize'], 202);
    }

    public function destroy(GameService $service): JsonResponse
    {
        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_TERMINATE);

        return new JsonResponse(['status' => 'accepted', 'action' => 'terminate'], 202);
    }
}
