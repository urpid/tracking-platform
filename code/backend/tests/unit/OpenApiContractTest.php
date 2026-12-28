<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class OpenApiContractTest extends TestCase
{
    private string $contract;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/openapi/openapi.yaml';
        $this->contract = (string) file_get_contents($path);
        self::assertNotSame('', $this->contract);
    }

    public function testContractDescribesTheRealQueryDispatcherAndLogicalOperations(): void
    {
        self::assertStringContainsString('openapi: 3.1.0', $this->contract);
        self::assertStringContainsString('  /index.php:', $this->contract);
        self::assertStringContainsString('name: route', $this->contract);
        self::assertStringContainsString('x-route-operations:', $this->contract);
        self::assertStringContainsString('route: api/v1/positions', $this->contract);
        self::assertStringContainsString('route: api/v1/commands/{command_id}/result', $this->contract);
        self::assertStringContainsString('route: api/v1/firmware/{assignment_id}/download', $this->contract);
        self::assertStringContainsString('route: api/v1/apn-data/{assignment_id}/download', $this->contract);
        self::assertStringContainsString('    ApnDataDescriptor:', $this->contract);
        self::assertStringContainsString('    ApnDataUpdatePayload:', $this->contract);
        self::assertStringNotContainsString('  /api/v1/positions:', $this->contract);
    }

    public function testContractKeepsDeviceLimitsIdentityAndRetryRules(): void
    {
        self::assertStringContainsString('maxItems: 100', $this->contract);
        self::assertStringContainsString("enum: [gnss-raw-v1, gnss-summary-v1]", $this->contract);
        self::assertStringContainsString("pattern: '^(?:0|[1-9][0-9]{0,19})$'", $this->contract);
        self::assertStringNotContainsString("pattern: '^[0-9a-f]{32}$'", $this->contract);
        self::assertStringContainsString('maximum: 9007199254740991', $this->contract);
        self::assertStringContainsString('const: 60', $this->contract);
        self::assertStringContainsString('default: 900', $this->contract);
        self::assertStringContainsString('position_identity_conflict', $this->contract);
        self::assertStringContainsString("const: account_suspended", $this->contract);
    }

    public function testApnExamplesUseTheExactDescriptorAndDownloadContract(): void
    {
        $directory = dirname(__DIR__, 2) . '/openapi/examples/';
        $result = json_decode((string) file_get_contents($directory . 'apn-data-result.json'), true, 16, JSON_THROW_ON_ERROR);
        $hardware = json_decode((string) file_get_contents($directory . 'hardware-apn-data.json'), true, 16, JSON_THROW_ON_ERROR);
        $reply = json_decode((string) file_get_contents($directory . 'apn-data-command.json'), true, 16, JSON_THROW_ON_ERROR);
        $descriptor = \TrackingPlatform\ApnData\ApnDataDescriptor::parse($result['result']);
        $embedded = \TrackingPlatform\ApnData\ApnDataDescriptor::parse($hardware['result']['apn_data']);
        self::assertSame('package', $descriptor->source);
        self::assertNull($embedded->packageSha256);
        self::assertSame('apn_data_update', $reply['command']['type']);
        self::assertSame($descriptor->logicSha256, $reply['command']['logic_sha256']);
        self::assertSame($descriptor->providerSchema, $reply['command']['provider_schema']);
        self::assertSame($descriptor->packageSha256, $reply['command']['sha256']);
        self::assertStringContainsString('api%2Fv1%2Fapn-data%2Fapa_', $reply['command']['download_url']);
    }

    public function testYamlTimestampPatternsAcceptCanonicalUtcMilliseconds(): void
    {
        preg_match_all("/pattern: '([^']+)'/", $this->contract, $matches);
        $patterns = array_values(array_filter($matches[1], static fn(string $pattern): bool => str_contains($pattern, 'd{4}')));
        self::assertCount(2, $patterns);
        foreach ($patterns as $pattern) {
            // YAML single-quoted scalars preserve backslashes literally.
            self::assertSame(1, preg_match('~' . $pattern . '~D', '2026-10-15T12:00:00.000Z'));
            self::assertSame(0, preg_match('~' . $pattern . '~D', '2026-10-15T12:00:00Z'));
            self::assertSame(0, preg_match('~' . $pattern . '~D', '2026-10-15T12:00:00.000+02:00'));
        }
    }
}
