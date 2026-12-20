<?php

namespace Pterodactyl\Services\Infrastructure;

use Pterodactyl\Models\InfrastructureCluster;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Encryption\DecryptException;
use Pterodactyl\Services\Infrastructure\Proxmox\ProxmoxClient;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;
use Pterodactyl\Services\Infrastructure\Fake\FakeInfrastructureProvider;
use Pterodactyl\Contracts\Infrastructure\InfrastructureProviderInterface;
use Pterodactyl\Services\Infrastructure\Proxmox\ProxmoxInfrastructureProvider;

/**
 * Resolves the correct InfrastructureProviderInterface implementation for a
 * given cluster. This is the internal technical abstraction: clusters carry
 * their own connection configuration, and this manager turns a cluster into
 * the concrete provider implementation (Proxmox, fake/demo, ...).
 */
class InfrastructureProviderManager
{
    public function __construct(protected Encrypter $encrypter)
    {
    }

    /**
     * Build the provider implementation for the given cluster.
     *
     * @throws InfrastructureException
     */
    public function for(InfrastructureCluster $cluster): InfrastructureProviderInterface
    {
        return match ($cluster->type) {
            InfrastructureCluster::TYPE_FAKE => new FakeInfrastructureProvider($cluster->name),
            InfrastructureCluster::TYPE_PROXMOX => $this->buildProxmox($cluster),
            default => throw new InfrastructureException(sprintf('Unsupported infrastructure provider type "%s".', $cluster->type)),
        };
    }

    protected function buildProxmox(InfrastructureCluster $cluster): ProxmoxInfrastructureProvider
    {
        if (empty($cluster->api_url) || empty($cluster->auth_user)) {
            throw new InfrastructureException('This Proxmox cluster is missing connection details (API URL or token user).');
        }

        // Validate the URL up front so administrators get a clear message
        // instead of an obscure Guzzle error on the first request.
        $this->assertValidApiUrl($cluster->api_url);

        try {
            $token = null;
            if (!empty($cluster->auth_token)) {
                $token = $this->encrypter->decrypt($cluster->auth_token);
            }
        } catch (DecryptException) {
            // Corrupted ciphertext (e.g. APP_KEY rotated) — surface an
            // actionable message instead of a cryptic decrypt failure.
            throw new InfrastructureException('The stored API token could not be decrypted; re-enter the token in the cluster settings.');
        }

        if (empty($token)) {
            throw new InfrastructureException('This Proxmox cluster has no API token configured.');
        }

        $client = new ProxmoxClient(
            baseUrl: $cluster->api_url,
            authUser: $cluster->auth_user,
            authToken: $token,
            tlsVerify: $cluster->tls_verify,
            fingerprint: $cluster->tls_fingerprint,
            timeout: $cluster->timeout ?? 15,
        );

        return new ProxmoxInfrastructureProvider($client);
    }

    /**
     * Ensure the API URL is a usable absolute URL (scheme + host) so that
     * misconfigured clusters fail fast with an actionable message.
     *
     * @throws InfrastructureException
     */
    protected function assertValidApiUrl(string $apiUrl): void
    {
        $parts = parse_url(trim($apiUrl));

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InfrastructureException('The cluster API URL must be a full URL including scheme and host, e.g. https://pve.example.com:8006.');
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new InfrastructureException('The cluster API URL scheme must be http or https.');
        }
    }
}
