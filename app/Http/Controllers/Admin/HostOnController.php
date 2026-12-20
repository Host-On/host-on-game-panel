<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Support\Str;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\GameLicense;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Models\GameLicensePool;
use Pterodactyl\Models\ProvisioningJob;
use Pterodactyl\Models\ResourceProfile;
use Pterodactyl\Models\GameCatalogEntry;
use Pterodactyl\Models\InfrastructureHost;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Jobs\ProcessProvisioningJob;
use Pterodactyl\Models\InfrastructureIpPool;
use Pterodactyl\Models\InfrastructureCluster;
use Illuminate\Contracts\Encryption\Encrypter;
use Pterodactyl\Models\InfrastructureTemplate;
use Pterodactyl\Models\InfrastructureIpAllocation;
use Pterodactyl\Services\Infrastructure\IpPoolService;
use Pterodactyl\Services\Infrastructure\HostSyncService;
use Pterodactyl\Services\Infrastructure\GameLicenseService;
use Pterodactyl\Services\Infrastructure\InfrastructureProviderManager;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;

/**
 * Host-On Games infrastructure administration.
 */
class HostOnController extends Controller
{
    public function __construct(
        protected AlertsMessageBag $alert,
        protected Encrypter $encrypter,
        protected InfrastructureProviderManager $providerManager,
        protected ProvisioningService $provisioning,
        protected IpPoolService $ipPool,
        protected GameLicenseService $gameLicenses,
        protected HostSyncService $hostSync,
        protected \Pterodactyl\Services\Infrastructure\InfrastructureAuditService $audit,
    ) {
    }

