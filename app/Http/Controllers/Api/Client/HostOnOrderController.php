<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\GameCatalogEntry;
use Pterodactyl\Jobs\ProcessProvisioningJob;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;

/**
 * Customer-facing game catalog and ordering. Customers see games and resource
 * profiles, never infrastructure internals.
 */
class HostOnOrderController extends ClientApiController
{
    public function __construct(protected ProvisioningService $provisioning)
    {
        parent::__construct();
    }

    public function catalog(): JsonResponse
    {
        $entries = GameCatalogEntry::query()
            ->where('enabled', true)
            ->orderBy('sort_order')
            ->with('profiles')
            ->get();

        return new JsonResponse(
            $entries->map(fn (GameCatalogEntry $entry) => [
                'id' => $entry->uuid,
                'name' => $entry->name,
                'slug' => $entry->slug,
                'description' => $entry->description,
                'artwork' => $entry->artwork,
                'profiles' => $entry->profiles->filter(fn ($p) => $p->enabled)->map(fn (ResourceProfile $p) => [
                    'name' => $p->name,
                    'slug' => $p->slug,
                    'cpu' => $p->cpu,
                    'memory' => $p->memory,
                    'disk' => $p->disk,
                    'game_memory' => $p->game_memory,
                    'infrastructure_type' => $p->infrastructure_type,
                    'price' => $p->price,
                ])->values(),
            ])->values()
        );
    }

    /**
     * Places a new order and starts provisioning it.
     *
     * The response contains:
     *  - `service_id`: the UUID of the created {@see GameService}. Use it to
     *    fetch the service later via `GET /api/client/hoston/services/{service_id}`
     *    or list all of a customer's services via `GET /api/client/hoston/services`.
     *  - `provisioning_id`: the UUID of the provisioning job tracking progress.
     *  - `status`: the initial status of the provisioning job.
     *
     * For shared products an optional `compute_instance` (UUID of one of the
     * customer's game clouds) selects the target cloud explicitly. Without it
     * the provisioning falls back to the customer's newest running cloud.
     */
    public function order(): JsonResponse
    {
        $data = $this->request->validate([
            'product' => 'required|string|exists:resource_profiles,slug',
            'location' => 'nullable|string',
            'name' => 'nullable|string|max:191',
            // Optionale Ziel-Cloud (UUID) für Shared-Bestellungen.
            'compute_instance' => 'nullable|string|uuid',
        ]);

        $attributes = [
            'user_id' => $this->request->user()->id,
            'product' => $data['product'],
            'location' => $data['location'] ?? null,
            'name' => $data['name'] ?? null,
        ];

        // Gewünschte Ziel-Cloud nur übernehmen, wenn sie dem Kunden gehört und
        // einsatzbereit ist (läuft, Wings-Node registriert). Die eigentliche
        // Kapazitätsprüfung erfolgt asynchron im Provisioning
        // (stepSelectingHost) — dort schlägt die Bestellung sauber fehl, wenn
        // der RAM nicht reicht.
        if (!empty($data['compute_instance'])) {
            $cloud = ComputeInstance::query()
                ->where('uuid', $data['compute_instance'])
                ->where('customer_id', $this->request->user()->id)
                ->where('status', ComputeInstance::STATUS_RUNNING)
                ->whereNotNull('wings_node_id')
                ->first();

            if (!$cloud) {
                throw ValidationException::withMessages(['compute_instance' => ['The selected game cloud does not exist or is not ready.']]);
            }

            // Nur setzen, wenn gewählt — sonst die Konfiguration nicht
            // anfassen (ProvisioningService::create reicht sie 1:1 durch).
            $attributes['configuration'] = ['compute_instance' => $cloud->uuid];
        }

        $job = $this->provisioning->create($attributes);

        ProcessProvisioningJob::dispatch($job->id);

        return new JsonResponse([
            'service_id' => $job->service?->uuid,
            'provisioning_id' => $job->uuid,
            'status' => $job->status,
        ], 202);
    }
}
