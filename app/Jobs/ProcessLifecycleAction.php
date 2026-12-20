<?php

namespace Pterodactyl\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\GameService;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Pterodactyl\Services\Infrastructure\InfrastructureAuditService;
use Pterodactyl\Services\Infrastructure\Provisioning\ServiceLifecycleService;

/**
 * Executes a single lifecycle action (suspend / unsuspend / resize / terminate)
 * for a game service asynchronously on the "standard" queue.
 *
 * The Billing-API dispatches this job instead of running the (potentially
 * slow, Proxmox-blocking) lifecycle operations synchronously in the request.
 * The actual implementation lives in ServiceLifecycleService; this job only
 * orchestrates it and translates failures into a visible state:
 *
 * - the game service is marked "failed",
 * - an audit failure entry is written,
 * - the exception is logged clearly and re-thrown so the queue records the
 *   job as failed (visible in failed_jobs, retried according to $tries).
 */
class ProcessLifecycleAction implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const ACTION_SUSPEND = 'suspend';

    public const ACTION_UNSUSPEND = 'unsuspend';

    public const ACTION_RESIZE = 'resize';

    public const ACTION_TERMINATE = 'terminate';

    public int $tries = 3;

    public int $timeout = 900;

    public function __construct(
        public int $gameServiceId,
        public string $action,
        public array $payload = [],
    ) {
        $this->onQueue('standard');
    }

    public function handle(ServiceLifecycleService $lifecycle, InfrastructureAuditService $audit): void
    {
        $service = GameService::query()->find($this->gameServiceId);

        // The service may have been deleted between dispatch and execution —
        // nothing left to do in that case.
        if (!$service) {
            return;
        }

        // Already terminated services must never be processed again: a
        // double-dispatch from the billing system would otherwise re-run
        // destructive operations against already released resources.
        if ($service->status === GameService::STATUS_TERMINATED) {
            return;
        }

        try {
            match ($this->action) {
                self::ACTION_SUSPEND => $lifecycle->suspend($service),
                self::ACTION_UNSUSPEND => $lifecycle->unsuspend($service),
                self::ACTION_RESIZE => $lifecycle->resize(
                    $service,
                    (int) ($this->payload['cpu'] ?? 0),
                    (int) ($this->payload['memory'] ?? 0),
                    (int) ($this->payload['disk'] ?? 0),
                ),
                self::ACTION_TERMINATE => $lifecycle->terminate($service),
                default => throw new \InvalidArgumentException(sprintf('Unknown lifecycle action "%s".', $this->action)),
            };
        } catch (\Throwable $exception) {
            $message = sprintf(
                'Lifecycle action "%s" failed for game service #%d: %s',
                $this->action,
                $service->id,
                $exception->getMessage()
            );

            Log::error($message, ['exception' => $exception, 'game_service_id' => $service->id]);

            $service->update(['status' => GameService::STATUS_FAILED]);

            $audit->failure('service.' . $this->action, [
                'server_id' => $service->server_id,
                'compute_instance_id' => $service->compute_instance_id,
                'vmid' => $service->computeInstance?->vmid,
                'target_type' => GameService::RESOURCE_NAME,
                'target_id' => (string) $service->id,
            ], $exception->getMessage());

            // Re-throw so the queue retries (transient Proxmox/Wings issues)
            // and finally records the job in failed_jobs. A successful retry
            // overwrites the "failed" status set above via the lifecycle
            // service's own status updates.
            throw $exception;
        }
    }
}