    public function index(): View
    {
        $clusterCount = InfrastructureCluster::query()->count();
        $hostCount = InfrastructureHost::query()->count();
        $vmCount = \Pterodactyl\Models\ComputeInstance::query()->count();
        $healthyVm = \Pterodactyl\Models\ComputeInstance::query()->where('status', 'running')->count();

        // Provisioning-Jobs umfassen alle aktiven Zustände inklusive der auf
        // den Bootstrap-Callback wartenden Jobs.
        $provisioning = ProvisioningJob::query()->whereIn('status', [
            ProvisioningJob::STATUS_PENDING,
            ProvisioningJob::STATUS_RUNNING,
            ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP,
        ])->count();

        $awaitingBootstrap = ProvisioningJob::query()
            ->where('status', ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP)
            ->count();

        $failed = ProvisioningJob::query()->where('status', 'failed')->count();

        // Cluster-Gesundheitszustand für die kompakte Übersichtszeile oben.
        $healthyClusters = InfrastructureCluster::query()->where('status', 'healthy')->count();
        $errorClusters = InfrastructureCluster::query()->where('status', 'error')->count();

        $hosts = InfrastructureHost::query()->with('cluster')->get();

        return view('admin.hoston.index', [
            'clusterCount' => $clusterCount,
            'hostCount' => $hostCount,
            'vmCount' => $vmCount,
            'healthyVm' => $healthyVm,
            'provisioning' => $provisioning,
            'awaitingBootstrap' => $awaitingBootstrap,
            'failed' => $failed,
            'healthyClusters' => $healthyClusters,
            'errorClusters' => $errorClusters,
            'hosts' => $hosts,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Providers (Proxmox connections)
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Proxmox clusters (top-level infrastructure unit)
    |--------------------------------------------------------------------------
    */

    public function clusters(): View
    {
        return view('admin.hoston.clusters', [
            'clusters' => InfrastructureCluster::query()->with(['location', 'hosts'])->withCount('hosts')->get(),
            'locations' => Location::query()->get(),
        ]);
    }

    public function storeCluster(): RedirectResponse
    {
        $data = $this->clusterData();

        $cluster = InfrastructureCluster::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $data['name'],
            'type' => $data['type'],
            'api_url' => $data['api_url'] ?? null,
            'auth_user' => $data['auth_user'] ?? null,
            'auth_token' => $this->encryptToken($data['auth_token'] ?? null),
            'tls_verify' => !empty($data['tls_verify']),
            'location_id' => $data['location_id'] ?? null,
            'enabled' => $data['enabled'] ?? true,
            'maintenance_mode' => false,
        ]);

        // Immediately discover the cluster's physical hosts so they appear
        // without any further manual step.
        try {
            $result = $this->hostSync->sync($cluster);
            $this->alert->success(sprintf(
                'Proxmox cluster created. Hosts synced: %d found (%d created, %d updated).',
                $result['total'],
                $result['created'],
                $result['updated']
            ))->flash();
        } catch (\Throwable $exception) {
            $this->alert->warning('Cluster created, but the initial host sync failed: ' . $exception->getMessage())->flash();
        }

        return redirect()->route('admin.hoston.clusters');
    }

    public function updateCluster(InfrastructureCluster $cluster): RedirectResponse
    {
        $data = $this->clusterData();

        $fields = [
            'name' => $data['name'],
            'type' => $data['type'],
            'api_url' => $data['api_url'] ?? null,
            'auth_user' => $data['auth_user'] ?? null,
            'tls_verify' => !empty($data['tls_verify']),
            'location_id' => $data['location_id'] ?? null,
            'enabled' => !empty($data['enabled']),
        ];

        // Only overwrite the token when a new one is provided.
        if (!empty($data['auth_token'])) {
            $fields['auth_token'] = $this->encryptToken($data['auth_token']);
        }

        $cluster->update($fields);

        $this->alert->success('Proxmox cluster updated.')->flash();

        return redirect()->route('admin.hoston.clusters');
    }

    public function deleteCluster(InfrastructureCluster $cluster): RedirectResponse
    {
        try {
            $this->assertClusterDeletable($cluster);
        } catch (DisplayException $exception) {
            $this->alert->danger($exception->getMessage())->flash();

            return redirect()->route('admin.hoston.clusters');
        }

        $cluster->delete();
        $this->alert->success('Proxmox cluster deleted.')->flash();

        return redirect()->route('admin.hoston.clusters');
    }

    public function testCluster(InfrastructureCluster $cluster): RedirectResponse
    {
        try {
            $this->providerManager->for($cluster)->testConnection();
            $cluster->update(['status' => 'healthy', 'last_checked_at' => now()]);
            $this->alert->success('Connection successful.')->flash();
        } catch (\Throwable $exception) {
            $cluster->update(['status' => 'error', 'last_checked_at' => now()]);
            $this->alert->danger('Connection failed: ' . $exception->getMessage())->flash();
        }

        return redirect()->route('admin.hoston.clusters');
    }

    public function syncHosts(InfrastructureCluster $cluster): RedirectResponse
    {
        try {
            $result = $this->hostSync->sync($cluster);
            $this->audit->record('cluster.sync', [
                'cluster_id' => $cluster->id,
                'target_type' => 'infrastructure_cluster',
                'target_id' => (string) $cluster->id,
            ]);
            $this->alert->success(sprintf(
                'Hosts synced: %d created, %d updated (%d total from Proxmox).',
                $result['created'],
                $result['updated'],
                $result['total']
            ))->flash();
        } catch (\Throwable $exception) {
            $this->audit->failure('cluster.sync', ['cluster_id' => $cluster->id], $exception->getMessage());
            $this->alert->danger('Host sync failed: ' . $exception->getMessage())->flash();
        }

        return redirect()->route('admin.hoston.hosts');
    }

    /*
    |--------------------------------------------------------------------------
    | Compute hosts (Proxmox nodes)
    |--------------------------------------------------------------------------
    */

    public function hosts(): View
    {
        return view('admin.hoston.hosts', [
            'hosts' => InfrastructureHost::query()->with(['cluster', 'location'])->orderBy('cluster_id')->orderBy('name')->get(),
        ]);
    }

    public function instances(): View
    {
        return view('admin.hoston.instances', [
            'instances' => \Pterodactyl\Models\ComputeInstance::query()
                ->with(['customer', 'host', 'node', 'cluster'])
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VM Templates
    |--------------------------------------------------------------------------
    */

    public function templates(): View
    {
        return view('admin.hoston.templates', [
            'templates' => InfrastructureTemplate::query()->with('cluster')->get(),
            'clusters' => InfrastructureCluster::query()->get(),
        ]);
    }

    public function storeTemplate(): RedirectResponse
    {
        $data = request()->validate([
            'name' => 'required|string|max:191',
            'cluster_id' => 'required|exists:infrastructure_clusters,id',
            'template_vmid' => 'required|integer|min:1',
            'storage' => 'required|string|max:191',
            'bridge' => 'required|string|max:191',
            'default_cpu' => 'nullable|integer|min:1',
            'default_memory_gb' => 'nullable|integer|min:1',
            'default_disk' => 'nullable|integer|min:1',
            'cloud_init_enabled' => 'sometimes|boolean',
            'wings_bootstrap_enabled' => 'sometimes|boolean',
        ]);

        InfrastructureTemplate::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $data['name'],
            'cluster_id' => $data['cluster_id'],
            'template_vmid' => (int) $data['template_vmid'],
            'storage' => $data['storage'],
            'bridge' => $data['bridge'],
            'cloud_init_enabled' => $data['cloud_init_enabled'] ?? false,
            'wings_bootstrap_enabled' => $data['wings_bootstrap_enabled'] ?? false,
            'default_cpu' => (int) ($data['default_cpu'] ?? 2),
            'default_memory' => (int) ($data['default_memory_gb'] ?? 8) * 1024,
            'default_disk' => (int) ($data['default_disk'] ?? 40),
            'enabled' => true,
        ]);

        $this->alert->success('VM template created.')->flash();

        return redirect()->route('admin.hoston.templates');
    }

    public function deleteTemplate(InfrastructureTemplate $template): RedirectResponse
    {
        try {
            $this->assertTemplateDeletable($template);
        } catch (DisplayException $exception) {
            $this->alert->danger($exception->getMessage())->flash();

            return redirect()->route('admin.hoston.templates');
        }

        $template->delete();
        $this->alert->success('VM template deleted.')->flash();

        return redirect()->route('admin.hoston.templates');
    }

    /*
    |--------------------------------------------------------------------------
    | IP Pools
    |--------------------------------------------------------------------------
    */

    public function ipPools(): View
    {
        return view('admin.hoston.ip-pools', [
            'pools' => InfrastructureIpPool::query()->with('location')->get(),
            'locations' => Location::query()->get(),
        ]);
    }

    public function storeIpPool(): RedirectResponse
    {
        $data = request()->validate([
            'name' => 'required|string|max:191',
            'network' => 'required|string|max:191',
            'gateway' => 'nullable|string|max:191',
            'bridge' => 'required|string|max:191',
            'dns' => 'nullable|string|max:191',
            'allocation_start' => 'nullable|string|max:191',
            'allocation_end' => 'nullable|string|max:191',
            'location_id' => 'nullable|exists:locations,id',
        ]);

        InfrastructureIpPool::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $data['name'],
            'network' => $data['network'],
            'subnet' => null,
            'gateway' => $data['gateway'] ?? null,
            'bridge' => $data['bridge'],
            'dns' => $data['dns'] ?? null,
            'allocation_start' => $data['allocation_start'] ?? null,
            'allocation_end' => $data['allocation_end'] ?? null,
            'location_id' => $data['location_id'] ?? null,
            'enabled' => true,
        ]);

        $this->alert->success('IP pool created.')->flash();

        return redirect()->route('admin.hoston.ip-pools');
    }

