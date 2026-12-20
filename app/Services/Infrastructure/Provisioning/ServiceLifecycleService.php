<?php

namespace Pterodactyl\Services\Infrastructure\Provisioning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\GameService;
use Pterodactyl\Models\ComputeInstance;
use Pterodactyl\Models\InfrastructureCluster;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Services\Nodes\NodeDeletionService;
use Pterodactyl\Services\Servers\SuspensionService;
use Pterodactyl\Services\Infrastructure\IpPoolService;
use Pterodactyl\Services\Servers\ServerDeletionService;
use Pterodactyl\Services\Servers\BuildModificationService;
use Pterodactyl\Services\Infrastructure\GameLicenseService;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Services\Infrastructure\InfrastructureProviderManager;

/**
 * Handles the lifecycle operations (suspend, unsuspend, resize, terminate)
 * for a managed game service, coordinating the Pterodactyl resources with the
 * underlying compute instance.
 */
class ServiceLifecycleService
{
    public function __construct(
        protected InfrastructureProviderManager $providerManager,
        protected ServerDeletionService $serverDeletion,
        protected NodeDeletionService $nodeDeletion,
        protected IpPoolService $ipPool,
        protected GameLicenseService $gameLicenses,
        protected SuspensionService $suspension,
        protected BuildModificationService $buildModification,
        protected \Pterodactyl\Services\Infrastructure\InfrastructureAuditService $audit,
    ) {
    }

    public function suspend(GameService $service): void
    {
        $instance = $service->computeInstance;
        $isDemo = $instance?->cluster?->type === InfrastructureCluster::TYPE_FAKE;

        // Ausgangszustände merken, um bei einem fehlgeschlagenen remote Aufruf
        // den DB-Zustand per rollback-Update zurücksetzen zu können.
        $previous = [
            'server' => $service->server?->status,
            'instance' => $instance?->status,
            'service' => $service->status,
        ];

        // 1. DB-Zustand konsistent setzen (transagiert): ComputeInstance und
        //    GameService auf "suspended". Der Server-Status wird im Demo-Modus
        //    direkt gesetzt; im Echtbetrieb übernimmt das der SuspensionService
        //    mit seinem eigenen DB-Handling (siehe unten).
        DB::transaction(function () use ($service, $instance, $isDemo): void {
            if ($service->server && $isDemo) {
                // Demo clusters have no live daemon — set the status directly.
                $service->server->update(['status' => \Pterodactyl\Models\Server::STATUS_SUSPENDED]);
            }

            $instance?->update(['status' => ComputeInstance::STATUS_SUSPENDED]);
            $service->update(['status' => GameService::STATUS_SUSPENDED]);
        });

        try {
            // 2. Remote-Aktionen — bewusst NACH der DB-Änderung, und die VM
            //    zuerst: schlägt das Stoppen fehl, ist der Server noch unangetastet
            //    und nur der DB-Zustand muss zurückgerollt werden. Die Wings-
            //    Suspension danach kann ihr eigenes DB-Handling und Revert
            //    erledigen (SuspensionService).
            if ($instance) {
                $this->provider($instance)->stopInstance(
                    $instance->vmid,
                    $instance->host?->external_id ?? $instance->host?->name
                );
            }

            if ($service->server && !$isDemo) {
                $this->suspension->toggle($service->server, SuspensionService::ACTION_SUSPEND);
            }
        } catch (\Throwable $exception) {
            // 3. rollback-Update: Die Transaktion oben ist zu diesem Zeitpunkt
            //    bereits committet — den DB-Zustand daher invers zurücksetzen,
            //    damit ein Proxmox/Wings-Fehler keinen inkonsistenten Zustand
            //    hinterlässt (Service meldet "suspended", VM läuft aber weiter).
            if ($service->server && $isDemo) {
                $service->server->update(['status' => $previous['server']]);
            }

            $instance?->update(['status' => $previous['instance']]);
            $service->update(['status' => $previous['service']]);

            throw $exception;
        }

        $this->audit->record('service.suspend', [
            'server_id' => $service->server_id,
            'compute_instance_id' => $service->compute_instance_id,
            'vmid' => $service->computeInstance?->vmid,
            'target_type' => 'game_service',
            'target_id' => (string) $service->id,
        ]);
    }

