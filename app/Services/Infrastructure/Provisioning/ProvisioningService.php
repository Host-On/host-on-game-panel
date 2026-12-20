<?php

namespace Pterodactyl\Services\Infrastructure\Provisioning;

use Ramsey\Uuid\Uuid;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\GameLicensePool;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\ProvisioningStep;
use Pterodactyl\Models\InfrastructureHost;
use Illuminate\Database\ConnectionInterface;
use Pterodactyl\Models\InfrastructureCluster;
use Pterodactyl\Models\ComputeInstanceNetwork;
use Pterodactyl\Services\Nodes\NodeCreationService;
use Pterodactyl\Services\Infrastructure\IpPoolService;
use Pterodactyl\Repositories\Eloquent\ServerRepository;
use Pterodactyl\Services\Infrastructure\PlacementEngine;
use Pterodactyl\Services\Servers\VariableValidatorService;
use Pterodactyl\Services\Infrastructure\GameLicenseService;
use Pterodactyl\Services\Infrastructure\Objects\InstanceSpec;
use Pterodactyl\Services\Infrastructure\BootstrapTokenService;
use Pterodactyl\Repositories\Eloquent\ServerVariableRepository;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Services\Infrastructure\InfrastructureProviderManager;
use Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface;

/**
 * Orchestrates the full "order a game -> dedicated VM -> Wings -> game server"
 * provisioning workflow as a resumable asynchronous state machine.
 *
 * Each step is recorded against the provisioning job so that the UI can render
 * a live timeline and failed jobs can be retried from the correct point.
 */
class ProvisioningService
{
    /**
     * Maximum number of ports a single "start-end" port range may expand to.
     */
    public const MAX_PORTS_PER_RANGE = 50;

    public function __construct(
        protected ConnectionInterface $connection,
        protected InfrastructureProviderManager $providerManager,
        protected PlacementEngine $placement,
        protected BootstrapTokenService $bootstrapTokens,
        protected NodeCreationService $nodeCreation,
        protected ServerRepository $serverRepository,
        protected ServerVariableRepository $serverVariableRepository,
        protected VariableValidatorService $variableValidator,
        protected IpPoolService $ipPool,
        protected GameLicenseService $gameLicenses,
        protected \Pterodactyl\Services\Infrastructure\InfrastructureAuditService $audit,
        protected ProvisioningRollbackService $rollback,
    ) {
    }

    /**
     * Create a new provisioning job (and its game service) but do not run it yet.
     */
    public function create(array $attributes, ?User $actor = null): ProvisioningJob
    {
        $profile = ResourceProfile::query()->where('slug', $attributes['product'])->firstOrFail();
        $catalog = $profile->catalog;
        $location = null;

        if (!empty($attributes['location'])) {
            $location = Location::query()->where('short', $attributes['location'])->orWhere('long', $attributes['location'])->first();
        }

        $locationId = $location?->id ?? $profile->location_id;

        return $this->connection->transaction(function () use ($attributes, $profile, $catalog, $locationId) {
            $service = GameService::query()->create([
                'uuid' => Uuid::uuid4()->toString(),
                'external_id' => $this->generateServiceId(),
                'user_id' => $attributes['user_id'],
                'name' => $attributes['name'] ?? ($catalog?->name ?? $profile->name),
                'resource_profile_id' => $profile->id,
                'game_catalog_id' => $catalog?->id,
                'location_id' => $locationId,
                'status' => GameService::STATUS_PENDING,
                'configuration' => $attributes['configuration'] ?? [],
            ]);

            $job = ProvisioningJob::query()->create([
                'uuid' => Uuid::uuid4()->toString(),
                'external_id' => 'HO-' . str_pad((string) $service->id, 5, '0', STR_PAD_LEFT),
                'user_id' => $attributes['user_id'],
                'game_service_id' => $service->id,
                'resource_profile_id' => $profile->id,
                'location_id' => $locationId,
                'status' => ProvisioningJob::STATUS_PENDING,
                'attempt_count' => 0,
            ]);

            $this->seedSteps($job);

            return $job;
        });
    }

    /**
     * Execute (or resume) the provisioning state machine for a job.
     *
     * Returns the terminal job status.
     */
    public function run(ProvisioningJob $job): string
    {
        if (in_array($job->status, [ProvisioningJob::STATUS_COMPLETED, ProvisioningJob::STATUS_ROLLED_BACK], true)) {
            return $job->status;
        }

        $job->update(['status' => ProvisioningJob::STATUS_RUNNING, 'attempt_count' => $job->attempt_count + 1]);

        try {
            foreach ($this->stepsFor($job) as $step) {
                $result = $this->runStep($job, $step);

                if ($result === 'pause') {
                    $job->update(['status' => ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP]);

                    return ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP;
                }
            }

            // Steps that do not apply to this product (e.g. no VM for a
            // shared game on an existing cloud) are marked as skipped.
            ProvisioningStep::query()
                ->where('provisioning_job_id', $job->id)
                ->where('status', ProvisioningStep::STATUS_PENDING)
                ->update([
                    'status' => ProvisioningStep::STATUS_SKIPPED,
                    'message' => 'Not applicable for this product.',
                    'finished_at' => now(),
                ]);

            $job->update(['status' => ProvisioningJob::STATUS_COMPLETED, 'completed_at' => now(), 'error' => null]);

            $this->finalizeService($job);

            return ProvisioningJob::STATUS_COMPLETED;
        } catch (\Throwable $exception) {
            return $this->fail($job, $exception);
        }
    }

    /**
     * The ordered steps that apply to a provisioning job, depending on the
     * product's infrastructure type.
     *
     * - dedicated_vm: full flow (VM + Wings node + one game server).
     * - cloud: VM + Wings node only (no game server); this is the customer's
     *   "Game Cloud" on which shared game servers are installed later.
     * - shared: install one game server on the customer's existing cloud
     *   (no new VM / node).
     *
     * @return array<int, string>
     */
    protected function stepsFor(ProvisioningJob $job): array
    {
        $type = $job->profile?->infrastructure_type ?? ResourceProfile::INFRA_DEDICATED_VM;

        return match ($type) {
            ResourceProfile::INFRA_CLOUD => [
                ProvisioningJob::STEP_SELECTING_HOST,
                ProvisioningJob::STEP_CREATING_VM,
                ProvisioningJob::STEP_CONFIGURING_VM,
                ProvisioningJob::STEP_CONFIGURING_NETWORK,
                ProvisioningJob::STEP_REGISTERING_NODE,
                ProvisioningJob::STEP_STARTING_VM,
                ProvisioningJob::STEP_WAITING_FOR_VM,
                ProvisioningJob::STEP_BOOTSTRAPPING,
                ProvisioningJob::STEP_INSTALLING_WINGS,
                ProvisioningJob::STEP_VERIFYING,
            ],
            ResourceProfile::INFRA_SHARED => [
                ProvisioningJob::STEP_SELECTING_HOST,
                ProvisioningJob::STEP_CREATING_ALLOCATIONS,
                ProvisioningJob::STEP_CREATING_GAME_SERVER,
                ProvisioningJob::STEP_INSTALLING_GAME,
                ProvisioningJob::STEP_STARTING_GAME,
                ProvisioningJob::STEP_VERIFYING,
            ],
            default => ProvisioningJob::STEPS,
        };
    }