    public function deleteIpPool(InfrastructureIpPool $pool): RedirectResponse
    {
        try {
            $this->assertIpPoolDeletable($pool);
        } catch (DisplayException $exception) {
            $this->alert->danger($exception->getMessage())->flash();

            return redirect()->route('admin.hoston.ip-pools');
        }

        $pool->delete();
        $this->alert->success('IP pool deleted.')->flash();

        return redirect()->route('admin.hoston.ip-pools');
    }

    public function ipPoolView(InfrastructureIpPool $pool): View
    {
        return view('admin.hoston.ip-pool-view', [
            'pool' => $pool,
            'allocations' => InfrastructureIpAllocation::query()
                ->where('ip_pool_id', $pool->id)
                ->with('instance')
                ->orderByRaw('INET_ATON(address)')
                ->get(),
            'available' => InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->where('status', InfrastructureIpAllocation::STATUS_AVAILABLE)->count(),
            'allocated' => InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->where('status', InfrastructureIpAllocation::STATUS_ALLOCATED)->count(),
            'reserved' => InfrastructureIpAllocation::query()->where('ip_pool_id', $pool->id)->where('status', InfrastructureIpAllocation::STATUS_RESERVED)->count(),
        ]);
    }

    public function syncIpPool(InfrastructureIpPool $pool): RedirectResponse
    {
        $created = $this->ipPool->sync($pool);
        $this->alert->success(sprintf('%d address(es) released into the pool.', $created))->flash();

        return redirect()->route('admin.hoston.ip-pools.view', $pool->id);
    }