    public function unsuspend(GameService $service): void
    {
        $instance = $service->computeInstance;
        $isDemo = $instance?->cluster?->type === InfrastructureCluster::TYPE_FAKE;

        $previous = [
            'server' => $service->server?->status,
            'instance' => $instance?->status,
            'service' => $service->status,
        ];

        // 1. DB-Zustand zuerst (transagiert), remote Aktionen danach —
        //    gleiche Struktur wie bei suspend().
        DB::transaction(function () use ($service, $instance, $isDemo): void {
            if ($service->server && $isDemo) {
                $service->server->update(['status' => null]);
            }

            $instance?->update(['status' => ComputeInstance::STATUS_RUNNING]);
            $service->update(['status' => GameService::STATUS_ACTIVE]);
        });

        try {
            // 2. VM zuerst starten, dann die Wings-Suspension aufheben.
            if ($instance) {
                $this->provider($instance)->startInstance(
                    $instance->vmid,
                    $instance->host?->external_id ?? $instance->host?->name
                );
            }

            if ($service->server && !$isDemo) {
                $this->suspension->toggle($service->server, SuspensionService::ACTION_UNSUSPEND);
            }
        } catch (\Throwable $exception) {
            // 3. rollback-Update wie bei suspend().
            if ($service->server && $isDemo) {
                $service->server->update(['status' => $previous['server']]);
            }

            $instance?->update(['status' => $previous['instance']]);
            $service->update(['status' => $previous['service']]);

            throw $exception;
        }

        $this->audit->record('service.unsuspend', [
            'server_id' => $service->server_id,
            'compute_instance_id' => $service->compute_instance_id,
            'vmid' => $service->computeInstance?->vmid,
            'target_type' => 'game_service',
            'target_id' => (string) $service->id,
        ]);
    }

    public function terminate(GameService $service): void
    {
        $service->update(['status' => GameService::STATUS_TERMINATING]);

        if ($service->server) {
            $this->serverDeletion->withForce()->handle($service->server);
        }

        $node = $service->computeInstance?->node;
        $instance = $service->computeInstance;

        if ($instance) {
            // Only ever delete the VMID recorded on OUR compute instance —
            // this ID was created by provisioning and stored in our DB.
            // If no VMID was ever recorded, the VM is not touched.
            //
            // Der Provider wartet inzwischen synchron auf den Destroy-Task
            // (ProxmoxInfrastructureProvider::deleteInstance pollt bis zu
            // 600s), bevor diese Methode zurückkehrt — die Aufrufstelle
            // profitiert davon automatisch: kehrt der Aufruf regulär zurück,
            // ist die VM physisch entfernt und die IP darf gefahrlos
            // wieder in den Pool freigegeben werden.
            if (!empty($instance->vmid)) {
                $this->provider($instance)->deleteInstance(
                    $instance->vmid,
                    $instance->host?->external_id ?? $instance->host?->name
                );
            }

            // Release the dedicated public IP back into the pool.
            $this->ipPool->releaseForInstance($instance);

            $instance->update([
                'status' => ComputeInstance::STATUS_TERMINATED,
                'terminated_at' => now(),
                'wings_node_id' => null,
            ]);
        }

        // Release any allocated commercial game license back into its pool.
        $this->gameLicenses->releaseForService($service);

        // Der Game-Server wurde oben gelöscht — der in-memory server_id ist
        // damit veraltet und würde den FK-Constraint des Audit-Logs verletzen.
        // Refresh, damit die Attribute den echten DB-Zustand spiegeln
        // (server_id = null nach dem Delete).
        $service->refresh();

        $auditAttributes = [
            'server_id' => $service->server_id,
            'compute_instance_id' => $instance?->id,
            'vmid' => $instance?->vmid,
            'target_type' => 'game_service',
            'target_id' => (string) $service->id,
        ];

        $this->audit->record('service.terminate', $auditAttributes);

        if ($node) {
            try {
                $this->nodeDeletion->handle($node);
            } catch (\Throwable $exception) {
                report($exception);

                $this->audit->failure('service.terminate', $auditAttributes, 'Node cleanup failed: ' . $exception->getMessage());

                // Diskussion "terminated" vs. "failed" nach einem Node-Cleanup-
                // Fehler:
                //
                // An dieser Stelle sind Game-Server UND VM bereits entfernt:
                // serverDeletion lief vor deleteInstance, und deleteInstance
                // kehrt erst nach dem Destroy-Task zurück — sonst hätte der
                // Fehler die Methode vorher abgebrochen (der ausführende Job
                // markiert den Service dann ohnehin als "failed"). Gescheitert
                // ist hier also nur der Aufräum-Schritt des Node-Eintrags
                // (z. B. HasActiveServersException wegen verbliebener
                // Referenzen auf den Node).
                //
                // Wir markieren den Service in genau diesem Fall — Ressourcen
                // des Kunden bereits weg, nur das Aufräumen fehlgeschlagen —
                // als "failed" mit dem Hinweis "node cleanup failed, manual
                // review", damit der verwaiste Node nicht unsichtbar bleibt
                // und manuell geprüft werden kann. Läuft die Termination ohne
                // Node-Cleanup-Fehler durch, bleibt es beim sauberen
                // "terminated".
                Log::warning('Node cleanup failed during service termination — manual review required.', [
                    'game_service_id' => $service->id,
                    'node_id' => $node->id,
                    'exception' => $exception->getMessage(),
                ]);

                $service->update(['status' => GameService::STATUS_FAILED]);

                return;
            }
        }

        $service->update(['status' => GameService::STATUS_TERMINATED]);
    }

