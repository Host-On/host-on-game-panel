<?php

namespace Pterodactyl\Services\Infrastructure\Proxmox;

use Pterodactyl\Services\Infrastructure\Objects\HostMetrics;
use Pterodactyl\Services\Infrastructure\Objects\HostSummary;
use Pterodactyl\Services\Infrastructure\Objects\InstanceSpec;
use Pterodactyl\Services\Infrastructure\Objects\InstanceResult;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface;

/**
 * Native Proxmox VE provider implementation.
 *
 * This implementation talks to the Proxmox REST API directly. It never shells
 * out to `qm` or any other local binary. It is intended to be used with QEMU/KVM
 * guests cloned from Cloud-Init enabled templates.
 */
class ProxmoxInfrastructureProvider implements InfrastructureProviderInterface
{
    public function __construct(protected ProxmoxClient $client)
    {
    }

    public function testConnection(): void
    {
        // Any authenticated call that requires at least read access verifies the
        // connection. The /nodes endpoint requires Sys.Audit / permissions that
        // any scoped token should have.
        $this->client->get('nodes');
    }

    public function getNodes(): array
    {
        $data = $this->client->get('nodes');

        $nodes = [];
        foreach ($data['data'] ?? [] as $node) {
            $nodeName = (string) ($node['node'] ?? '');

            // `maxdisk` is only the node's root filesystem. Prefer the real
            // capacity of the node's storage pools (e.g. local-zfs), falling
            // back to the root filesystem when storage info is unavailable.
            $maxDisk = (int) round(((int) ($node['maxdisk'] ?? 0)) / 1024 / 1024 / 1024);

            try {
                $storage = $this->client->get(sprintf('nodes/%s/storage', $nodeName));
                $poolDisk = 0;
                foreach ($storage['data'] ?? [] as $entry) {
                    $poolDisk = max($poolDisk, (int) round(((int) ($entry['total'] ?? 0)) / 1024 / 1024 / 1024));
                }
                if ($poolDisk > 0) {
                    $maxDisk = $poolDisk;
                }
            } catch (InfrastructureException) {
                // Storage enumeration may be denied for the token; keep maxdisk.
            }

            $nodes[] = new HostSummary(
                name: $nodeName,
                status: (string) ($node['status'] ?? 'unknown'),
                cpu: (int) ($node['maxcpu'] ?? 0),
                maxMemory: (int) round(((int) ($node['maxmem'] ?? 0)) / 1024 / 1024),
                maxDisk: $maxDisk,
            );
        }

        return $nodes;
    }

    public function getNextVmId(): int
    {
        $data = $this->client->get('cluster/nextid');

        return (int) ($data['data'] ?? 0);
    }

    /**
     * Upload a Cloud-Init user-data snippet to a node's storage and reference
     * it via `cicustom`. Returns the volume identifier (e.g. local:snippets/x.yml).
     */
    public function uploadUserData(string $node, string $storage, string $name, string $content): string
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $response = $this->client->postMultipart(
            sprintf('nodes/%s/storage/%s/upload', $node, $storage),
            [
                ['name' => 'content', 'contents' => 'snippets'],
                ['name' => 'filename', 'contents' => $name],
                ['name' => 'file', 'contents' => $stream, 'filename' => $name],
            ]
        );

        $task = (string) ($response['data'] ?? '');
        if ($task !== '') {
            $this->waitForTask($task, $node, 60);
        }

