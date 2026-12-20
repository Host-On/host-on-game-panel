<?php

namespace Pterodactyl\Tests\Unit\Services\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\Tests\TestCase;
use Pterodactyl\Services\Infrastructure\Provisioning\ProvisioningService;
use Pterodactyl\Exceptions\Infrastructure\InfrastructureException;

class PortRangeParserTest extends TestCase
{
    #[DataProvider('singlePortProvider')]
    public function test_single_ports_are_preserved(array $input, array $expected): void
    {
        $this->assertSame($expected, ProvisioningService::parsePorts($input));
    }

    public static function singlePortProvider(): array
    {
        return [
            'plain integer' => [[25565], [25565]],
            'string with protocol' => [['27015/udp'], [27015]],
            'tcp suffix' => [['25565/tcp'], [25565]],
            'mixed list' => [[25565, '27015/udp', 7787], [25565, 27015, 7787]],
            'empty falls back to default' => [[], [25565]],
            'only invalid entries falls back' => [['abc', ''], [25565]],
        ];
    }

    public function test_range_is_expanded_into_individual_ports(): void
    {
        $this->assertSame(
            [27015, 27016, 27017, 27018, 27019, 27020],
            ProvisioningService::parsePorts(['27015-27020'])
        );
    }

    public function test_range_with_protocol_suffix_is_expanded(): void
    {
        $this->assertSame(
            range(10823, 10826),
            ProvisioningService::parsePorts(['10823-10826/udp'])
        );
    }

    public function test_reversed_range_is_normalized(): void
    {
        $this->assertSame(
            [7000, 7001, 7002],
            ProvisioningService::parsePorts(['7002-7000'])
        );
    }

    public function test_range_is_not_concatenated_like_the_old_digit_stripping_parser(): void
    {
        // Regression: the old parser stripped all non-digits, turning
        // "27015-27020" into the single nonsense port 2701527020.
        $parsed = ProvisioningService::parsePorts(['27015-27020']);

        $this->assertNotContains(2701527020, $parsed);
        $this->assertSame(6, count($parsed));
    }

    public function test_ranges_and_single_ports_can_be_combined(): void
    {
        $this->assertSame(
            [27015, 27016, 27017, 25565, 16261],
            ProvisioningService::parsePorts(['27015-27017', '25565/tcp', 16261])
        );
    }

    public function test_duplicate_ports_are_deduplicated(): void
    {
        $this->assertSame(
            [25565, 27015],
            ProvisioningService::parsePorts([25565, '25565/udp', 27015, '27015'])
        );
    }

    public function test_ranges_exceeding_the_guard_limit_are_rejected(): void
    {
        $this->expectException(InfrastructureException::class);
        $this->expectExceptionMessage('exceeds the maximum of 50 ports');

        ProvisioningService::parsePorts(['1000-1100']);
    }

    public function test_range_of_exactly_50_ports_is_accepted(): void
    {
        $this->assertSame(
            range(1000, 1049),
            ProvisioningService::parsePorts(['1000-1049'])
        );
    }
}