    public function resize(GameService $service, int $cpu, int $memory, int $disk): void
    {
        $instance = $service->computeInstance;

        // Disk-Shrinking ist nicht unterstützt: Proxmox kann Verkleinerungen
        // nicht durchführen (und würde Kundendaten zerstören). Früh und sauber
        // als ValidationException ablehnen, BEVOR irgendeine Änderung passiert.
        // Der Provider prüft das zusätzlich live gegen den Hypervisor als
        // zweiten Riegel (falls der DB-Wert veraltet ist).
        if ($instance && $disk > 0 && $disk < $instance->disk) {
            throw ValidationException::withMessages(['disk' => ['Disk shrinking is not supported.']]);
        }

        // Vorher-Werte für den Audit-Eintrag erfassen, bevor irgendwelche
        // Updates die Original-Attribute überschreiben.
        $before = ['cpu' => $instance?->cpu, 'memory' => $instance?->memory, 'disk' => $instance?->disk];

        if ($instance) {
            $this->provider($instance)->resizeInstance(
                $instance->vmid,
                $instance->host?->external_id ?? $instance->host?->name,
                $cpu,
                $memory,
                $disk
            );

            $instance->update(['cpu' => $cpu, 'memory' => $memory, 'disk' => $disk]);

            if ($instance->node) {
                $instance->node->update(['memory' => $memory, 'disk' => $disk]);
            }
        }

        if ($service->server) {
            // Game-Server-Limits über den BuildModificationService setzen statt
            // den Server direkt zu updaten: er transagiert die Änderung, baut
            // die Wings-Konfiguration und synchronisiert die neuen Limits live
            // zum Wings-Daemon (Daemons-Fehler werden geloggt, breiten die
            // DB-Änderung aber nicht ab — Wings zieht die Konfiguration beim
            // nächsten Boot selbst).
            //
            // Einheiten: VM-Disk zählt in GB (Proxmox), der Game-Server-Limit
            // in MB (Pterodactyl-Build). Das System-Reserve zwischen VM- und
            // Game-Disk bleibt beim Resize erhalten (differenzgetreu skaliert),
            // damit die VM-Systemplatte nicht mitwächst.
            //
            // Die vorhandenen Limits (Datenbanken/Allocations/Backups) werden
            // explizit durchgereicht, da der Service sie sonst auf seine
            // Defaults (0/0/0) zurücksetzen würde.
            $profile = $service->profile;
            $diskReserveMb = $profile ? max(0, $profile->disk * 1024 - $profile->game_disk) : 0;

            $this->buildModification->handle($service->server, [
                'cpu' => $cpu,
                'memory' => max(0, $memory - ($profile?->system_reserve ?? 0)),
                'disk' => max(1024, $disk * 1024 - $diskReserveMb),
                'database_limit' => $service->server->database_limit,
                'allocation_limit' => $service->server->allocation_limit,
                'backup_limit' => $service->server->backup_limit,
            ]);
        }

        $this->audit->record('service.resize', [
            'compute_instance_id' => $instance?->id,
            'vmid' => $instance?->vmid,
            'target_type' => 'game_service',
            'target_id' => (string) $service->id,
            'before' => $before,
            'after' => ['cpu' => $cpu, 'memory' => $memory, 'disk' => $disk],
        ]);
    }

    protected function provider(ComputeInstance $instance): \Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface
    {
        $cluster = $instance->cluster;

        if (!$cluster) {
            throw new InfrastructureException('This compute instance is not associated with an infrastructure cluster.');
        }

        return $this->providerManager->for($cluster);
    }
}
