<?php

namespace Pterodactyl\Services\Infrastructure\Provisioning;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Services\Nodes\NodeDeletionService;
use Pterodactyl\Services\Infrastructure\IpPoolService;
use Pterodactyl\Services\Servers\ServerDeletionService;
use Pterodactyl\Services\Infrastructure\GameLicenseService;
use Pterodactyl\Exceptions\Service\HasActiveServersException;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Services\Infrastructure\InfrastructureAuditService;
use Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface;

/**
 * Rolls back the resources created by a failed provisioning job, in reverse
 * order of creation:
 *
 * ```text
 * game server -> Wings node -> Proxmox VM -> IP allocation
 * ```
 *
 * SAFETY RULE: resources whose ownership or state is ambiguous are NEVER
 * deleted automatically. If any ambiguity is detected (missing VMID, VMID /
 * compute instance mismatch, instance owned by another customer) the whole
 * rollback is aborted and the job is marked `failed` with an explicit
 * "manual review required" error plus an audit entry. In doubt, flag — never
 * destroy.
 *
 * The rollback is progressive: each completed phase is recorded in the job's
 * `rollback_state` column (`server`, `node`, `vm`, `ip`, `complete`) so a
 * partially completed rollback can be observed and safely retried.
 */
class ProvisioningRollbackService
{
    public function __construct(
        protected ServerDeletionService $serverDeletion,
        protected NodeDeletionService $nodeDeletion,
        protected IpPoolService $ipPool,
        protected GameLicenseService $gameLicenses,
        protected \Pterodactyl\Services\Infrastructure\InfrastructureProviderManager $providerManager,
        protected InfrastructureAuditService $audit,
    ) {
    }

    /**
     * Roll back every resource created for the given provisioning job.
     *
     * Completed or already rolled back jobs are silently ignored. If a phase
     * throws, the job is marked `failed` with a descriptive error and the
     * last completed phase stays visible in `rollback_state`.
     */
    public function handle(ProvisioningJob $job): void
    {
        if (in_array($job->status, [ProvisioningJob::STATUS_COMPLETED, ProvisioningJob::STATUS_ROLLED_BACK], true)) {
            return;
        }

        $job->update(['status' => ProvisioningJob::STATUS_ROLLING_BACK, 'rollback_state' => null]);

        // Ownership / state validation happens BEFORE anything is deleted:
        // an ambiguous rollback must not even partially destroy resources.
        $reasons = $this->ambiguityReasons($job);

        if (!empty($reasons)) {
            $error = 'Rollback aborted, manual review required: ' . implode('; ', $reasons);

            $this->audit->failure('provisioning.rollback', [
                'cluster_id' => $job->cluster_id,
                'host_id' => $job->host_id,
                'compute_instance_id' => $job->compute_instance_id,
                'node_id' => $job->wings_node_id,
                'server_id' => $job->server_id,
                'vmid' => $job->vmid,
                'target_type' => 'provisioning_job',
                'target_id' => (string) $job->id,
            ], $error);

            $job->update(['status' => ProvisioningJob::STATUS_FAILED, 'error' => $error, 'failed_at' => now()]);

            return;
        }

        try {
            $this->rollbackServer($job);
            $this->rollbackNode($job);
            $this->rollbackVm($job);
            $this->rollbackIp($job);
            $this->rollbackLicense($job);
        } catch (\Throwable $exception) {
            $error = sprintf('Rollback failed at phase "%s": %s', $job->rollback_state ?? 'start', $exception->getMessage());

            $this->audit->failure('provisioning.rollback', [
                'cluster_id' => $job->cluster_id,
                'compute_instance_id' => $job->compute_instance_id,
                'node_id' => $job->wings_node_id,
                'server_id' => $job->server_id,
                'vmid' => $job->vmid,
                'target_type' => 'provisioning_job',
                'target_id' => (string) $job->id,
            ], $error);

            $job->update(['status' => ProvisioningJob::STATUS_FAILED, 'error' => $error, 'failed_at' => now()]);

            return;
        }

        $job->update(['status' => ProvisioningJob::STATUS_ROLLED_BACK, 'rollback_state' => 'complete']);

        $this->audit->record('provisioning.rollback', [
            'cluster_id' => $job->cluster_id,
            'host_id' => $job->host_id,
            'compute_instance_id' => $job->compute_instance_id,
            'node_id' => $job->wings_node_id,
            'server_id' => $job->server_id,
            'vmid' => $job->vmid,
            'target_type' => 'provisioning_job',
            'target_id' => (string) $job->id,
        ]);
    }

