// Helpers for interpreting Host-On.Games service and provisioning states.
import { HostOnProvisioning, HostOnService } from '@/api/hoston/types';

// GameService statuses that mean the service is not usable yet.
export const ACTIVE_PROVISIONING_STATUSES = ['pending', 'provisioning', 'terminating'];

// ProvisioningJob statuses that mean work is still in progress. These include
// statuses reported by the backend (e.g. waiting_for_bootstrap) and the known
// transitional job statuses.
export const ACTIVE_JOB_STATUSES = ['pending', 'running', 'waiting_for_bootstrap', 'rolling_back'];

/**
 * Whether any of the services is currently being provisioned or failed so that
 * it needs a customer's attention.
 */
export const isProvisioningActive = (services?: HostOnService[]): boolean =>
    (services || []).some(
        (service) =>
            ACTIVE_PROVISIONING_STATUSES.includes(service.status) ||
            (service.provisioning !== null && ACTIVE_JOB_STATUSES.includes(service.provisioning.status))
    );

/**
 * Polling interval in milliseconds for the services list: poll quickly while
 * something is being provisioned, otherwise back off to a slow interval.
 */
export const servicesRefreshInterval = (services?: HostOnService[]): number =>
    isProvisioningActive(services) ? 5000 : 30000;

const capitalize = (value: string): string => value.charAt(0).toUpperCase() + value.slice(1);

/**
 * Turns a machine status such as 'waiting_for_bootstrap' into 'Waiting for bootstrap'.
 */
export const formatStatus = (status: string): string => capitalize(status.replace(/_/g, ' '));

const STEP_LABELS: Record<string, string> = {
    selecting_host: 'Selecting host',
    creating_vm: 'Creating virtual machine',
    configuring_vm: 'Configuring virtual machine',
    starting_vm: 'Starting virtual machine',
    waiting_for_vm: 'Waiting for virtual machine',
    bootstrapping: 'Bootstrapping system',
    installing_wings: 'Installing Wings',
    registering_node: 'Registering node',
    configuring_network: 'Configuring network',
    creating_allocations: 'Creating allocations',
    creating_game_server: 'Creating game server',
    installing_game: 'Installing game',
    starting_game: 'Starting game server',
    verifying: 'Verifying installation',
};

/**
 * Turns a machine step name such as 'creating_game_server' into 'Creating game server'.
 */
export const formatStep = (step: string | null): string => {
    if (!step) {
        return 'Preparing provisioning';
    }

    return STEP_LABELS[step] ?? capitalize(step.replace(/_/g, ' '));
};

/**
 * Number of finished steps (success or skipped) against the total step count.
 */
export const stepProgress = (provisioning: HostOnProvisioning): { done: number; total: number } => {
    const steps = provisioning.steps || [];
    const done = steps.filter((step) => step.status === 'success' || step.status === 'skipped').length;

    return { done, total: steps.length };
};

/**
 * Whether a provisioning job has finished (successfully or not).
 */
export const isProvisioningFinished = (provisioning: HostOnProvisioning): boolean =>
    ['completed', 'failed', 'rolled_back'].includes(provisioning.status);

/**
 * Whether a provisioning job is still making progress.
 */
export const isProvisioningRunning = (provisioning: HostOnProvisioning): boolean =>
    ACTIVE_JOB_STATUSES.includes(provisioning.status);