    public function storeIp(InfrastructureIpPool $pool): RedirectResponse
    {
        $data = request()->validate(['address' => 'required|ip']);

        $this->ipPool->addAddress($pool, $data['address']);
        $this->alert->success('IP address released into the pool.')->flash();

        return redirect()->route('admin.hoston.ip-pools.view', $pool->id);
    }

    public function releaseIp(InfrastructureIpPool $pool, InfrastructureIpAllocation $allocation): RedirectResponse
    {
        $this->ipPool->release($allocation);
        $this->alert->success('IP address released.')->flash();

        return redirect()->route('admin.hoston.ip-pools.view', $pool->id);
    }

    public function reserveIp(InfrastructureIpPool $pool, InfrastructureIpAllocation $allocation): RedirectResponse
    {
        $this->ipPool->reserve($allocation);
        $this->alert->success('IP address reserved.')->flash();

        return redirect()->route('admin.hoston.ip-pools.view', $pool->id);
    }

    /*
    |--------------------------------------------------------------------------
    | Game licenses
    |--------------------------------------------------------------------------
    */

    public function licenses(): View
    {
        return view('admin.hoston.licenses', [
            'pools' => GameLicensePool::query()->with('catalog')->withCount('licenses')->get(),
            'catalog' => GameCatalogEntry::query()->where('requires_license', true)->get(),
        ]);
    }

    public function licenseView(GameLicensePool $pool): View
    {
        $licenses = GameLicense::query()
            ->where('game_license_pool_id', $pool->id)
            ->with('service')
            ->get()
            ->map(function (GameLicense $license) {
                $license->masked = $this->gameLicenses->mask($license);

                return $license;
            });

        return view('admin.hoston.license-view', [
            'pool' => $pool,
            'licenses' => $licenses,
        ]);
    }

