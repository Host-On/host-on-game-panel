<?php

namespace Pterodactyl\Tests\Unit\Services\Infrastructure;

use Mockery;
use Mockery\MockInterface;
use Pterodactyl\Tests\TestCase;
use Pterodactyl\Services\Infrastructure\Proxmox\ProxmoxClient;
use Pterodactyl\Services\Infrastructure\Proxmox\ProxmoxInfrastructureProvider;
use Pterodactyl\Services\Infrastructure\Objects\InstanceSpec;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;

/**
 * Unit tests for the Proxmox task hardening: clone/start/destroy tasks are
 * awaited (or at least validated) before the provider returns, and disk
 * shrinking is rejected up front.
 */
class ProxmoxInfrastructureProviderTest extends TestCase
{
    protected MockInterface $client;

    protected ProxmoxInfrastructureProvider $provider;

    public function setUp(): void
    {
        parent::setUp();

        $this->client = Mockery::mock(ProxmoxClient::class);
        $this->provider = new ProxmoxInfrastructureProvider($this->client);
    }

    protected function makeSpec(array $overrides = []): InstanceSpec
    {
        return new InstanceSpec(
            name: 'Test VM',
            hostname: 'test-vm',
            cpu: 2,
            memory: 4096,
            disk: $overrides['disk'] ?? 40,
            storage: $overrides['storage'] ?? 'local-zfs',
            bridge: $overrides['bridge'] ?? 'vmbr0',
            templateVmid: 9000,
            templateNode: 'pve-01',
            fullClone: false,
            cloudInit: $overrides['cloudInit'] ?? null,
            userData: $overrides['userData'] ?? null,
            snippetStorage: $overrides['snippetStorage'] ?? null,
        );
    }