    /**
     * Detect ownership / state ambiguities that forbid an automatic rollback.
     *
     * @return string[] human readable reasons (empty when unambiguous)
     */
    protected function ambiguityReasons(ProvisioningJob $job): array
    {
        $reasons = [];

        $server = $job->server_id !== null ? Server::query()->find($job->server_id) : null;

        if ($server !== null && $job->wings_node_id !== null && (int) $server->node_id !== (int) $job->wings_node_id) {
            $reasons[] = sprintf(
                'server %d is attached to node %d but the job recorded node %s',
                $server->id,
                $server->node_id,
                $job->wings_node_id
            );
        }

        // The VM is only unambiguous when the job's VMID, the compute
        // instance record and the instance owner all agree.
        if ($job->vmid !== null || $job->compute_instance_id !== null) {
            $instance = $job->computeInstance;

            if ($job->vmid === null || $job->compute_instance_id === null) {
                $reasons[] = 'VMID and compute instance reference do not match up (VMID missing, ownership unclear)';
            } elseif ($instance === null) {
                $reasons[] = sprintf('compute instance %d does not exist', $job->compute_instance_id);
            } elseif ($instance->vmid === null || (string) $instance->vmid !== (string) $job->vmid) {
                $reasons[] = sprintf(
                    'compute instance %d records VMID "%s" but the job recorded "%s"',
                    $instance->id,
                    $instance->vmid,
                    $job->vmid
                );
            } elseif ($instance->customer_id !== null && (int) $instance->customer_id !== (int) $job->user_id) {
                $reasons[] = sprintf(
                    'compute instance %d is owned by customer %d, not by the job customer %d',
                    $instance->id,
                    $instance->customer_id,
                    $job->user_id
                );
            }
        }

        return $reasons;
    }

    /**
     * Phase 1: delete the Pterodactyl game server (forced, ignoring daemon
     * errors — the daemon may not exist yet during early provisioning).
     */
    protected function rollbackServer(ProvisioningJob $job): void
    {
        $server = $job->server_id !== null ? Server::query()->find($job->server_id) : null;

        if ($server !== null) {
            // Audit BEFORE the deletion: the audit log references the server
            // row via a foreign key, which would fail once the row is gone.
            $this->audit->record('provisioning.rollback.server', [
                'node_id' => $server->node_id,
                'server_id' => $server->id,
                'target_type' => 'server',
                'target_id' => (string) $server->id,
            ]);

            $this->serverDeletion->withForce()->handle($server);
        }

        $job->update(['rollback_state' => 'server']);
    }

    /**
     * Phase 2: delete the managed Wings node from the panel. The node is a
     * panel-only record — deleting it never touches the hypervisor.
     */
    protected function rollbackNode(ProvisioningJob $job): void
    {
        $node = $job->wings_node_id !== null ? Node::query()->find($job->wings_node_id) : null;

        if ($node !== null) {
            // Audit BEFORE the deletion (see rollbackServer).
            $this->audit->record('provisioning.rollback.node', [
                'node_id' => $node->id,
                'target_type' => 'node',
                'target_id' => (string) $node->id,
            ]);

            try {
                $this->nodeDeletion->handle($node);
            } catch (HasActiveServersException $exception) {
                // Other servers (e.g. shared games on the customer's cloud)
                // still reference this node; leave it in place and flag it.
                report($exception);
            }
        }

        $job->update(['rollback_state' => 'node']);
    }

    /**
     * Phase 3: delete the Proxmox VM — only ever the VMID recorded on OUR
     * compute instance, which was created by provisioning and stored in our
     * database (same safety rule as the lifecycle termination).
     */
    protected function rollbackVm(ProvisioningJob $job): void
    {
        $instance = $job->computeInstance;

        if ($instance !== null && !empty($instance->vmid)) {
            $this->provider($instance)->deleteInstance(
                $instance->vmid,
                $instance->host?->external_id ?? $instance->host?->name
            );

            $instance->update([
                'status' => ComputeInstance::STATUS_TERMINATED,
                'terminated_at' => now(),
                'wings_node_id' => null,
            ]);

            $this->audit->record('provisioning.rollback.vm', [
                'cluster_id' => $job->cluster_id,
                'host_id' => $job->host_id,
                'compute_instance_id' => $instance->id,
                'vmid' => $instance->vmid,
                'target_type' => 'compute_instance',
                'target_id' => (string) $instance->id,
            ]);
        }

        $job->update(['rollback_state' => 'vm']);
    }

    /**
     * Phase 4: release the dedicated public IP allocation back into the pool.
     */
    protected function rollbackIp(ProvisioningJob $job): void
    {
        $instance = $job->computeInstance;

        if ($instance !== null) {
            $this->ipPool->releaseForInstance($instance);

            $this->audit->record('provisioning.rollback.ip', [
                'compute_instance_id' => $instance->id,
                'vmid' => $instance->vmid,
                'target_type' => 'compute_instance',
                'target_id' => (string) $instance->id,
            ]);
        }

        $job->update(['rollback_state' => 'ip']);
    }

    /**
     * Best-effort: return an allocated commercial game license to its pool so
     * a rollback does not leak licenses.
     */
    protected function rollbackLicense(ProvisioningJob $job): void
    {
        if ($job->service !== null) {
            $this->gameLicenses->releaseForService($job->service);
        }
    }

    protected function provider(ComputeInstance $instance): InfrastructureProviderInterface
    {
        $cluster = $instance->cluster;

        if (!$cluster) {
            throw new InfrastructureException('This compute instance is not associated with an infrastructure cluster.');
        }

        return $this->providerManager->for($cluster);
    }
}
