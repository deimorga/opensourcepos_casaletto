<?php

namespace App\Database\Migrations;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Migration;
use Config\OSPOS;
use Throwable;

/**
 * Seeds the settings of the sales agent, with the agent off.
 *
 *   sales_agent_enable          the whole feature. Off, the register shows no panel.
 *   sales_agent_daily_limit     messages per day and business (a cap on cost).
 *   sales_agent_quantity_alert  a quantity above this is flagged to the seller as unusual.
 *
 * Code reads every key with `?? default` anyway: Config\OSPOS caches the settings map per tenant, and
 * a tenant can run the new code against a cache that predates this migration.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md section 2.
 */
class Migration_AddSalesAgentConfigKeys extends Migration
{
    private const TABLE   = 'app_config';
    public const DEFAULTS = [
        'sales_agent_enable'         => '0',
        'sales_agent_daily_limit'    => '300',
        'sales_agent_quantity_alert' => '20',
    ];

    /**
     * Perform a migration step.
     */
    public function up(): void
    {
        $seeded = 0;

        foreach (self::DEFAULTS as $key => $value) {
            // Never overwrite: a business may already have configured it.
            if ($this->exists($key)) {
                continue;
            }

            $this->db->table(self::TABLE)->insert(['key' => $key, 'value' => $value]);
            $seeded++;
        }

        $this->report('AddSalesAgentConfigKeys: ' . $seeded . ' of ' . count(self::DEFAULTS) . ' setting(s) seeded; existing values left alone.');

        $this->refreshSettingsCache();
    }

    /**
     * Revert a migration step. Only untouched defaults are removed: a value somebody changed is data.
     */
    public function down(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            $this->db->table(self::TABLE)
                ->where('key', $key)
                ->where('value', $value)
                ->delete();
        }

        $this->refreshSettingsCache();
    }

    private function exists(string $key): bool
    {
        return $this->db->table(self::TABLE)->where('key', $key)->countAllResults() > 0;
    }

    private function refreshSettingsCache(): void
    {
        try {
            config(OSPOS::class)->update_settings();
        } catch (Throwable $e) {
            $this->report('  ! AddSalesAgentConfigKeys: could not refresh the settings cache (' . $e->getMessage() . '). Clear it by hand for this tenant.');
            log_message('warning', 'AddSalesAgentConfigKeys: settings cache not refreshed: ' . $e->getMessage());
        }
    }

    private function report(string $message): void
    {
        if (is_cli()) {
            CLI::write($message);
        }
    }
}
