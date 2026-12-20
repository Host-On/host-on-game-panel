// Customer-facing Host-On.Games service types, matching the responses of
// GET /api/client/hoston/services and GET /api/client/hoston/services/{uuid}.

export interface HostOnProfile {
    name: string;
    slug: string;
    infrastructure_type: string;
    cpu: number;
    memory: number;
    disk: number;
    game_memory: number;
    price: string | null;
}

export interface HostOnLocation {
    short: string;
    long: string | null;
}

export interface HostOnServerRef {
    identifier: string;
    uuid: string;
    name: string | null;
}

export interface HostOnProvisioningStep {
    step: string;
    status: string;
    message: string | null;
    finished_at: string | null;
}

export interface HostOnProvisioning {
    status: string;
    current_step: string | null;
    error: string | null;
    steps: HostOnProvisioningStep[];
}

export interface HostOnService {
    id: string;
    name: string;
    status: string;
    compute_instance_id: number | null;
    created_at: string;
    profile: HostOnProfile | null;
    location: HostOnLocation | null;
    server: HostOnServerRef | null;
    provisioning: HostOnProvisioning | null;
}

export interface HostOnInfrastructure {
    location: string | null;
    cpu: number;
    memory_mb: number;
    disk_gb: number;
    public_ip: string | null;
    vm_status: string | null;
    infrastructure_type: string | null;
}

export interface HostOnServiceDetail extends HostOnService {
    infrastructure: HostOnInfrastructure | null;
}
