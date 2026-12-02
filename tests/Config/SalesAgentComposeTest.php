<?php

namespace Tests\Config;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Production must never run the sales agent's simulated model or simulated speech to text.
 *
 * The simulated drivers (`fake`) exist for tests and for the owner's trial on staging: they answer
 * without understanding anything. In production a seller would get a made-up order. The switch is an
 * environment variable, so the guard is on the compose file that sets it: no default and no value of
 * `fake` for any SALES_AGENT_* driver in docker-compose.prod.yml. The server's .env is outside the
 * repository; the deploy checklist (docs/Tecnico/agente-de-ventas.md §17) covers it.
 *
 * And no key in either compose file: the repository is public.
 *
 * @internal
 */
final class SalesAgentComposeTest extends CIUnitTestCase
{
    public function testProductionNeverDefaultsToTheSimulatedDrivers(): void
    {
        $compose = $this->read('docker-compose.prod.yml');

        $this->assertMatchesRegularExpression('/SALES_AGENT_AI_DRIVER=/', $compose, 'The production compose must declare the AI driver.');
        $this->assertDoesNotMatchRegularExpression('/SALES_AGENT_[A-Z_]*DRIVER=[^\n]*fake/i', $compose);
        $this->assertDoesNotMatchRegularExpression('/SALES_AGENT_FAKE_/', $compose);
    }

    public function testStagingDefaultsToTheSimulatedDrivers(): void
    {
        $compose = $this->read('docker-compose.staging.yml');

        $this->assertStringContainsString('SALES_AGENT_AI_DRIVER=${SALES_AGENT_AI_DRIVER:-fake}', $compose);
        $this->assertStringContainsString('SALES_AGENT_STT_DRIVER=${SALES_AGENT_STT_DRIVER:-fake}', $compose);
    }

    /**
     * The model key and its monthly spend cap are one for the whole platform. Production names the
     * businesses that may use it -- by default only the pilot -- and never defaults to every business;
     * it also declares the platform's ceiling on the daily limit.
     */
    public function testProductionNeverDefaultsToEveryBusiness(): void
    {
        $compose = $this->read('docker-compose.prod.yml');

        $this->assertStringContainsString('SALES_AGENT_TENANTS=${SALES_AGENT_TENANTS:-ospos}', $compose);
        $this->assertDoesNotMatchRegularExpression('/SALES_AGENT_TENANTS=[^\n]*\*/', $compose);
        $this->assertStringContainsString('SALES_AGENT_MAX_DAILY=${SALES_AGENT_MAX_DAILY:-300}', $compose);
    }

    public function testStagingAllowsEveryBusiness(): void
    {
        $compose = $this->read('docker-compose.staging.yml');

        $this->assertStringContainsString('SALES_AGENT_TENANTS=${SALES_AGENT_TENANTS:-*}', $compose);
        $this->assertStringContainsString('SALES_AGENT_MAX_DAILY=${SALES_AGENT_MAX_DAILY:-', $compose);
    }

    public function testNoComposeFileCarriesAKey(): void
    {
        foreach (['docker-compose.prod.yml', 'docker-compose.staging.yml'] as $file) {
            $compose = $this->read($file);

            $this->assertStringContainsString('ANTHROPIC_API_KEY=${ANTHROPIC_API_KEY:-}', $compose, $file);
            $this->assertDoesNotMatchRegularExpression('/sk-ant-/', $compose, $file);
        }
    }

    private function read(string $file): string
    {
        $path = ROOTPATH . $file;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