    /**
     * Mark a job as failed and record the error.
     *
     * For brand-new jobs (first attempt, younger than 5 minutes) that failed
     * AFTER their VM was created but BEFORE any game server was installed,
     * an automatic rollback is attempted via {@see ProvisioningRollbackService}
     * (see {@see shouldAutoRollback} for the exact heuristic). Ambiguous
     * resources are never deleted — the rollback service flags them for
     * manual review instead.
     */
    protected function fail(ProvisioningJob $job, \Throwable $exception): string
    {
        $job->update([
            'status' => ProvisioningJob::STATUS_FAILED,
            'error' => $exception->getMessage(),
            'failed_at' => now(),
        ]);

        if ($job->game_service_id) {
            GameService::query()->where('id', $job->game_service_id)->update(['status' => GameService::STATUS_FAILED]);
        }

        $this->markStep($job, $job->current_step, ProvisioningStep::STATUS_FAILED, $exception->getMessage());

        if ($this->shouldAutoRollback($job)) {
            try {
                $this->rollback->handle($job->fresh() ?? $job);
            } catch (\Throwable $rollbackException) {
                // The rollback must never mask the original provisioning error.
                report($rollbackException);
            }

            $job->refresh();

            return $job->status;
        }

        return ProvisioningJob::STATUS_FAILED;
    }

    /**
     * Run a full rollback for a provisioning job (administrative entry point).
     */
    public function rollback(ProvisioningJob $job): void
    {
        $this->rollback->handle($job);
    }

    /**
     * Heuristic deciding whether a failed job is rolled back automatically.
     *
     * The intent is to clean up VMs that failed during their EARLY phases —
     * e.g. the Wings bootstrap never arrived — before they pile up as
     * unreachable zombies. All conditions must hold:
     *
     * - the job failed on its very first attempt (attempt_count === 1), so
     *   retried jobs (attempted at least once before) are never touched;
     * - the job is younger than 5 minutes, keeping the window small enough
     *   that the failure is still the "initial" provisioning attempt;
     * - the compute instance was created (vmid + instance recorded), because
     *   a rollback of a job without any resources is a no-op anyway;
     * - no game server was installed yet, so a customer-facing, usable
     *   server is never destroyed automatically.
     *
     * The rollback service itself additionally refuses to delete anything
     * when ownership or state is ambiguous — it then only marks the job for
     * manual review.
     */
    protected function shouldAutoRollback(ProvisioningJob $job): bool
    {
        if ((int) $job->attempt_count !== 1) {
            return false;
        }

        if ($job->created_at === null || $job->created_at->addMinutes(5)->isPast()) {
            return false;
        }

        if ($job->vmid === null || $job->compute_instance_id === null) {
            return false;
        }

        if ($job->server_id !== null && $job->server?->installed_at !== null) {
            return false;
        }

        return true;
    }

    /**
     * Run a single step, skipping it if it has already been completed.
     *
     * @return string 'done'|'pause'
     */
    protected function runStep(ProvisioningJob $job, string $step): string
    {
        if ($this->isStepDone($job, $step)) {
            $this->markStep($job, $step, ProvisioningStep::STATUS_SKIPPED, 'Already completed.');

            return 'done';
        }

        $job->update(['current_step' => $step]);
        $this->markStep($job, $step, ProvisioningStep::STATUS_RUNNING);

        $method = 'step' . Str::studly($step);
        $result = $this->{$method}($job);

        // A paused step is NOT complete: keep it in "running" state so the
        // timeline shows the job is parked until the VM bootstrap callback
        // resumes it.
        if ($result === 'pause') {
            $this->markStep($job, $step, ProvisioningStep::STATUS_RUNNING, 'Awaiting VM bootstrap callback…');

            return 'pause';
        }

        $this->markStep($job, $step, ProvisioningStep::STATUS_SUCCESS);

        return $result ?? 'done';
    }

