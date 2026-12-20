<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\GameService;
use Pterodactyl\Jobs\ProcessLifecycleAction;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Customer self-service lifecycle actions on their own game services
 * ("My Services"). Every action is asynchronous: the endpoint validates the
 * request, dispatches {@see ProcessLifecycleAction} and returns 202 — the
 * outcome becomes visible through the service status
 * (GET /api/client/hoston/services).
 *
 * Note: suspension/unsuspension is intentionally NOT surfaced as a button in
 * the dashboard UI — it is a billing feature, not a customer self-service
 * action. The endpoints exist for completeness and the Billing-API parity.
 */
class HostOnServiceActionController extends ClientApiController
{
    /**
     * Deletes (terminates) one of the customer's own game services. For a
     * shared game only the game server is removed; a game cloud is only
     * removed once it has no installed games left (enforced by the lifecycle
     * service, which reports a clean error otherwise).
     *
     * @throws AuthorizationException when the service belongs to another customer
     * @throws ValidationException when the service cannot be terminated
     */
    public function delete(GameService $service): JsonResponse
    {
        $this->assertOwnership($service);
        $this->assertTerminable($service);

        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_TERMINATE);

        return new JsonResponse(['status' => 'accepted'], 202);
    }

    /**
     * Suspends one of the customer's own game services (only while active).
     *
     * @throws AuthorizationException when the service belongs to another customer
     * @throws ValidationException when the service is not active
     */
    public function suspend(GameService $service): JsonResponse
    {
        $this->assertOwnership($service);
        $this->assertStatus($service, GameService::STATUS_ACTIVE, 'Only active services can be suspended.');

        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_SUSPEND);

        return new JsonResponse(['status' => 'accepted'], 202);
    }

    /**
     * Unsuspends one of the customer's own game services (only while suspended).
     *
     * @throws AuthorizationException when the service belongs to another customer
     * @throws ValidationException when the service is not suspended
     */
    public function unsuspend(GameService $service): JsonResponse
    {
        $this->assertOwnership($service);
        $this->assertStatus($service, GameService::STATUS_SUSPENDED, 'Only suspended services can be unsuspended.');

        ProcessLifecycleAction::dispatch($service->id, ProcessLifecycleAction::ACTION_UNSUSPEND);

        return new JsonResponse(['status' => 'accepted'], 202);
    }

    /**
     * The customer may only act on their own services — same rule as
     * HostOnServiceController::show (403 for foreign services).
     *
     * @throws AuthorizationException
     */
    protected function assertOwnership(GameService $service): void
    {
        if ($service->user_id !== $this->request->user()->id) {
            throw new AuthorizationException();
        }
    }

    /**
     * Deletion status guard: pending, provisioning, active and failed
     * services may be deleted. A service that is already terminating or
     * terminated must not be deleted again (422) — the lifecycle job would
     * silently skip terminated services, but the customer should get a
     * visible rejection instead of a meaningless "accepted".
     *
     * @throws ValidationException
     */
    protected function assertTerminable(GameService $service): void
    {
        if ($service->status === GameService::STATUS_TERMINATED) {
            throw ValidationException::withMessages(['status' => ['This service has already been terminated.']]);
        }

        $allowed = [
            GameService::STATUS_PENDING,
            GameService::STATUS_PROVISIONING,
            GameService::STATUS_ACTIVE,
            GameService::STATUS_FAILED,
        ];

        if (!in_array($service->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => [sprintf('A service with status "%s" cannot be deleted.', $service->status)]]);
        }
    }

    /**
     * Single-status guard (422 otherwise).
     *
     * @throws ValidationException
     */
    protected function assertStatus(GameService $service, string $expected, string $message): void
    {
        if ($service->status !== $expected) {
            throw ValidationException::withMessages(['status' => [$message]]);
        }
    }
}
