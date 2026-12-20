<?php

namespace Pterodactyl\Services\Infrastructure\Tls;

use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;

/**
 * Implements real certificate fingerprint pinning for Proxmox endpoints.
 *
 * Proxmox provides a certificate fingerprint in the form "sha256!AA:BB:..."
 * which administrators copy from the host. When full TLS chain verification
 * is disabled (self-signed cluster certificates), the fingerprint is the only
 * protection against machine-in-the-middle attacks — so it must actually be
 * verified, not just stored.
 *
 * Pinning pattern: ProxmoxClient opens a one-off TLS connection with
 * capture_peer_cert, compares the peer certificate fingerprint against the
 * pinned value and refuses to send any API request on mismatch.
 */
class FingerprintVerifier
{
    /**
     * Hex length of a lowercase fingerprint for the supported algorithms.
     */
    protected const ALGORITHM_LENGTHS = [
        'sha256' => 64,
        'sha1' => 40,
    ];

    /**
     * Compare a peer certificate (PEM) against an expected fingerprint.
     *
     * Supported expected formats (normalization is case-insensitive and
     * strips colons/spaces):
     *   - "sha256!AA:BB:CC..." (Proxmox convention, SHA-256)
     *   - "sha1!AA:BB:CC..."   (Proxmox convention, SHA-1)
     *   - "AABBCC..."          (bare hex; the algorithm is detected from
     *                           the hex length: 64 chars = SHA-256, 40 = SHA-1)
     *
     * @return bool true when the fingerprint matches, false on any mismatch
     *              or unrecognizable input (never throws)
     */
    public static function verify(string $expectedFingerprint, string $peerCertificatePem): bool
    {
        if (trim($peerCertificatePem) === '') {
            return false;
        }

        $expected = self::normalizeExpected($expectedFingerprint);
        if ($expected === null) {
            return false;
        }

        [$algorithm, $hex] = $expected;

        // Suppressed: on invalid PEM input openssl emits a warning which the
        // framework would escalate to an exception — verify() must NEVER throw.
        $actual = @openssl_x509_fingerprint($peerCertificatePem, $algorithm);
        if ($actual === false) {
            return false;
        }

        return hash_equals($hex, $actual);
    }

    /**
     * Open a one-off TLS connection to the endpoint, capture the peer
     * certificate and verify its fingerprint against the pinned value.
     *
     * @throws InfrastructureException when the connection fails, no
     *                                 certificate is presented or the fingerprint does not match
     */
    public static function assertHostMatches(string $host, int $port, string $expectedFingerprint, int $timeoutSeconds = 10): void
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                // Chain verification is deliberately off here: pinning exists
                // precisely for endpoints whose chain we cannot verify.
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'timeout' => $timeoutSeconds,
            ],
        ]);

        $socket = @stream_socket_client(
            sprintf('ssl://%s:%d', $host, $port),
            $errorCode,
            $errorMessage,
            $timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            throw new InfrastructureException(sprintf('Could not connect to %s:%d to verify the pinned TLS fingerprint: %s', $host, $port, $errorMessage !== '' ? $errorMessage : ('error ' . $errorCode)));
        }

        try {
            $params = stream_context_get_params($socket);
            $certificate = $params['options']['ssl']['peer_certificate'] ?? null;

            if (empty($certificate)) {
                throw new InfrastructureException(sprintf('The endpoint %s:%d did not present a TLS certificate; fingerprint pinning is not possible.', $host, $port));
            }

            openssl_x509_export($certificate, $pem);

            if (!self::verify($expectedFingerprint, $pem)) {
                throw new InfrastructureException(sprintf('TLS fingerprint mismatch for %s:%d: the presented certificate does not match the pinned fingerprint. The endpoint may be spoofed.', $host, $port));
            }
        } finally {
            fclose($socket);
        }
    }

    /**
     * Normalize an expected fingerprint and detect its algorithm.
     *
     * @return array{0: string, 1: string}|null [algorithm, lowercase hex]
     *                                          or null when the format is unrecognizable
     */
    protected static function normalizeExpected(string $fingerprint): ?array
    {
        $value = strtolower(trim($fingerprint));
        if ($value === '') {
            return null;
        }

        $algorithm = null;
        if (str_starts_with($value, 'sha256!')) {
            $algorithm = 'sha256';
            $value = substr($value, 7);
        } elseif (str_starts_with($value, 'sha1!')) {
            $algorithm = 'sha1';
            $value = substr($value, 5);
        }

        // Strip Proxmox-style colon separators and any stray whitespace.
        $value = str_replace([':', ' '], '', $value);

        if (!preg_match('/^[0-9a-f]+$/', $value)) {
            return null;
        }

        if ($algorithm === null) {
            // No prefix: detect the algorithm from the hex length.
            $algorithm = array_search(strlen($value), self::ALGORITHM_LENGTHS, true);
            if ($algorithm === false || $algorithm === null) {
                return null;
            }
        } elseif (strlen($value) !== self::ALGORITHM_LENGTHS[$algorithm]) {
            // A prefix plus a hex length that cannot belong to it is garbage.
            return null;
        }

        return [$algorithm, $value];
    }
}