    public function storeLicensePool(): RedirectResponse
    {
        $data = request()->validate([
            'name' => 'required|string|max:191',
            'slug' => 'required|string|max:191|unique:game_license_pools,slug',
            'game_catalog_id' => 'nullable|exists:game_catalog_entries,id',
            'provider' => 'nullable|string|max:64',
            'license_variable' => 'required|string|max:64',
        ]);

        GameLicensePool::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $data['name'],
            'slug' => $data['slug'],
            'game_catalog_id' => $data['game_catalog_id'] ?? null,
            'provider' => $data['provider'] ?? 'custom',
            'license_type' => 'dedicated',
            'license_variable' => $data['license_variable'],
            'enabled' => true,
        ]);

        $this->alert->success('License pool created.')->flash();

        return redirect()->route('admin.hoston.licenses');
    }

    public function storeLicense(GameLicensePool $pool): RedirectResponse
    {
        $data = request()->validate([
            'license_key' => 'required|string',
            'license_keys' => 'nullable|string',
        ]);

        // Accept either a single key or a newline/comma separated batch.
        $keys = [];
        if (!empty($data['license_keys'])) {
            $keys = preg_split('/[\r\n,]+/', $data['license_keys']);
        } elseif (!empty($data['license_key'])) {
            $keys = [$data['license_key']];
        }

        $added = $this->gameLicenses->addLicenses($pool, $keys);

        $this->alert->success(sprintf('%d license(s) added to the pool.', $added))->flash();

        return redirect()->route('admin.hoston.licenses.view', $pool->id);
    }

    public function revokeLicense(GameLicensePool $pool, GameLicense $license): RedirectResponse
    {
        $this->gameLicenses->revoke($license);
        $this->alert->success('License revoked.')->flash();

        return redirect()->route('admin.hoston.licenses.view', $pool->id);
    }

    /*
    |--------------------------------------------------------------------------
    | Game catalog + resource profiles
    |--------------------------------------------------------------------------
    */

    public function catalog(): View
    {
        return view('admin.hoston.catalog', [
            'catalog' => GameCatalogEntry::query()->with('egg')->orderBy('sort_order')->get(),
            'profiles' => ResourceProfile::query()->with(['catalog', 'template'])->get(),
            'nests' => Nest::query()->with('eggs')->get(),
            'templates' => InfrastructureTemplate::query()->get(),
            'locations' => Location::query()->get(),
        ]);
    }

    public function storeCatalog(): RedirectResponse
    {
        $data = request()->validate([
            'name' => 'required|string|max:191',
            'slug' => 'required|string|max:191|unique:game_catalog_entries,slug',
            'description' => 'nullable|string',
            'egg_id' => 'nullable|exists:eggs,id',
            'default_image' => 'nullable|string|max:191',
            'min_ram' => 'nullable|integer|min:0',
            'recommended_ram' => 'nullable|integer|min:0',
            'ports' => 'nullable|string',
            'runtime' => 'required|in:linux,wine,proton',
            'requires_license' => 'sometimes|boolean',
            'license_variable' => 'nullable|string|max:64',
        ]);

        $egg = !empty($data['egg_id']) ? Egg::query()->find($data['egg_id']) : null;

        GameCatalogEntry::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $data['name'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'nest_id' => $egg?->nest_id,
            'egg_id' => $egg?->id,
            'default_image' => $data['default_image'] ?? ($egg ? (string) array_values($egg->docker_images ?? [])[0] : null),
            'runtime' => $data['runtime'],
            'requires_license' => !empty($data['requires_license']),
            'license_variable' => $data['license_variable'] ?? null,
            'min_ram' => (int) ($data['min_ram'] ?? 1024),
            'recommended_ram' => (int) ($data['recommended_ram'] ?? 4096),
            'ports' => $this->parsePorts($data['ports'] ?? null),
            'environment' => [],
            'enabled' => true,
            'sort_order' => 0,
        ]);

        $this->alert->success('Game added to catalog.')->flash();

        return redirect()->route('admin.hoston.catalog');
    }

    public function deleteCatalog(GameCatalogEntry $catalog): RedirectResponse
    {
        try {
            $this->assertCatalogDeletable($catalog);
        } catch (DisplayException $exception) {
            $this->alert->danger($exception->getMessage())->flash();

            return redirect()->route('admin.hoston.catalog');
        }

        $catalog->delete();
        $this->alert->success('Game removed from catalog.')->flash();

        return redirect()->route('admin.hoston.catalog');
    }

    public function storeProfile(): RedirectResponse
    {
        $data = request()->validate([
            'name' => 'required|string|max:191',
            'slug' => 'required|string|max:191|unique:resource_profiles,slug',
            'description' => 'nullable|string',
            'game_catalog_id' => 'required|exists:game_catalog_entries,id',
            'cpu' => 'required|integer|min:1',
            'memory_gb' => 'required|integer|min:1',
            'disk_gb' => 'required|integer|min:1',
            'game_cpu' => 'required|integer|min:1',
            'game_memory_gb' => 'required|integer|min:1',
            'game_disk_gb' => 'required|integer|min:1',
            'backups' => 'nullable|integer|min:0',
            'infrastructure_type' => 'required|in:dedicated_vm,cloud,shared',
            'template_id' => 'nullable|exists:infrastructure_templates,id',
            'location_id' => 'nullable|exists:locations,id',
        ]);

        $catalog = GameCatalogEntry::query()->findOrFail($data['game_catalog_id']);
        $memory = (int) $data['memory_gb'] * 1024;
        $gameMemory = (int) $data['game_memory_gb'] * 1024;

        ResourceProfile::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $data['name'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'game_catalog_id' => $catalog->id,
            'nest_id' => $catalog->nest_id,
            'egg_id' => $catalog->egg_id,
            'cpu' => (int) $data['cpu'],
            'memory' => $memory,
            'disk' => (int) $data['disk_gb'],
            'game_cpu' => (int) $data['game_cpu'],
            'game_memory' => $gameMemory,
            'game_disk' => (int) $data['game_disk_gb'] * 1024,
            'system_reserve' => max(0, $memory - $gameMemory),
            'ports' => $catalog->ports,
            'backups' => (int) ($data['backups'] ?? 0),
            'infrastructure_type' => $data['infrastructure_type'],
            'template_id' => $data['template_id'] ?? null,
            'location_id' => $data['location_id'] ?? null,
            'enabled' => true,
        ]);

        $this->alert->success('Resource profile created.')->flash();

        return redirect()->route('admin.hoston.catalog');
    }

    public function deleteProfile(ResourceProfile $profile): RedirectResponse
    {
        try {
            $this->assertProfileDeletable($profile);
        } catch (DisplayException $exception) {
            $this->alert->danger($exception->getMessage())->flash();

            return redirect()->route('admin.hoston.catalog');
        }

        $profile->delete();
        $this->alert->success('Resource profile deleted.')->flash();

        return redirect()->route('admin.hoston.catalog');
    }

    /*
    |--------------------------------------------------------------------------
    | Provisioning
    |--------------------------------------------------------------------------
    */

    public function provisioning(): View
    {
        return view('admin.hoston.provisioning', [
            'jobs' => ProvisioningJob::query()->with(['service', 'profile', 'host'])->orderByDesc('id')->paginate(25),
        ]);
    }

    public function provisioningView(ProvisioningJob $job): View
    {
        return view('admin.hoston.provisioning-view', [
            'job' => $job->load(['steps', 'service', 'profile', 'host', 'computeInstance', 'server', 'node', 'user']),
        ]);
    }

    public function retry(ProvisioningJob $job): RedirectResponse
    {
        if (!in_array($job->status, ['failed', 'waiting_for_bootstrap'], true)) {
            $this->alert->warning('This provisioning job is not in a retryable state.')->flash();

            return redirect()->route('admin.hoston.provisioning.view', $job->id);
        }

        $job->update(['status' => 'pending', 'error' => null, 'failed_at' => null]);
        ProcessProvisioningJob::dispatch($job->id);

        $this->alert->success('Provisioning job re-queued.')->flash();

        return redirect()->route('admin.hoston.provisioning.view', $job->id);
    }

    public function createService(): RedirectResponse
    {
        $data = request()->validate([
            'user_id' => 'required|integer|exists:users,id',
            'product' => 'required|string|exists:resource_profiles,slug',
            'location' => 'nullable|string',
            'name' => 'nullable|string|max:191',
        ]);

        $job = $this->provisioning->create($data, request()->user());
        ProcessProvisioningJob::dispatch($job->id);

        $this->alert->success('Provisioning started.')->flash();

        return redirect()->route('admin.hoston.provisioning.view', $job->id);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Ensure the cluster can be deleted: no (still existing) compute instances
     * and no active provisioning jobs may reference it or its hosts.
     *
     * Extracted as a public method so the reference rules can be tested at
     * the service level without admin HTTP authentication.
     *
     * @throws DisplayException
     */
    public function assertClusterDeletable(InfrastructureCluster $cluster): void
    {
        $hostIds = $cluster->hosts()->pluck('id');

        $activeJobStatuses = [
            ProvisioningJob::STATUS_PENDING,
            ProvisioningJob::STATUS_RUNNING,
            ProvisioningJob::STATUS_WAITING_FOR_BOOTSTRAP,
        ];

        $instances = \Pterodactyl\Models\ComputeInstance::query()
            ->where('status', '!=', \Pterodactyl\Models\ComputeInstance::STATUS_TERMINATED)
            ->where(function ($query) use ($cluster, $hostIds) {
                $query->where('cluster_id', $cluster->id)->orWhereIn('host_id', $hostIds);
            })
            ->count();

        $jobs = ProvisioningJob::query()
            ->whereIn('status', $activeJobStatuses)
            ->where(function ($query) use ($cluster, $hostIds) {
                $query->where('cluster_id', $cluster->id)->orWhereIn('host_id', $hostIds);
            })
            ->count();

        if ($instances > 0 || $jobs > 0) {
            throw new DisplayException('Cluster has running VMs or provisioning jobs — terminate them first.');
        }
    }

    /**
     * Ensure the IP pool can be deleted: no allocated addresses may remain.
     *
     * @throws DisplayException
     */
    public function assertIpPoolDeletable(InfrastructureIpPool $pool): void
    {
        $allocated = InfrastructureIpAllocation::query()
            ->where('ip_pool_id', $pool->id)
            ->where('status', InfrastructureIpAllocation::STATUS_ALLOCATED)
            ->count();

        if ($allocated > 0) {
            throw new DisplayException(sprintf('IP pool still has %d allocated address(es) — release them first.', $allocated));
        }
    }

    /**
     * Ensure the VM template can be deleted: no resource profile may use it.
     *
     * @throws DisplayException
     */
    public function assertTemplateDeletable(InfrastructureTemplate $template): void
    {
        $profiles = ResourceProfile::query()
            ->where('template_id', $template->id)
            ->count();

        if ($profiles > 0) {
            throw new DisplayException(sprintf('Template is referenced by %d resource profile(s) — reassign them first.', $profiles));
        }
    }

    /**
     * Ensure the resource profile can be deleted: no non-terminated game
     * service may still use it.
     *
     * @throws DisplayException
     */
    public function assertProfileDeletable(ResourceProfile $profile): void
    {
        $services = \Pterodactyl\Models\GameService::query()
            ->where('resource_profile_id', $profile->id)
            ->where('status', '!=', \Pterodactyl\Models\GameService::STATUS_TERMINATED)
            ->count();

        if ($services > 0) {
            throw new DisplayException(sprintf('Profile is used by %d game service(s) — terminate them first.', $services));
        }
    }

    /**
     * Ensure the catalog entry can be deleted: no game services or license
     * pools may reference it.
     *
     * @throws DisplayException
     */
    public function assertCatalogDeletable(GameCatalogEntry $catalog): void
    {
        $services = \Pterodactyl\Models\GameService::query()
            ->where('game_catalog_id', $catalog->id)
            ->count();

        $pools = GameLicensePool::query()
            ->where('game_catalog_id', $catalog->id)
            ->count();

        if ($services > 0 || $pools > 0) {
            throw new DisplayException(sprintf('Catalog entry is referenced by %d game service(s) and %d license pool(s) — remove those references first.', $services, $pools));
        }
    }

    protected function clusterData(): array
    {
        return request()->validate([
            'name' => 'required|string|max:191',
            'type' => 'required|in:proxmox,fake',
            'api_url' => 'nullable|string|max:191',
            'auth_user' => 'nullable|string|max:191',
            'auth_token' => 'nullable|string',
            'tls_verify' => 'sometimes|boolean',
            'location_id' => 'nullable|exists:locations,id',
            'enabled' => 'sometimes|boolean',
        ]);
    }

    protected function encryptToken(?string $token): ?string
    {
        return !empty($token) ? $this->encrypter->encrypt($token) : null;
    }

    /**
     * Parse a comma/newline separated list of ports into an array.
     *
     * @return array<int, string>
     */
    protected function parsePorts(?string $ports): array
    {
        if (empty($ports)) {
            return [];
        }

        return collect(preg_split('/[\s,]+/', $ports))
            ->map(fn ($port) => trim($port))
            ->filter()
            ->values()
            ->toArray();
    }
}