    public function test_create_instance_waits_for_the_clone_task_before_configuring(): void
    {
        $calls = [];

        $this->client->shouldReceive('get')->with('cluster/nextid')->once()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'nextid';

            return ['data' => 101];
        });

        $this->client->shouldReceive('post')->with(
            'nodes/pve-01/qemu/9000/clone',
            Mockery::on(fn ($data) => $data['newid'] === 101)
        )->once()->ordered()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'clone';

            return ['data' => 'UPID:pve-01:clone'];
        });

        // The task status endpoint is polled once and reports success.
        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Aclone/status')->once()->ordered()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'wait-clone-task';

            return ['data' => ['status' => 'stopped', 'exitstatus' => 'OK']];
        });

        $this->client->shouldReceive('put')->with(
            'nodes/pve-01/qemu/101/config',
            Mockery::on(fn ($data) => isset($data['cores']))
        )->once()->ordered()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'configure';

            return [];
        });

        $this->client->shouldReceive('get')->with('nodes/pve-01/qemu/101/config')->once()->andReturn(['data' => ['scsi0' => 'local-zfs:vm-101-disk-0,size=20G']]);

        $this->client->shouldReceive('put')->with(
            'nodes/pve-01/qemu/101/resize',
            Mockery::on(fn ($data) => $data === ['disk' => 'scsi0', 'size' => '40G'])
        )->once()->andReturn([]);

        $result = $this->provider->createInstance($this->makeSpec());

        $this->assertSame('101', $result->vmid);

        // The clone task MUST have been awaited before the config was applied.
        $this->assertSame(['nextid', 'clone', 'wait-clone-task', 'configure'], $calls);
    }

    public function test_create_instance_cleans_up_the_snippet_when_the_clone_task_fails(): void
    {
        $this->client->shouldReceive('get')->with('cluster/nextid')->andReturn(['data' => 102]);

        $this->client->shouldReceive('postMultipart')->andReturn(['data' => 'UPID:pve-01:upload']);
        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Aupload/status')->andReturn(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]);

        $this->client->shouldReceive('post')->andReturn(['data' => 'UPID:pve-01:clone']);
        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Aclone/status')->andReturn(['data' => ['status' => 'stopped', 'exitstatus' => 'clone failed']]);

        $this->client->shouldReceive('delete')->with(
            'nodes/pve-01/storage/local/content/local%3Asnippets%2Fhoston-102.yml'
        )->once()->andReturn([]);

        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage('clone failed');

        $this->provider->createInstance($this->makeSpec([
            'cloudInit' => null,
            'userData' => '#cloud-config',
            'snippetStorage' => 'local',
        ]));
    }

    public function test_start_instance_succeeds_when_the_start_task_finishes_ok(): void
    {
        $this->client->shouldReceive('post')->with('nodes/pve-01/qemu/103/status/start')->once()->andReturn(['data' => 'UPID:pve-01:start']);
        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Astart/status')->once()->andReturn(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]);

        $this->provider->startInstance('103', 'pve-01');

        // No exception — the start task was validated.
        $this->assertTrue(true);
    }

    public function test_start_instance_fails_when_the_start_task_fails_immediately(): void
    {
        $this->client->shouldReceive('post')->with('nodes/pve-01/qemu/104/status/start')->once()->andReturn(['data' => 'UPID:pve-01:start']);
        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Astart/status')->once()->andReturn(['data' => ['status' => 'stopped', 'exitstatus' => 'start failed: got lock']]);

        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage('finished with status');

        $this->provider->startInstance('104', 'pve-01');
    }

    public function test_delete_instance_waits_for_the_destroy_task(): void
    {
        $calls = [];

        $this->client->shouldReceive('delete')->with('nodes/pve-01/qemu/105', ['purge' => 1])->once()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'destroy';

            return ['data' => 'UPID:pve-01:destroy'];
        });

        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Adestroy/status')->once()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'wait-destroy-task';

            return ['data' => ['status' => 'stopped', 'exitstatus' => 'OK']];
        });

        $this->provider->deleteInstance('105', 'pve-01');

        $this->assertSame(['destroy', 'wait-destroy-task'], $calls);
    }

    public function test_delete_instance_fails_when_the_destroy_task_fails(): void
    {
        $this->client->shouldReceive('delete')->andReturn(['data' => 'UPID:pve-01:destroy']);
        $this->client->shouldReceive('get')->with('nodes/pve-01/tasks/UPID%3Apve-01%3Adestroy/status')->andReturn(['data' => ['status' => 'stopped', 'exitstatus' => 'destroy failed']]);

        $this->expectException(InfrastructureException::class);

        $this->provider->deleteInstance('106', 'pve-01');
    }

    public function test_resize_instance_rejects_disk_shrinking(): void
    {
        $this->client->shouldReceive('get')->with('nodes/pve-01/qemu/107/config')->andReturn([
            'data' => ['scsi0' => 'local-zfs:vm-107-disk-0,size=80G'],
        ]);

        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage('Disk shrinking is not supported');

        $this->provider->resizeInstance('107', 'pve-01', 4, 8192, 40);
    }

    public function test_resize_instance_allows_growing_the_disk(): void
    {
        $this->client->shouldReceive('get')->with('nodes/pve-01/qemu/108/config')->andReturn([
            'data' => ['scsi0' => 'local-zfs:vm-108-disk-0,size=80G'],
        ]);

        $this->client->shouldReceive('put')->with(
            'nodes/pve-01/qemu/108/resize',
            Mockery::on(fn ($data) => $data === ['disk' => 'scsi0', 'size' => '100G'])
        )->once()->andReturn([]);

        $this->client->shouldReceive('put')->with(
            'nodes/pve-01/qemu/108/config',
            Mockery::on(fn ($data) => $data === ['cores' => 4, 'memory' => 8192])
        )->once()->andReturn([]);

        $this->provider->resizeInstance('108', 'pve-01', 4, 8192, 100);

        $this->assertTrue(true);
    }

    public function test_disk_size_parsing_handles_megabyte_notation(): void
    {
        $method = new \ReflectionMethod($this->provider, 'diskSizeGb');
        $method->setAccessible(true);

        $this->assertSame(40, $method->invoke($this->provider, 'local-zfs:vm-1-disk-0,size=40G'));
        $this->assertSame(4, $method->invoke($this->provider, 'local:vm-1-disk-0,size=4096M'));
        $this->assertSame(8, $method->invoke($this->provider, 'local:vm-1-disk-0,size=8388608K'));
        $this->assertSame(null, $method->invoke($this->provider, 'local:vm-1-disk-0'));
    }
}
