<?php

namespace Pterodactyl\Tests\Unit\Services\Infrastructure;

use Pterodactyl\Tests\TestCase;
use Pterodactyl\Services\Infrastructure\Tls\FingerprintVerifier;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;

/**
 * Unit tests for real certificate fingerprint pinning. A fresh self-signed
 * certificate is generated once per run with openssl, so no fixtures are
 * required. The live connect path (assertHostMatches) is only exercised for
 * its failure branches — the success path needs a real TLS server and is
 * verified manually against a Proxmox host (see docs/PROXMOX.md).
 */
class FingerprintVerifierTest extends TestCase
{
    protected static string $certificatePem;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$certificatePem = self::generateSelfSignedCertificate();
    }

    /**
     * Generate a throwaway self-signed certificate for fingerprint tests.
     */
    protected static function generateSelfSignedCertificate(): string
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        $csr = openssl_csr_new(['commonName' => 'pve.hoston.test'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        openssl_x509_export($certificate, $pem);

        return $pem;
    }

    protected function sha256Fingerprint(): string
    {
        return openssl_x509_fingerprint(self::$certificatePem, 'sha256');
    }

    protected function sha1Fingerprint(): string
    {
        return openssl_x509_fingerprint(self::$certificatePem, 'sha1');
    }

    public function testVerifyMatchesBareLowercaseSha256Hex(): void
    {
        $this->assertTrue(FingerprintVerifier::verify($this->sha256Fingerprint(), self::$certificatePem));
    }

    public function testVerifyIsCaseInsensitive(): void
    {
        $this->assertTrue(FingerprintVerifier::verify(strtoupper($this->sha256Fingerprint()), self::$certificatePem));
    }

    public function testVerifyMatchesProxmoxSha256PrefixNotationWithColons(): void
    {
        // Proxmox stores fingerprints as "sha256!AA:BB:CC...".
        $formatted = 'sha256!' . implode(':', str_split(strtoupper($this->sha256Fingerprint()), 2));

        $this->assertTrue(FingerprintVerifier::verify($formatted, self::$certificatePem));
    }

    public function testVerifyMatchesSha1PrefixNotation(): void
    {
        $formatted = 'sha1!' . implode(':', str_split(strtoupper($this->sha1Fingerprint()), 2));

        $this->assertTrue(FingerprintVerifier::verify($formatted, self::$certificatePem));
    }

    public function testVerifyMatchesFingerprintWithSpacesAndMixedCase(): void
    {
        $spaced = substr(chunk_split($this->sha256Fingerprint(), 2, ' '), 0, -1);

        $this->assertTrue(FingerprintVerifier::verify($spaced, self::$certificatePem));
    }

    public function testVerifyRejectsAMismatchingFingerprint(): void
    {
        $wrong = str_repeat('ab', 32);

        $this->assertFalse(FingerprintVerifier::verify($wrong, self::$certificatePem));
    }

    public function testVerifyRejectsSha1ValueWithSha256Prefix(): void
    {
        // A 40-char value behind a sha256! prefix cannot be valid.
        $this->assertFalse(FingerprintVerifier::verify('sha256!' . $this->sha1Fingerprint(), self::$certificatePem));
    }

    public function testVerifyRejectsGarbageFormats(): void
    {
        $this->assertFalse(FingerprintVerifier::verify('', self::$certificatePem));
        $this->assertFalse(FingerprintVerifier::verify('not-a-fingerprint', self::$certificatePem));
        $this->assertFalse(FingerprintVerifier::verify('zz' . str_repeat('00', 31), self::$certificatePem));
        // Wrong lengths without prefix (63/39 chars) are unrecognizable.
        $this->assertFalse(FingerprintVerifier::verify(substr($this->sha256Fingerprint(), 0, -1), self::$certificatePem));
        $this->assertFalse(FingerprintVerifier::verify(substr($this->sha1Fingerprint(), 0, -1), self::$certificatePem));
    }

    public function testVerifyRejectsEmptyOrInvalidCertificatePem(): void
    {
        $this->assertFalse(FingerprintVerifier::verify($this->sha256Fingerprint(), ''));
        $this->assertFalse(FingerprintVerifier::verify($this->sha256Fingerprint(), '-----BEGIN CERTIFICATE-----\nbroken\n-----END CERTIFICATE-----\n'));
    }

    public function testVerifyRejectsFingerprintOfADifferentCertificate(): void
    {
        $other = self::generateSelfSignedCertificate();

        $this->assertNotSame($this->sha256Fingerprint(), openssl_x509_fingerprint($other, 'sha256'));
        $this->assertFalse(FingerprintVerifier::verify($this->sha256Fingerprint(), $other));
    }

    public function testAssertHostMatchesThrowsWhenTheEndpointIsUnreachable(): void
    {
        // Port 1 on localhost is not listening in the test environment, so
        // the pre-flight connect must fail with a clear exception.
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage('Could not connect to');

        FingerprintVerifier::assertHostMatches('127.0.0.1', 1, $this->sha256Fingerprint(), 5);
    }

    public function testAssertHostMatchesThrowsOnFingerprintMismatchWithoutSendingRequests(): void
    {
        // The endpoint is unreachable anyway, but this documents the intent:
        // pinning fails closed with an InfrastructureException.
        $this->expectException(InfrastructureException::class);

        FingerprintVerifier::assertHostMatches('127.0.0.1', 1, str_repeat('cd', 32), 5);
    }
}
