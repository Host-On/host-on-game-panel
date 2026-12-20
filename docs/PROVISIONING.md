# Provisioning

This document describes the asynchronous provisioning workflow, retry and
rollback behaviour.

## States

High-level job statuses: `pending`, `running`, `completed`, `failed`,
`waiting_for_bootstrap`, `rolled_back`.

Step timeline (ordered):

```text
selecting_host → creating_vm → configuring_vm → starting_vm → waiting_for_vm
→ configuring_network → registering_node → bootstrapping → installing_wings
→ creating_allocations → creating_game_server → installing_game
→ starting_game → verifying
```

Every step writes a `provisioning_steps` record with its status, a human
message and (where applicable) the external ID (Proxmox task UPID, node ID,
server ID).

## Resumability

The state machine is idempotent and resumable. External IDs are persisted as
soon as they are created:

- VMID and compute instance are recorded during `creating_vm`.
- The Wings node ID during `registering_node`.
- The server ID during `creating_game_server`.

If a later step fails (or the worker crashes), retrying resumes from the first
incomplete step rather than duplicating resources. Step guards check the
recorded external IDs to determine what has already completed.

## Failure handling

On failure the job is marked `failed`, the error is stored (actionable and
sanitized — e.g. `Proxmox task UPID:... timed out after 180s while cloning VM
18242 on pve-game04`) and the step is marked `failed`. Resources are **not**
deleted automatically on a transient error.

**Automatic early-phase rollback.** As a narrow exception, a job is rolled
back automatically when ALL of the following hold (the rollback heuristic):

- the job failed on its **very first attempt** (`attempt_count === 1`),
- the job is **younger than 5 minutes** (so the failure is still the initial
  provisioning attempt, not a retry),
- the compute instance was created (`vmid` and `compute_instance_id` recorded),
- no game server has been installed yet (`server?->installed_at === null`).

The rollback service itself re-validates ownership (VMID ↔ compute instance ↔
customer) and **never deletes anything while ownership/state is ambiguous** —
it then marks the job `failed` with a "manual review required" error and an
audit entry instead.

## Reaper (`hoston:reap-provisioning`)

Runs every minute (`withoutOverlapping`). It fails two kinds of stuck jobs
without destroying any infrastructure:

- jobs parked in `waiting_for_bootstrap` whose one-time bootstrap token has
  expired unused: the token is revoked and the job is failed with
  `Bootstrap callback not received within TTL; VM may need manual review.` —
  the VM is intentionally kept for manual inspection;
- jobs stuck in `running` for more than 30 minutes (worker crash): failed with
  `Job stalled (worker crash?). Retry available.`

## Retry

Administrators (or the API) can re-queue a failed job. The job transitions back
to `pending` and `ProcessProvisioningJob` continues from the correct step.

## Queue workers

Both provisioning and lifecycle jobs run on the `standard` queue:

- `ProcessProvisioningJob` — executes the provisioning state machine.
- `ProcessLifecycleAction` — executes Billing-API lifecycle actions
  (`suspend`, `unsuspend`, `resize`, `terminate`) asynchronously.

Both set their queue explicitly (`onQueue('standard')` in the constructor), so
the default worker (`php artisan queue:work`) picks them up.

Because provisioning jobs are long-running (VM clone, Wings bootstrap can
take several minutes each), they can block lifecycle actions (suspend,
terminate) scheduled behind them on the same queue. In that case an additional
worker for a dedicated `provisioning` queue is recommended:

```bash
php artisan queue:work --queue=provisioning
```

Provisioning jobs would then have to be dispatched to that queue instead of
`standard`; lifecycle jobs stay on `standard` and are served without waiting
for provisioning.

## Rollback

For an unrecoverable failure, resources are cleaned in reverse order:

```text
game server → node → VM → IP allocation
```

Each completed phase is recorded in `provisioning_jobs.rollback_state`
(`server`, `node`, `vm`, `ip`, `complete`) so a partially completed rollback is
visible and can be resumed. Game licenses allocated to the service are
returned to their pool as a best-effort final step.

Resources whose ownership/state is ambiguous are never deleted automatically;
they are flagged for manual review. Ambiguity means e.g. the job has no VMID
but a compute instance record exists, the recorded VMIDs disagree, or the
instance belongs to another customer. In these cases the rollback aborts
before destroying anything, writes a `provisioning.rollback` failure audit
entry and marks the job `failed` with a "manual review required" error.

## Real mode (production Proxmox)

On a real cluster the flow is fully automated:

1. Before the clone, the panel issues a one-time bootstrap token and generates
   a Cloud-Init user-data script. The script is uploaded to the node's snippet
   storage (`config/hoston.wings.snippet_storage`, default `local`) and attached
   to the VM via `cicustom`.
2. The node is registered **before** the VM starts, so the VM can fetch its
   Wings configuration on first boot. The node FQDN is the VM's **public game
   IP** (routable), not the internal management address — the panel has to be
   able to reach Wings.
3. On first boot the VM's script installs Docker + Wings, fetches the node
   configuration from the panel using the token (`POST /api/hoston/bootstrap`)
   and starts Wings. The panel consumes the token and resumes the job.
   The script only writes `config.yml` if the callback actually delivered a
   valid configuration (retry loop, 10 min) and runs a Wings health check
   (`https://localhost:8080`, 30 × 10 s) afterwards; on any failure it drops a
   `/var/lib/pterodactyl/BOOTSTRAP_FAILED` marker and exits non-zero, which
   makes a silently broken VM detectable.
4. The game server is created and registered on its Wings node
   (`DaemonServerRepository::create`) — the egg installation runs through the
   standard Wings mechanism and reports back via the install callback, which
   activates the game service.

The token expires, is single-use and scoped to the job. The snippet is deleted
after provisioning.

### License variables

If the game catalog requires a commercial license (`requires_license`), the
license key is written into the server's egg variable environment so Wings
receives it. The corresponding `egg_variables` record (`env_variable` matching
the catalog's `license_variable`, or the license pool's) is forced to
`user_viewable = 0` / `user_editable = 0` during provisioning, because the
client API exposes exactly the viewable egg variables. The key itself stays in
`server_variables` for Wings; it never reaches the customer API.

## Demo mode

When the selected provider is `fake`, the entire flow (including Wings
installation and Egg install) is simulated but still creates real Pterodactyl
records so the resulting server is fully usable in the customer UI. Demo mode
is an explicit development/preview configuration and is not a substitute for
the real Proxmox provider.
