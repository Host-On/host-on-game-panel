# Proxmox VE Integration

The Host-On.Games Panel talks to Proxmox VE exclusively through its REST API
(`/api2/json`). It never shells out to `qm` or any other local binary.

## Provider configuration

Each `infrastructure_providers` record holds:

- `type` — `proxmox` (or `fake` for demo).
- `api_url` — base URL, e.g. `https://pve.example.com:8006`.
- `auth_user` — Proxmox API token user in `user@realm!tokenid` form.
- `auth_token` — the token secret, **encrypted at rest** via the framework
  encrypter and never exposed to the frontend or logs.
- `tls_verify` — TLS verification is **enabled by default**. Disabling it is
  only intended for development/mock systems.
- `tls_fingerprint` — optional certificate fingerprint for pinned environments.
- `timeout`, `location_id`, `enabled`, `maintenance_mode`.

## Authentication

Requests use the standard Proxmox token header:

```text
Authorization: PVEAPIToken=user@realm!tokenid=secret
```

Proxmox API tokens should be scoped to the minimum required privileges. The
root password is never used or stored.

## Supported operations

`ProxmoxInfrastructureProvider` implements the full
`InfrastructureProviderInterface`:

- `testConnection` — `GET /nodes`
- `getNodes` — `GET /nodes`
- `getNextVmId` — `GET /cluster/nextid`
- `createInstance` — `POST /nodes/{node}/qemu/{vmid}/clone` (QEMU/KVM); the
  clone task is awaited (`waitForTask`, 600 s) **before** `PUT .../config`
  (name/cpu/memory/net), `PUT .../resize` (disk) and Cloud-Init injection are
  applied — configuration against a VM that is still cloning fails.
- `start/stop/reboot` — `POST .../status/{start,shutdown,reboot}`. After a
  start the returned task UPID is polled for up to 60 s to catch an
  immediately failing start (e.g. lock errors); a task still running after
  that window is treated as a normal slow start, not an error.
- `deleteInstance` — `DELETE /nodes/{node}/qemu/{vmid}`; the destroy task is
  awaited (`waitForTask`, 600 s) so an IP is never released back into the
  pool while the hypervisor still holds it.
- `resizeInstance` — config + resize. Disk shrinking is detected up front
  (current root disk size from the VM config vs. target) and rejected with
  `InfrastructureException` — shrinking is unsupported and dangerous.
- `getInstanceStatus` — `GET .../status/current`
- `getMetrics` — `GET /nodes/{node}/status`
- `waitForTask` — polls `GET /nodes/{node}/tasks/{upid}/status`, throws on
  non-OK `exitstatus` and on timeout
- snapshots — `POST/GET/DELETE .../snapshot` and rollback

## VM creation

VMs are cloned from Cloud-Init enabled templates. The admin defines templates
via `infrastructure_templates` (template VMID, storage pool, bridge,
Cloud-Init + Wings bootstrap flags). Cloning supports full or linked clones.

Cloud-Init is used to set the instance hostname, network config (via
`ipconfig0`) and initial user. The one-time bootstrap token is **not** a
permanent credential baked into the template.

## Bootstrap

The template is expected to contain a small bootstrap unit that:

1. Reads the bootstrap token (delivered via Cloud-Init meta/user data).
2. Calls `POST {panel}/api/hoston/bootstrap` with the token.
3. Receives the Wings node configuration (uuid, token, YAML config).
4. Installs/configures Docker + Wings, then starts Wings.

The Panel-side endpoint (`BootstrapController`) validates the token once,
returns the node configuration, and resumes the provisioning job.

## Template requirements

Templates must be QEMU/KVM guests with **Cloud-Init** enabled. The panel
generates and uploads the Wings bootstrap script automatically — no manual
template preparation beyond Cloud-Init is required. The API token additionally
needs `Datastore` permissions on the snippet storage (default `local`).

## Security notes