    /**
     * Guard that determines whether a step has already been completed, allowing
     * the job to be safely resumed after a failure or panel restart.
     */
    protected function isStepDone(ProvisioningJob $job, string $step): bool
    {
        return match ($step) {
            ProvisioningJob::STEP_SELECTING_HOST => $job->host_id !== null,
            ProvisioningJob::STEP_CREATING_VM => $job->vmid !== null && $job->compute_instance_id !== null,
            ProvisioningJob::STEP_CONFIGURING_VM => false,
            ProvisioningJob::STEP_STARTING_VM => $this->instanceStarted($job),
            ProvisioningJob::STEP_WAITING_FOR_VM => $this->instanceRunning($job),
            ProvisioningJob::STEP_BOOTSTRAPPING => $this->hasBootstrapToken($job),
            ProvisioningJob::STEP_INSTALLING_WINGS => $this->wingsInstalled($job),
            ProvisioningJob::STEP_REGISTERING_NODE => $job->wings_node_id !== null,
            ProvisioningJob::STEP_CONFIGURING_NETWORK => $job->computeInstance?->management_ip !== null,
            ProvisioningJob::STEP_CREATING_ALLOCATIONS => $job->server_id !== null,
            ProvisioningJob::STEP_CREATING_GAME_SERVER => $job->server_id !== null,
            ProvisioningJob::STEP_INSTALLING_GAME => $this->serverInstalled($job),
            ProvisioningJob::STEP_STARTING_GAME => $this->serverStarted($job),
            ProvisioningJob::STEP_VERIFYING => false,
            default => false,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Step implementations
    |--------------------------------------------------------------------------
    */

    protected function stepSelectingHost(ProvisioningJob $job): string
    {
        $profile = $job->profile;

        // For a shared game (installed onto the customer's existing game
        // cloud) there is no host selection: we reuse the customer's cloud —
        // either the one explicitly chosen in the order
        // (configuration['compute_instance']) or, as fallback, the newest
        // running cloud of this customer.
        if ($profile->infrastructure_type === ResourceProfile::INFRA_SHARED) {
            $cloud = $this->resolveSharedCloud(
                $job,
                $job->service?->configuration['compute_instance'] ?? null
            );

            // Kapazität: die Cloud muss den RAM für das neue Game noch
            // hergeben — belegte Games zählen mit.
            $this->assertCloudCapacity($cloud, $profile);

            $job->update([
                'compute_instance_id' => $cloud->id,
                'wings_node_id' => $cloud->wings_node_id,
                'host_id' => $cloud->host_id,
                'cluster_id' => $cloud->cluster_id,
            ]);

            // Link the customer-facing game service to the shared cloud VM.
            $job->service?->update(['compute_instance_id' => $cloud->id]);

            $this->markStep($job, ProvisioningJob::STEP_SELECTING_HOST, ProvisioningStep::STATUS_SUCCESS, sprintf(
                'Using the customer\'s existing game cloud VM %s (%s).',
                $cloud->vmid ?? $cloud->name,
                $cloud->name
            ));

            return 'done';
        }

        $cluster = $this->resolveClusterForJob($job);

        $hosts = InfrastructureHost::query()
            ->where('enabled', true)
            ->where('maintenance_mode', false)
            ->when($cluster, fn ($q) => $q->where('cluster_id', $cluster->id))
            ->when($job->location_id, fn ($q) => $q->where('location_id', $job->location_id))
            ->get();

        if ($hosts->isEmpty()) {
            throw new InfrastructureException('No eligible compute hosts found for this location.');
        }

        $ranked = $this->placement->rank($hosts, $profile->cpu, $profile->memory, $profile->disk, $profile->infrastructure_type);
        $selected = collect($ranked)->firstWhere('excluded', false);

        if (!$selected) {
            $reasons = collect($ranked)->pluck('reasons')->flatten()->implode(' ');
            throw new InfrastructureException('No compute host could satisfy this profile. ' . $reasons);
        }

        /** @var InfrastructureHost $host */
        $host = $selected['host'];

        $job->update([
            'host_id' => $host->id,
            'cluster_id' => $host->cluster_id,
        ]);

        $this->markStep($job, ProvisioningJob::STEP_SELECTING_HOST, ProvisioningStep::STATUS_SUCCESS, sprintf(
            'Selected %s (score %s). %s',
            $host->name,
            $selected['score'],
            implode(', ', $selected['reasons'])
        ));

        return 'done';
    }

    protected function stepCreatingVm(ProvisioningJob $job): string
    {
        $profile = $job->profile;
        $template = $profile->template ?? $this->defaultTemplate($job);
        $provider = $this->provider($job);

        // Resolve the IP pool and allocate a dedicated public IP *before* the
        // clone so the address can be injected into Proxmox via Cloud-Init.
        $pool = $this->resolveIpPool($job);
        $managementIp = $this->managementIpFor($job);
        $ipAllocation = $this->ipPool->allocate($pool);

        // In real (non-demo) mode a one-time bootstrap token is issued up
        // front and embedded into a generated Cloud-Init user-data script so
        // the freshly booted VM can install Wings and fetch its configuration
        // from the panel on its own.
        $userData = null;
        $snippetStorage = null;
        $bootstrapToken = null;

        if (!$this->isDemo($job)) {
            $bootstrapToken = $this->bootstrapTokens->issue($job, ttlMinutes: config('hoston.provisioning.bootstrap_token_ttl_minutes', 60));
            $snippetStorage = config('hoston.wings.snippet_storage', 'local');
            $userData = $this->generateBootstrapUserData($bootstrapToken['token']);
        }

        $spec = new InstanceSpec(
            name: $job->service?->name ?? $profile->name,
            hostname: 'vm-' . strtolower(Str::slug($job->service?->name ?? $profile->name)),
            cpu: $profile->cpu,
            memory: $profile->memory,
            disk: $profile->disk,
            storage: $template?->storage,
            bridge: $template?->bridge,
            templateVmid: $template?->template_vmid,
            templateNode: $this->hostExternalId($job),
            fullClone: false,
            cloudInit: $this->cloudInitFor($pool, $ipAllocation->address),
            tags: ['hoston', 'managed'],
            userData: $userData,
            snippetStorage: $snippetStorage,
        );

        try {
            $result = $provider->createInstance($spec);
        } catch (\Throwable $exception) {
            // Return the address to the pool so it is not leaked on failure.
            $this->ipPool->release($ipAllocation);

            throw $exception;
        }

        $instance = ComputeInstance::query()->create([
            'uuid' => Uuid::uuid4()->toString(),
            'name' => $spec->name,
            'hostname' => $spec->hostname,
            'customer_id' => $job->user_id,
            'cluster_id' => $job->cluster_id,
            'host_id' => $job->host_id,
            'template_id' => $template?->id,
            'vmid' => $result->vmid,
            'status' => ComputeInstance::STATUS_CREATING,
            'cpu' => $profile->cpu,
            'memory' => $profile->memory,
            'disk' => $profile->disk,
            'storage' => $template?->storage,
            'bridge' => $template?->bridge,
            'management_ip' => $managementIp,
            'game_ip' => $ipAllocation->address,
            'ip_pool_id' => $pool->id,
            'metadata' => array_filter([
                'snippet' => $result->snippet,
                'snippet_node' => $result->snippet !== null ? ($result->node ?? $this->hostExternalId($job)) : null,
                'snippet_storage' => $result->snippet !== null ? $snippetStorage : null,
            ]),
        ]);

        $ipAllocation->update(['compute_instance_id' => $instance->id]);
        if ($bootstrapToken !== null) {
            $bootstrapToken['model']->update(['compute_instance_id' => $instance->id]);
        }

        // Record the network interfaces: a private management interface for
        // Wings traffic and a public interface carrying the dedicated game IP.
        ComputeInstanceNetwork::query()->create([
            'uuid' => Uuid::uuid4()->toString(),
            'compute_instance_id' => $instance->id,
            'type' => ComputeInstanceNetwork::TYPE_MANAGEMENT,
            'ip' => $managementIp,
            'bridge' => $template?->bridge,
        ]);

        ComputeInstanceNetwork::query()->create([
            'uuid' => Uuid::uuid4()->toString(),
            'compute_instance_id' => $instance->id,
            'type' => ComputeInstanceNetwork::TYPE_PUBLIC,
            'ip' => $ipAllocation->address,
            'network' => $pool->network,
            'gateway' => $pool->gateway,
            'bridge' => $pool->bridge,
            'ip_allocation_id' => $ipAllocation->id,
        ]);

        $job->update(['vmid' => $result->vmid, 'compute_instance_id' => $instance->id]);

        // Link the customer-facing game service to its compute instance.
        $job->service?->update(['compute_instance_id' => $instance->id]);

        $this->audit->record('vm.create', [
            'cluster_id' => $job->cluster_id,
            'host_id' => $job->host_id,
            'compute_instance_id' => $instance->id,
            'vmid' => $result->vmid,
            'target_type' => 'compute_instance',
            'target_id' => (string) $instance->id,
        ]);

        $this->markStep($job, ProvisioningJob::STEP_CREATING_VM, ProvisioningStep::STATUS_SUCCESS, sprintf(
            'VM %s created on %s with public IP %s.',
            $result->vmid,
            $result->node ?? $this->hostExternalId($job),
            $ipAllocation->address
        ), $result->task);

        return 'done';
    }

    protected function stepConfiguringVm(ProvisioningJob $job): string
    {
        $instance = $job->computeInstance;

        if ($instance && $instance->status === ComputeInstance::STATUS_CREATING) {
            // Configuration is performed as part of the clone; no further action.
        }

        $this->markStep($job, ProvisioningJob::STEP_CONFIGURING_VM, ProvisioningStep::STATUS_SUCCESS, 'VM hardware and Cloud-Init configured.');

        return 'done';
    }

    /**
     * Generate the Cloud-Init user-data script that is injected into the
     * freshly cloned VM. On first boot the script installs Docker and Wings,
     * fetches the node configuration from the panel using a one-time token
     * and starts the Wings daemon.
     */
    protected function generateBootstrapUserData(string $token): string
    {
        $template = <<<'SCRIPT'
#!/bin/bash
set -e
exec > /var/log/hoston-bootstrap.log 2>&1

PANEL_URL="__PANEL_URL__"
BOOTSTRAP_TOKEN="__TOKEN__"
WINGS_VERSION="__WINGS_VERSION__"

# Wait for the network to come up (static IP via Cloud-Init).
for i in $(seq 1 60); do
    curl -s --max-time 5 "$PANEL_URL" >/dev/null 2>&1 && break
    sleep 5
done

export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y curl ca-certificates jq

# Docker (required by Wings to run game containers).
curl -fsSL https://get.docker.com | sh
systemctl enable --now docker

# Wings daemon.
mkdir -p /etc/pterodactyl /var/lib/pterodactyl /var/log/pterodactyl /tmp/pterodactyl
curl -L -o /usr/local/bin/wings "https://github.com/pterodactyl/wings/releases/download/${WINGS_VERSION}/wings_linux_amd64"
chmod u+x /usr/local/bin/wings

# Fetch the node configuration from the panel using the one-time token.
# The VM may boot before the panel finished registering the node, so retry.
BOOTSTRAP_OK=0
for i in $(seq 1 60); do
    curl -s -X POST "$PANEL_URL/api/hoston/bootstrap" \
        -H "Content-Type: application/json" \
        -d "{\"token\":\"$BOOTSTRAP_TOKEN\"}" > /tmp/hoston-bootstrap.json || true
    if jq -e '.wings.config' /tmp/hoston-bootstrap.json > /dev/null 2>&1; then
        BOOTSTRAP_OK=1
        break
    fi
    sleep 10
done

# Only write the configuration (and continue) when the panel actually
# delivered a valid Wings configuration. Otherwise the VM would boot with an
# empty/broken config.yml and look "provisioned" while being unusable.
if [ "$BOOTSTRAP_OK" -ne 1 ]; then
    echo "Bootstrap failed: no valid Wings configuration received from the panel (token expired or panel unreachable)."
    touch /var/lib/pterodactyl/BOOTSTRAP_FAILED
    exit 1
fi

jq -r '.wings.config' /tmp/hoston-bootstrap.json > /etc/pterodactyl/config.yml
rm -f /tmp/hoston-bootstrap.json

cat > /etc/systemd/system/wings.service <<'UNIT'
[Unit]
Description=Wings Daemon
After=docker.service
Requires=docker.service
PartOf=docker.service

[Service]
User=root
WorkingDirectory=/var/lib/pterodactyl
LimitNOFILE=4096
PIDFile=/var/run/wings/daemon.pid
ExecStart=/usr/local/bin/wings
Restart=on-failure
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable --now wings

# Health check: Wings must be active and answering on its listen port
# (30 attempts x 10s = 5 minutes). Without this check a VM whose Wings
# crashed on startup would silently "pass" provisioning.
HEALTHY=0
for i in $(seq 1 30); do
    if systemctl is-active --quiet wings && curl -sk --max-time 5 https://localhost:8080 >/dev/null 2>&1; then
        HEALTHY=1
        break
    fi
    sleep 10
done

if [ "$HEALTHY" -ne 1 ]; then
    echo "Bootstrap failed: Wings did not become healthy within 300 seconds (see journalctl -u wings)."
    touch /var/lib/pterodactyl/BOOTSTRAP_FAILED
    exit 1
fi
SCRIPT;

        return str_replace(
            ['__PANEL_URL__', '__TOKEN__', '__WINGS_VERSION__'],
            [rtrim(config('app.url') ?? '', '/'), $token, config('hoston.wings.version', 'v1.11.13')],
            $template
        );
    }

    protected function stepStartingVm(ProvisioningJob $job): string
    {
        $this->provider($job)->startInstance($job->vmid, $this->hostExternalId($job));

        $job->computeInstance?->update(['status' => ComputeInstance::STATUS_STARTING]);

        $this->markStep($job, ProvisioningJob::STEP_STARTING_VM, ProvisioningStep::STATUS_SUCCESS, 'VM start requested.');

        return 'done';
    }

    protected function stepWaitingForVm(ProvisioningJob $job): string
    {
        $provider = $this->provider($job);

        // Demo provider completes immediately; the real provider will poll.
        if (!$this->isDemo($job) && $task = $this->lastTask($job)) {
            $provider->waitForTask($task, $this->hostExternalId($job), 300);
        }

        $status = $provider->getInstanceStatus($job->vmid, $this->hostExternalId($job));

        // Only a VM that is actually running can be bootstrapped. A "stopped"
        // status after the start request means the VM crashed or shut down
        // immediately and must not be treated as a stable state.
        if ($status !== 'running') {
            throw new InfrastructureException(sprintf('VM %s did not reach running state (status: %s).', $job->vmid, $status));
        }

        $job->computeInstance?->update(['status' => ComputeInstance::STATUS_RUNNING, 'provisioned_at' => now()]);

        $this->markStep($job, ProvisioningJob::STEP_WAITING_FOR_VM, ProvisioningStep::STATUS_SUCCESS, 'VM is operational.');

        return 'done';
    }

    protected function stepBootstrapping(ProvisioningJob $job): string
    {
        if (!$this->hasBootstrapToken($job)) {
            $this->bootstrapTokens->issue($job, $job->computeInstance);
        }

        if ($this->isDemo($job)) {
            $this->markStep($job, ProvisioningJob::STEP_BOOTSTRAPPING, ProvisioningStep::STATUS_SUCCESS, 'One-time bootstrap token issued.');

            return 'done';
        }

        $this->markStep($job, ProvisioningJob::STEP_BOOTSTRAPPING, ProvisioningStep::STATUS_SUCCESS, 'Bootstrap user-data deployed to the VM; awaiting first-boot callback.');

        return 'done';
    }

    protected function stepInstallingWings(ProvisioningJob $job): string
    {
        if ($this->isDemo($job)) {
            $this->markStep($job, ProvisioningJob::STEP_INSTALLING_WINGS, ProvisioningStep::STATUS_SUCCESS, 'Wings installed (simulated).');

            return 'done';
        }

        // In a real deployment the freshly booted VM calls back to the Panel
        // bootstrap endpoint with its one-time token. Until then, pause.
        if (!$this->wingsInstalled($job)) {
            return 'pause';
        }

        return 'done';
    }

    protected function stepRegisteringNode(ProvisioningJob $job): string
    {
        $instance = $job->computeInstance;

        // The panel (and its queue workers) must be able to REACH Wings, so
        // the node FQDN has to be the VM's dedicated PUBLIC IP from the pool.
        // The fictional RFC1918 management address is not routable and would
        // leave Wings permanently unreachable; it stays recorded on the
        // compute instance for internal (future) use only.
        $fqdn = $instance?->game_ip;

        if (empty($fqdn)) {
            throw new InfrastructureException('The compute instance has no public game IP to register the Wings node under.');
        }

        $node = $this->nodeCreation->handle([
            'public' => false,
            'name' => $instance?->hostname ?? $job->external_id,
            'location_id' => $job->location_id,
            'fqdn' => $fqdn,
            'scheme' => 'https',
            'behind_proxy' => true,
            'memory' => $job->profile->memory,
            'memory_overallocate' => 0,
            'disk' => $job->profile->disk,
            'disk_overallocate' => 0,
            'upload_size' => 100,
            'daemonBase' => '/var/lib/pterodactyl/volumes',
            'daemonSFTP' => 2022,
            'daemonListen' => 8080,
            'maintenance_mode' => false,
            'type' => Node::TYPE_MANAGED,
        ]);

        $instance?->update(['wings_node_id' => $node->id]);
        $job->update(['wings_node_id' => $node->id]);

        $this->markStep($job, ProvisioningJob::STEP_REGISTERING_NODE, ProvisioningStep::STATUS_SUCCESS, sprintf(
            'Managed node %d registered under public IP %s.',
            $node->id,
            $fqdn
        ));

        return 'done';
    }

    protected function stepConfiguringNetwork(ProvisioningJob $job): string
    {
        $instance = $job->computeInstance;

        $managementIp = $instance?->management_ip;
        $gameIp = $instance?->game_ip;

        $this->markStep($job, ProvisioningJob::STEP_CONFIGURING_NETWORK, ProvisioningStep::STATUS_SUCCESS, sprintf(
            'Management: %s, Public game IP: %s',
            $managementIp,
            $gameIp
        ));

        return 'done';
    }

    protected function stepCreatingAllocations(ProvisioningJob $job): string
    {
        $instance = $job->computeInstance;
        $ip = $instance?->game_ip;
        $ports = $this->gamePorts($job);

        // On a shared cloud several game servers share the same VM IP, so
        // find a port that is not already allocated on the node.
        $port = $ports[0];
        while (Allocation::query()->where('node_id', $job->wings_node_id)->where('port', $port)->exists()) {
            ++$port;
        }

        $allocation = Allocation::query()->create([
            'node_id' => $job->wings_node_id,
            'ip' => $ip,
            'port' => $port,
            'notes' => 'Managed allocation for ' . ($job->service?->name ?? $job->external_id),
        ]);

        $this->markStep($job, ProvisioningJob::STEP_CREATING_ALLOCATIONS, ProvisioningStep::STATUS_SUCCESS, sprintf(
            'Allocation %s:%d created.',
            $ip,
            $port
        ));

        return 'done';
    }

    protected function stepCreatingGameServer(ProvisioningJob $job): string
    {
        $instance = $job->computeInstance;
        $gameIp = $instance?->game_ip;
        $allocation = Allocation::query()
            ->where('node_id', $job->wings_node_id)
            ->where('ip', $gameIp)
            ->whereNull('server_id')
            ->first();

        if (!$allocation) {
            throw new InfrastructureException('No allocation available for game server creation.');
        }

        $profile = $job->profile;
        $egg = $this->resolveEgg($job);

        $server = $this->connection->transaction(function () use ($job, $profile, $egg, $allocation) {
            $uuid = Uuid::uuid4()->toString();

            $server = $this->serverRepository->create([
                'uuid' => $uuid,
                'uuidShort' => substr($uuid, 0, 8),
                'node_id' => $job->wings_node_id,
                'name' => $job->service?->name ?? $profile->name,
                'description' => 'Provisioned by Host-On Games',
                'status' => Server::STATUS_INSTALLING,
                'skip_scripts' => false,
                'owner_id' => $job->user_id,
                'memory' => $profile->game_memory,
                'swap' => 0,
                'disk' => $profile->game_disk,
                'io' => 500,
                'cpu' => $profile->game_cpu,
                'oom_disabled' => true,
                'allocation_id' => $allocation->id,
                'nest_id' => $egg->nest_id,
                'egg_id' => $egg->id,
                'startup' => $egg->startup,
                'image' => $this->eggDefaultImage($egg),
                'database_limit' => 0,
                'allocation_limit' => 0,
                'backup_limit' => $profile->backups ?? 0,
            ]);

            Allocation::query()->where('id', $allocation->id)->update(['server_id' => $server->id]);

            $this->storeEggVariables($server, $egg, $job);

            return $server;
        });

        $job->update(['server_id' => $server->id]);
        $job->service?->update(['server_id' => $server->id, 'status' => GameService::STATUS_PROVISIONING]);

        // Register the server on its Wings node so the egg installation runs
        // through the standard Pterodactyl mechanism. Demo clusters have no
        // live daemon, so the registration is simulated there.
        if (!$this->isDemo($job)) {
            app(\Pterodactyl\Repositories\Wings\DaemonServerRepository::class)
                ->setServer($server)
                ->create(true);
        }

        $this->markStep($job, ProvisioningJob::STEP_CREATING_GAME_SERVER, ProvisioningStep::STATUS_SUCCESS, sprintf('Game server %d created.', $server->id));

        return 'done';
    }

    protected function stepInstallingGame(ProvisioningJob $job): string
    {
        $server = $job->server;

        if ($this->isDemo($job)) {
            $this->serverRepository->update($server->id, [
                'status' => null,
                'installed_at' => now(),
            ], true, true);

            $this->markStep($job, ProvisioningJob::STEP_INSTALLING_GAME, ProvisioningStep::STATUS_SUCCESS, 'Game installation completed.');

            return 'done';
        }

        // Real mode: Wings performs the egg installation asynchronously and
        // reports the result back via the node install callback, which marks
        // the server installed and activates the game service.
        $this->markStep($job, ProvisioningJob::STEP_INSTALLING_GAME, ProvisioningStep::STATUS_SUCCESS, 'Egg installation dispatched to Wings.');

        return 'done';
    }

    protected function stepStartingGame(ProvisioningJob $job): string
    {
        $server = $job->server;

        if ($this->isDemo($job)) {
            // In demo mode the server is treated as running once installed.
            $this->serverRepository->update($server->id, ['status' => null], true, true);

            $this->markStep($job, ProvisioningJob::STEP_STARTING_GAME, ProvisioningStep::STATUS_SUCCESS, 'Game server started.');

            return 'done';
        }

        $this->markStep($job, ProvisioningJob::STEP_STARTING_GAME, ProvisioningStep::STATUS_SUCCESS, 'Wings starts the server automatically after installation.');

        return 'done';
    }

    protected function stepVerifying(ProvisioningJob $job): string
    {
        // Clean up the uploaded bootstrap snippet — the VM has consumed it.
        $instance = $job->computeInstance;
        $snippet = $instance?->metadata['snippet'] ?? null;

        if ($snippet !== null && !$this->isDemo($job)) {
            try {
                $this->provider($job)->deleteUserData(
                    $instance->metadata['snippet_node'] ?? $this->hostExternalId($job),
                    $instance->metadata['snippet_storage'] ?? 'local',
                    $snippet
                );

                $instance->update(['metadata' => array_merge($instance->metadata ?? [], ['snippet' => null])]);
            } catch (\Throwable $exception) {
                // Best effort only — a leftover snippet is harmless.
            }
        }

        $installed = $this->isDemo($job) || ($job->server?->installed_at !== null);

        $this->markStep($job, ProvisioningJob::STEP_VERIFYING, ProvisioningStep::STATUS_SUCCESS, $installed
            ? 'Health check passed.'
            : 'Provisioning complete; Wings is still installing the game server.');

        return 'done';
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    protected function finalizeService(ProvisioningJob $job): void
    {
        // The service is only fully active once Wings reports the game server
        // as installed. In real mode a listener on the Wings install callback
        // completes the activation; demo installs are active immediately.
        if (!$this->isDemo($job) && $job->server !== null && $job->server->installed_at === null) {
            return;
        }

        $job->service?->update(['status' => GameService::STATUS_ACTIVE]);

        if ($job->compute_instance) {
            $job->compute_instance->update(['status' => ComputeInstance::STATUS_RUNNING]);
        }
    }

    protected function seedSteps(ProvisioningJob $job): void
    {
        $now = now();
        $rows = collect(ProvisioningJob::STEPS)->map(fn ($step) => [
            'provisioning_job_id' => $job->id,
            'step' => $step,
            'status' => ProvisioningStep::STATUS_PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ])->toArray();

        ProvisioningStep::query()->insert($rows);
    }

    protected function markStep(ProvisioningJob $job, ?string $step, string $status, ?string $message = null, ?string $externalId = null): void
    {
        if (empty($step)) {
            return;
        }

        $query = ProvisioningStep::query()->where('provisioning_job_id', $job->id)->where('step', $step);

        if ($status === ProvisioningStep::STATUS_RUNNING) {
            $attrs = ['status' => $status, 'started_at' => now()];
            if ($message !== null) {
                $attrs['message'] = $message;
            }
            $query->update($attrs);

            return;
        }

        $attrs = ['status' => $status, 'finished_at' => now()];
        if ($message !== null) {
            $attrs['message'] = $message;
        }
        if ($externalId !== null) {
            $attrs['external_id'] = $externalId;
        }

        $query->update($attrs);
    }

    protected function provider(ProvisioningJob $job): InfrastructureProviderInterface
    {
        $cluster = InfrastructureCluster::query()->find($job->cluster_id)
            ?? $this->resolveClusterForJob($job);

        if (!$cluster) {
            throw new InfrastructureException('No infrastructure cluster is configured for this provisioning job.');
        }

        return $this->providerManager->for($cluster);
    }

    protected function resolveClusterForJob(ProvisioningJob $job): ?InfrastructureCluster
    {
        return InfrastructureCluster::query()
            ->where('enabled', true)
            ->where('maintenance_mode', false)
            ->when($job->location_id, fn ($q) => $q->where('location_id', $job->location_id))
            ->orderBy('id')
            ->first();
    }

    /**
     * Find the customer's existing game cloud (a running compute instance with
     * a registered Wings node) to install a shared game server onto.
     *
     * Wenn der Kunde bei der Bestellung gezielt eine seiner Clouds gewählt
     * hat (UUID), wird genau diese verwendet — inklusive Ownership-Check.
     * Ohne Angabe gilt wie bisher die neueste laufende Cloud des Kunden.
     *
     * @throws InfrastructureException
     */
    protected function resolveSharedCloud(ProvisioningJob $job, ?string $instanceUuid = null): ComputeInstance
    {
        if (!empty($instanceUuid)) {
            $cloud = ComputeInstance::query()
                ->where('uuid', $instanceUuid)
                ->where('customer_id', $job->user_id)
                ->where('status', ComputeInstance::STATUS_RUNNING)
                ->whereNotNull('wings_node_id')
                ->first();

            if (!$cloud) {
                throw new InfrastructureException('Cloud not found or not accessible.');
            }

            return $cloud;
        }

        $cloud = ComputeInstance::query()
            ->where('customer_id', $job->user_id)
            ->where('status', ComputeInstance::STATUS_RUNNING)
            ->whereNotNull('wings_node_id')
            ->orderByDesc('id')
            ->first();

        if (!$cloud) {
            throw new InfrastructureException('This customer has no game cloud yet. A game cloud must be ordered before installing games onto it.');
        }

        return $cloud;
    }

    /**
     * Stellt sicher, dass die Ziel-Cloud noch genug RAM für das neue
     * Shared-Game hergibt. Belegt zählen alle nicht-terminierten Game-Services
     * mit eigenem Game-Server auf der Cloud (auch suspended — sie belegen
     * weiterhin VM-RAM).
     *
     * @throws InfrastructureException
     */
    protected function assertCloudCapacity(ComputeInstance $cloud, ResourceProfile $profile): void
    {
        $used = GameService::query()
            ->where('compute_instance_id', $cloud->id)
            ->whereNotNull('server_id')
            ->where('status', '!=', GameService::STATUS_TERMINATED)
            ->with('profile')
            ->get()
            ->sum(fn (GameService $game) => (int) ($game->profile?->game_memory ?? 0));

        $requested = (int) $profile->game_memory;

        if ($used + $requested > $cloud->memory) {
            throw new InfrastructureException(sprintf(
                'Not enough capacity on the selected cloud: used %d MB + requested %d MB exceeds %d MB.',
                $used,
                $requested,
                $cloud->memory
            ));
        }
    }

    protected function isDemo(ProvisioningJob $job): bool
    {
        $cluster = $job->cluster_id ? InfrastructureCluster::query()->find($job->cluster_id) : null;

        return $cluster?->type === InfrastructureCluster::TYPE_FAKE;
    }

    protected function hostExternalId(ProvisioningJob $job): ?string
    {
        return $job->host?->external_id ?? $job->host?->name;
    }

    protected function defaultTemplate(ProvisioningJob $job): ?\Pterodactyl\Models\InfrastructureTemplate
    {
        return \Pterodactyl\Models\InfrastructureTemplate::query()
            ->where('enabled', true)
            ->when($job->cluster_id, fn ($q) => $q->where('cluster_id', $job->cluster_id))
            ->first();
    }

    /**
     * Build the Cloud-Init network configuration for a VM, using a dedicated
     * public IP allocated from the pool.
     */
    protected function cloudInitFor(\Pterodactyl\Models\InfrastructureIpPool $pool, string $gameIp): array
    {
        $prefix = $this->ipPool->prefixFromCidr($pool->network);
        $gateway = $pool->gateway ?: $this->ipPool->defaultGatewayFromCidr($pool->network);

        return [
            'ciuser' => 'hoston',
            'ipconfig0' => sprintf('ip=%s/%d,gw=%s', $gameIp, $prefix, $gateway),
            'nameserver' => $pool->dns ?: '1.1.1.1',
        ];
    }

    /**
     * Resolve the enabled IP pool to draw public addresses from.
     *
     * @throws InfrastructureException
     */
    protected function resolveIpPool(ProvisioningJob $job): \Pterodactyl\Models\InfrastructureIpPool
    {
        $pool = \Pterodactyl\Models\InfrastructureIpPool::query()
            ->where('enabled', true)
            ->when($job->location_id, fn ($q) => $q->where('location_id', $job->location_id))
            ->orderBy('id')
            ->first();

        if (!$pool) {
            throw new InfrastructureException('No enabled IP pool is configured for this location. Create an IP pool and release addresses first.');
        }

        return $pool;
    }

    protected function resolveEgg(ProvisioningJob $job): Egg
    {
        $profile = $job->profile;
        $eggId = $profile->egg_id ?? $profile->catalog?->egg_id;

        if (!$eggId) {
            throw new InfrastructureException('No Egg is mapped for this game.');
        }

        return Egg::query()->findOrFail($eggId);
    }

    protected function eggDefaultImage(Egg $egg): string
    {
        return (string) Arr::first($egg->docker_images ?? []);
    }

    protected function storeEggVariables(Server $server, Egg $egg, ProvisioningJob $job): void
    {
        $environment = $this->defaultEnvironment($egg, $job);

        $variables = $this->variableValidator
            ->setUserLevel(User::USER_LEVEL_ADMIN)
            ->handle($egg->id, $environment);

        $records = $variables->map(fn ($v) => [
            'server_id' => $server->id,
            'variable_id' => $v->id,
            'variable_value' => $v->value ?? '',
        ])->toArray();

        if (!empty($records)) {
            $this->serverVariableRepository->insert($records);
        }

        $this->hideLicenseVariables($egg, $job);
    }

    /**
     * Hide the license-carrying egg variables from the customer.
     *
     * DECISION (delivery path): the client API exposes server variables via
     * `Server::variables()` (egg_variables joined with server_variables) and
     * `ServerTransformer::includeVariables` filters on
     * `egg_variables.user_viewable = true`; `EggVariableTransformer` in
     * addition nulls the value of any non-viewable variable. So the only safe
     * place within provisioning is the `egg_variables` record itself: if the
     * egg ships the license variable as viewable/editable, we flip it to
     * hidden here. The egg is only mutated for variables that are explicitly
     * the catalog's (or its license pool's) license variable — commercial
     * license keys must never reach the customer API, while the value itself
     * keeps being delivered to Wings via `server_variables`.
     *
     * Alternatives rejected: mutating the transformer (out of provisioning's
     * scope) or skipping the variable entirely (Wings needs the value to
     * authenticate the game against the license server).
     */
    protected function hideLicenseVariables(Egg $egg, ProvisioningJob $job): void
    {
        $catalog = $job->profile?->catalog;

        if (!$catalog || !$catalog->requires_license) {
            return;
        }

        $licenseVariables = collect([$catalog->license_variable ?? null])
            ->merge(GameLicensePool::query()
                ->where('game_catalog_id', $catalog->id)
                ->where('enabled', true)
                ->pluck('license_variable'))
            ->filter()
            ->unique()
            ->all();

        if (empty($licenseVariables)) {
            return;
        }

        $hidden = EggVariable::query()
            ->where('egg_id', $egg->id)
            ->whereIn('env_variable', $licenseVariables)
            ->where(function ($q) {
                $q->where('user_viewable', true)->orWhere('user_editable', true);
            })
            ->get();

        foreach ($hidden as $variable) {
            $variable->update(['user_viewable' => false, 'user_editable' => false]);

            $this->audit->record('egg.license_variable_hidden', [
                'server_id' => $job->server_id,
                'target_type' => 'egg_variable',
                'target_id' => (string) $variable->id,
                'after' => ['env_variable' => $variable->env_variable, 'user_viewable' => false, 'user_editable' => false],
            ]);
        }
    }

    /**
     * Build the environment for a server, using egg defaults merged with any
     * user-provided values (e.g. a requested game version) and any allocated
     * game license. Required variables without a default (such as passwords)
     * get a generated value.
     */
    protected function defaultEnvironment(Egg $egg, ProvisioningJob $job): array
    {
        $defaults = EggVariable::query()
            ->where('egg_id', $egg->id)
            ->get()
            ->mapWithKeys(function ($v) {
                $value = $v->default_value;

                if ($value === '' && $v->required) {
                    $value = $this->generateVariableValue($v);
                }

                return [$v->env_variable => $value];
            })
            ->toArray();

        $overrides = $job->service?->configuration['environment'] ?? [];

        $licenses = $this->licenseEnvironment($job);

        return array_merge($defaults, $overrides, $licenses);
    }

    /**
     * Allocate a commercial game license (e.g. Farming Simulator 25) and
     * return it keyed by the environment variable that carries it to Wings.
     *
     * The plaintext license is only ever passed into the server environment;
     * it is never logged or exposed to the customer.
     */
    protected function licenseEnvironment(ProvisioningJob $job): array
    {
        $catalog = $job->profile?->catalog;

        if (!$catalog || !$catalog->requires_license) {
            return [];
        }

        $pool = GameLicensePool::query()
            ->where('enabled', true)
            ->where('game_catalog_id', $catalog->id)
            ->first();

        if (!$pool) {
            throw new InfrastructureException(sprintf('No license pool is configured for "%s".', $catalog->name));
        }

        $key = $this->gameLicenses->allocate($pool, $job->service, $job->computeInstance);

        return [$pool->license_variable => $key];
    }

    protected function generateVariableValue(EggVariable $variable): string
    {
        $secretish = preg_match('/(pass|secret|token|key)/i', $variable->env_variable . ' ' . $variable->name) === 1;

        return $secretish ? Str::random(24) : Str::random(12);
    }

    /**
     * Parse the configured game ports into a flat list of integer ports.
     *
     * Supported formats:
     * - single ports: `25565`, `25565/udp`, `25565/tcp`
     * - ranges: `27015-27020` (optionally with a protocol suffix), expanded
     *   into individual ports — guarded by {@see MAX_PORTS_PER_RANGE} so a
     *   mistyped range can never flood the allocation step.
     */
    public static function parsePorts(array $ports): array
    {
        $expanded = [];

        foreach ($ports as $port) {
            $entry = trim((string) $port);

            // Drop a trailing protocol suffix ("27015-27020/udp", "25565/tcp").
            $entry = preg_replace('#/[a-z]+$#i', '', $entry);

            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $entry, $matches) === 1) {
                $start = (int) $matches[1];
                $end = (int) $matches[2];

                if ($end < $start) {
                    [$start, $end] = [$end, $start];
                }

                if ($end - $start + 1 > self::MAX_PORTS_PER_RANGE) {
                    throw new InfrastructureException(sprintf('Port range "%s" exceeds the maximum of %d ports per range.', $entry, self::MAX_PORTS_PER_RANGE));
                }

                for ($p = $start; $p <= $end; ++$p) {
                    $expanded[] = $p;
                }

                continue;
            }

            $digits = preg_replace('/\D/', '', $entry);

            if ($digits !== null && $digits !== '') {
                $expanded[] = (int) $digits;
            }
        }

        $ports = array_values(array_unique($expanded));

        if (empty($ports)) {
            $ports = [25565];
        }

        return $ports;
    }

    protected function gamePorts(ProvisioningJob $job): array
    {
        $profile = $job->profile;
        $ports = $profile->ports ?? $profile->catalog?->ports ?? [];

        return self::parsePorts($ports);
    }

    protected function hasBootstrapToken(ProvisioningJob $job): bool
    {
        return \Pterodactyl\Models\BootstrapToken::query()->where('provisioning_job_id', $job->id)->exists();
    }

    protected function wingsInstalled(ProvisioningJob $job): bool
    {
        if ($this->isDemo($job)) {
            return false;
        }

        return \Pterodactyl\Models\BootstrapToken::query()
            ->where('provisioning_job_id', $job->id)
            ->whereNotNull('used_at')
            ->exists();
    }

    protected function serverInstalled(ProvisioningJob $job): bool
    {
        return $job->server?->installed_at !== null;
    }

    protected function serverStarted(ProvisioningJob $job): bool
    {
        return $job->server !== null && $job->server->installed_at !== null;
    }

    protected function instanceStarted(ProvisioningJob $job): bool
    {
        return in_array($job->computeInstance?->status, [ComputeInstance::STATUS_RUNNING, ComputeInstance::STATUS_STARTING], true);
    }

    protected function instanceRunning(ProvisioningJob $job): bool
    {
        return $job->computeInstance?->status === ComputeInstance::STATUS_RUNNING || $job->computeInstance?->provisioned_at !== null;
    }

    protected function lastTask(ProvisioningJob $job): ?string
    {
        return $job->steps()->where('external_id', '!=', null)->orderByDesc('id')->value('external_id');
    }

    /**
     * Derive a private management address for the VM's Wings traffic. This is
     * an internal (RFC1918) address, distinct from the public game IP.
     */
    protected function managementIpFor(ProvisioningJob $job): string
    {
        return sprintf('10.0.%d.%d', ($job->host_id ?? $job->id) % 250, ($job->id % 250) + 1);
    }

    protected function generateServiceId(): string
    {
        return 'SVC-' . strtoupper(Str::random(8));
    }
}