        return sprintf('%s:snippets/%s', $storage, $name);
    }

    /**
     * Delete a storage volume (e.g. an uploaded user-data snippet).
     */
    public function deleteUserData(string $node, string $storage, string $volume): void
    {
        $this->client->delete(sprintf('nodes/%s/storage/%s/content/%s', $node, $storage, urlencode($volume)));
    }

    public function createInstance(InstanceSpec $spec): InstanceResult
    {
        $node = $spec->templateNode ?? $this->firstOnlineNode();

        if (empty($spec->templateVmid)) {
            throw new InfrastructureException('No template VMID was provided for the clone.');
        }

        // Reserve the next free VMID up front and use the SAME id for the
        // clone request and every subsequent operation. Never derive the id
        // from a second API call — that could point at a different VM.
        $vmid = $this->getNextVmId();
        if ($vmid <= 0) {
            throw new InfrastructureException('Proxmox did not return a usable next free VMID.');
        }

        // Upload the Cloud-Init bootstrap user-data (if any) before cloning so
        // `cicustom` can reference it during configuration.
        $snippet = null;
        if ($spec->userData !== null) {
            $snippet = $this->uploadUserData(
                $node,
                $spec->snippetStorage ?? 'local',
                sprintf('hoston-%s.yml', $vmid),
                $spec->userData
            );
        }

        try {
            $response = $this->client->post(sprintf('nodes/%s/qemu/%d/clone', $node, $spec->templateVmid), [
                'newid' => $vmid,
                'name' => $spec->name,
                'full' => $spec->fullClone ? 1 : 0,
                'target' => $node,
                'storage' => $spec->storage,
            ]);

            $task = (string) ($response['data'] ?? '');

            // Wait for the clone task to finish BEFORE applying the hardware
            // configuration: config/resize calls against a VM that is still
            // cloning fail (or silently operate on stale state).
            if ($task !== '') {
                $this->waitForTask($task, $node, 600);
            }

            // Apply the desired hardware configuration and Cloud-Init settings.
            $this->configure((string) $vmid, $node, $spec, $snippet);
        } catch (\Throwable $exception) {
            // Do not leak the uploaded snippet if the clone or config failed.
            if ($snippet !== null) {
                try {
                    $this->deleteUserData($node, $spec->snippetStorage ?? 'local', $snippet);
                } catch (\Throwable) {
                    // Best effort only.
                }
            }

            throw $exception;
        }

        return new InstanceResult(vmid: (string) $vmid, task: $task, node: $node, snippet: $snippet);
    }

    /**
     * Configure a freshly cloned instance (name, CPU, memory, network, disk).
     */
    protected function configure(string $vmid, string $node, InstanceSpec $spec, ?string $snippet = null): void
    {
        $config = [
            'name' => $spec->name,
            'hostname' => $spec->hostname,
            'cores' => $spec->cpu,
            'sockets' => 1,
            'memory' => $spec->memory,
        ];

        if (!empty($spec->bridge)) {
            $config['net0'] = sprintf('virtio,bridge=%s', $spec->bridge);
        }

        if ($snippet !== null) {
            // Custom user-data: the VM's bootstrap script runs on first boot.
            $config['cicustom'] = sprintf('user=%s', $snippet);
        }

        $this->client->put(sprintf('nodes/%s/qemu/%s/config', $node, $vmid), $config);

        // Resize the root disk of the NEWLY cloned VM only. The disk name is
        // discovered from the VM config so templates with any disk layout
        // work; this never touches any other VM.
        if ($spec->disk > 0) {
            $disk = $this->findRootDisk($vmid, $node);
            if ($disk !== null) {
                $this->client->put(sprintf('nodes/%s/qemu/%s/resize', $node, $vmid), [
                    'disk' => $disk,
                    'size' => sprintf('%dG', $spec->disk),
                ]);
            }
        }

        if (!empty($spec->cloudInit)) {
            $this->client->put(sprintf('nodes/%s/qemu/%s/config', $node, $vmid), $spec->cloudInit);
        }
    }

    /**
     * Find the first disk device (e.g. scsi0/virtio0/sata0/ide0) of a VM.
     *
     * @param array|null $config pre-fetched VM config data (avoids a second
     *                           API call when the caller already read it)
     */
    protected function findRootDisk(string $vmid, string $node, ?array $config = null): ?string
    {
        if ($config === null) {
            $config = $this->client->get(sprintf('nodes/%s/qemu/%s/config', $node, $vmid))['data'] ?? [];
        }

        foreach (array_keys($config) as $key) {
            if (preg_match('/^(scsi|virtio|sata|ide)\d+$/', (string) $key) === 1) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Poll a Proxmox task for up to $timeout seconds. Unlike {@see waitForTask}
     * this does NOT fail on timeout — it is used for tasks whose completion is
     * checked opportunistically (e.g. VM start) while a task ending with a
     * non-OK exit status still throws.
     *
     * @throws InfrastructureException
     */
    protected function pollTask(string $task, string $node, int $timeout): void
    {
        $start = time();

        while (time() - $start < $timeout) {
            $data = $this->client->get(sprintf('nodes/%s/tasks/%s/status', $node, urlencode($task)));

            $status = (string) ($data['data']['status'] ?? 'running');

            if ($status === 'stopped') {
                $exit = (string) ($data['data']['exitstatus'] ?? 'unknown');

                if ($exit !== 'OK') {
                    throw new InfrastructureException(sprintf('Proxmox task %s finished with status "%s".', $task, $exit));
                }

                return;
            }

            if (in_array($status, ['error', 'aborted'], true)) {
                throw new InfrastructureException(sprintf('Proxmox task %s ended with status "%s".', $task, $status));
            }

            sleep(2);
        }
    }

    public function deleteInstance(string $vmid, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $response = $this->client->delete(sprintf('nodes/%s/qemu/%s', $node, $vmid), ['purge' => 1]);

        // Wait for the destroy task before returning. Returning early could
        // hand the VM's IP back to the pool while the hypervisor still holds
        // it, causing duplicate allocations on the next provisioning run.
        $task = (string) ($response['data'] ?? '');
        if ($task !== '') {
            $this->waitForTask($task, $node, 600);
        }
    }

    public function startInstance(string $vmid, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $response = $this->client->post(sprintf('nodes/%s/qemu/%s/status/start', $node, $vmid));

        // The start request returns a task UPID. Poll it briefly (max 60s) to
        // catch an immediately failing start (e.g. lock, missing image). A
        // task that is still running after the window is fine — slow starts
        // are normal and must not fail provisioning.
        $task = (string) ($response['data'] ?? '');
        if ($task !== '') {
            $this->pollTask($task, $node, 60);
        }
    }

    public function stopInstance(string $vmid, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $this->client->post(sprintf('nodes/%s/qemu/%s/status/shutdown', $node, $vmid));
    }

    public function rebootInstance(string $vmid, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $this->client->post(sprintf('nodes/%s/qemu/%s/status/reboot', $node, $vmid));
    }

    public function resizeInstance(string $vmid, ?string $node, int $cpu, int $memory, int $disk): void
    {
        $node = $node ?? $this->locateNode($vmid);

        // Read the VM config once: it identifies the root disk and carries
        // its current size for the shrink guard below.
        $config = $this->client->get(sprintf('nodes/%s/qemu/%s/config', $node, $vmid))['data'] ?? [];

        if ($disk > 0) {
            $rootDisk = $this->findRootDisk($vmid, $node, $config);

            if ($rootDisk !== null) {
                $currentGb = $this->diskSizeGb((string) ($config[$rootDisk] ?? ''));

                // Disk shrinking is not supported by Proxmox (and would
                // destroy customer data) — fail the resize up front.
                if ($currentGb !== null && $disk < $currentGb) {
                    throw new InfrastructureException(sprintf('Disk shrinking is not supported: VM %s currently has %d GB, %d GB requested.', $vmid, $currentGb, $disk));
                }

                $this->client->put(sprintf('nodes/%s/qemu/%s/resize', $node, $vmid), [
                    'disk' => $rootDisk,
                    'size' => sprintf('%dG', $disk),
                ]);
            }
        }

        $this->client->put(sprintf('nodes/%s/qemu/%s/config', $node, $vmid), [
            'cores' => $cpu,
            'memory' => $memory,
        ]);
    }

    /**
     * Extract the current disk size (in GB) from a Proxmox disk config line
     * such as "local-zfs:vm-100-disk-0,size=40G".
     */
    protected function diskSizeGb(string $diskLine): ?int
    {
        if (preg_match('/size=(\d+)([KMGT]?)\b/i', $diskLine, $matches) !== 1) {
            return null;
        }

        $value = (int) $matches[1];
        $unit = strtolower($matches[2]);

        $gb = match ($unit) {
            'k' => $value / 1024 / 1024,
            'm' => $value / 1024,
            'g' => (float) $value,
            't' => $value * 1024,
            default => $value / 1024 / 1024 / 1024,
        };

        return (int) ceil($gb);
    }

    public function getInstanceStatus(string $vmid, ?string $node = null): string
    {
        $node = $node ?? $this->locateNode($vmid);
        $data = $this->client->get(sprintf('nodes/%s/qemu/%s/status/current', $node, $vmid));

        return (string) ($data['data']['status'] ?? 'unknown');
    }

    public function getMetrics(string $node): HostMetrics
    {
        $data = $this->client->get(sprintf('nodes/%s/status', $node));

        $cpu = (float) ($data['data']['cpu'] ?? 0);
        $memTotal = (int) ($data['data']['memory']['total'] ?? 0);
        $memUsed = (int) ($data['data']['memory']['used'] ?? 0);
        $diskTotal = (int) ($data['data']['rootfs']['total'] ?? 0);
        $diskUsed = (int) ($data['data']['rootfs']['used'] ?? 0);
        $uptime = (int) ($data['data']['uptime'] ?? 0);

        return new HostMetrics(
            cpuUsage: $cpu,
            memoryTotal: (int) round($memTotal / 1024 / 1024),
            memoryUsed: (int) round($memUsed / 1024 / 1024),
            diskTotal: (int) round($diskTotal / 1024 / 1024),
            diskUsed: (int) round($diskUsed / 1024 / 1024),
            uptime: $uptime,
        );
    }

    public function waitForTask(string $task, ?string $node = null, int $timeout = 300): void
    {
        $node = $node ?? $this->firstOnlineNode();
        $start = time();

        while (time() - $start < $timeout) {
            $data = $this->client->get(sprintf('nodes/%s/tasks/%s/status', $node, urlencode($task)));

            $status = (string) ($data['data']['status'] ?? 'running');

            if ($status === 'stopped') {
                $exit = (string) ($data['data']['exitstatus'] ?? 'unknown');

                if ($exit !== 'OK') {
                    throw new InfrastructureException(sprintf('Proxmox task %s finished with status "%s".', $task, $exit));
                }

                return;
            }

            if (in_array($status, ['error', 'aborted'], true)) {
                throw new InfrastructureException(sprintf('Proxmox task %s ended with status "%s".', $task, $status));
            }

            sleep(2);
        }

        throw new InfrastructureException(sprintf('Proxmox task %s timed out after %d seconds.', $task, $timeout));
    }

    public function createSnapshot(string $vmid, string $name, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $this->client->post(sprintf('nodes/%s/qemu/%s/snapshot', $node, $vmid), ['snapname' => $name]);
    }

    public function listSnapshots(string $vmid, ?string $node = null): array
    {
        $node = $node ?? $this->locateNode($vmid);
        $data = $this->client->get(sprintf('nodes/%s/qemu/%s/snapshot', $node, $vmid));

        return array_map(fn ($snap) => (string) $snap['name'], $data['data'] ?? []);
    }

    public function deleteSnapshot(string $vmid, string $name, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $this->client->delete(sprintf('nodes/%s/qemu/%s/snapshot/%s', $node, $vmid, $name));
    }

    public function rollbackSnapshot(string $vmid, string $name, ?string $node = null): void
    {
        $node = $node ?? $this->locateNode($vmid);
        $this->client->post(sprintf('nodes/%s/qemu/%s/snapshot/%s/rollback', $node, $vmid, $name));
    }

    /**
     * Locate the node a VM currently lives on by scanning cluster resources.
     */
    protected function locateNode(string $vmid): string
    {
        $data = $this->client->get('cluster/resources', ['type' => 'vm']);

        foreach ($data['data'] ?? [] as $resource) {
            if ((string) ($resource['vmid'] ?? '') === $vmid) {
                return (string) $resource['node'];
            }
        }

        return $this->firstOnlineNode();
    }

    protected function firstOnlineNode(): string
    {
        foreach ($this->getNodes() as $node) {
            if ($node->status === 'online') {
                return $node->name;
            }
        }

        throw new InfrastructureException('No online Proxmox nodes are available.');
    }
}