- Tokens are encrypted at rest and never logged.
- TLS verification is on by default.
- **TLS fingerprint pinning (real verification):** when TLS verification is
  disabled (`tls_verify = false`) **and** a `tls_fingerprint` is configured,
  the panel verifies the fingerprint *before the first API request*:
  `ProxmoxClient` opens a one-off TLS connection to the cluster
  (`FingerprintVerifier::assertHostMatches`), captures the peer certificate
  and compares its fingerprint against the pinned value. On mismatch — or
  when the cluster cannot be reached for the pre-flight check — an
  `InfrastructureException` is thrown and **no API request is sent** (fail
  closed).
  - Supported fingerprint formats (`FingerprintVerifier::verify`): the
    Proxmox conventions `sha256!AA:BB:CC...` and `sha1!AA:BB:CC...`, plus
    bare hex (algorithm detected from the length: 64 chars = SHA-256,
    40 = SHA-1). Normalization is case-insensitive and strips colons and
    spaces.
  - **Residual risk (documented trade-off):** the pinned pre-flight
    connection itself cannot verify the certificate chain (pinning exists
    precisely for endpoints whose chain we cannot verify). An attacker who
    is machine-in-the-middle *at the exact moment of the pre-flight check*
    could present a certificate matching a fingerprint the administrator
    copied from a compromised endpoint. This is the standard
    fingerprint-pinning pattern (trust-on-first-verified-use, no certificate
    transparency); all subsequent API traffic talks to the pinned endpoint.
    Full `tls_verify = true` remains the recommended default for production.
  - If TLS verification is disabled **without** a fingerprint, client
    construction logs a warning (`ProxmoxClient`): the API traffic is then
    unprotected and this must remain a development/mock-only setup.
- Errors returned from Proxmox are sanitized and never include secrets.
- Provisioning timeouts are bounded and produce actionable messages
  (e.g. the Proxmox task UPID, node and VMID).

### Concurrent provisioning (VMID races)

`GET /cluster/nextid` (`ProxmoxInfrastructureProvider::getNextVmId`) is a
plain read without any server-side reservation: two provisioning workers
asking at the same time can receive the **same VMID**, and both clones would
then collide in Proxmox. Run provisioning with one of the following
protections:

- **Serialize** provisioning: run the provisioning queue on a single worker
  so `getNextVmId()` → `clone` pairs cannot interleave; or
- **Partition the VMID range per worker** (e.g. worker 1 clones into
  200–299, worker 2 into 300–399) and let the panel pass an explicit VMID;
  or
- pre-reserve the VMID in the panel (`compute_instances`) before the clone
  and treat a Proxmox "VMID already in use" error as a retryable conflict.

The panel never picks a VMID on its own — it uses exactly the id the API
returned for that order — so the lock (or range partition) has to be
provided around the `getNextVmId()` call.

## Safety guarantees (what the panel does and does not touch)

This matters when connecting the panel to a **production** Proxmox server
that already hosts other VMs:

**Read-only actions** (safe on any cluster):

- Adding a cluster = a database record only. No API calls are made.
- "Test" = `GET /nodes`.
- "Sync Hosts" = `GET /nodes` (plus a DB upsert of host metadata).
- There is no background sync/cron: nothing happens automatically.

**Write actions** only run as part of an explicit provisioning order (or the
admin lifecycle operations), and they operate **exclusively** on the VMID
that the panel itself received from Proxmox (`GET /cluster/nextid`) for that
order:

- `POST /nodes/{node}/qemu/{template}/clone` with that `newid`.
- `PUT .../qemu/{vmid}/config`, `PUT .../qemu/{vmid}/resize` — only that VMID.
- `POST .../qemu/{vmid}/status/start|shutdown|reboot` — only that VMID.
- `DELETE .../qemu/{vmid}` — only during explicit termination, only the VMID
  stored on our `compute_instances` record.

The panel never enumerates the cluster's VMs to pick or delete anything, never
deletes by name, and never touches a VMID it did not create itself. If a
provisioning step fails, the created VM is **not** deleted automatically —
it is kept for manual review.

### Recommended production setup

1. Create a **restricted API token** in Proxmox (Datacenter → Permissions →
   API Tokens) with the minimum privileges needed:
   `Sys.Audit`, `VM.Clone`, `VM.Allocate`, `VM.Config.*`, `VM.PowerMgmt`,
   `VM.Audit`, `Datastore.Allocate` — scoped to the nodes/storage you want
   the panel to use. Without `VM.Allocate`/`VM.Clone` the panel can read and
   sync hosts but cannot create anything.
2. Add the cluster but leave it **disabled** (or use the read-only token) and
   run "Test" + "Sync Hosts" — these are read-only.
3. Enable the cluster only when you are ready for provisioning. A disabled
   cluster is excluded from placement and cannot receive orders.
