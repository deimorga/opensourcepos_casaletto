<?php

namespace App\Database\Migrations;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Migration;
use Config\OSPOS;
use Throwable;

/**
 * Seeds how long the sales agent's message log is kept:
 *
 *   sales_agent_retention_days   days a row of sales_agent_messages is kept (default 90).
 *
 * What a seller types or says is free text tied to the employee, and it can carry a customer's data
 * («domicilio para Carlos, cel 300…»); Colombian Ley 1581 de 2012 does not allow keeping that for ever.
 * Sales_agent_message::log_message() deletes the expired rows as it writes a new one: no cron and no
 * new service.
 *
 * A new migration and not a change to 20261202020000_AddSalesAgentConfigKeys: that one may already have
 * run on a database. Code reads the key with `?? '90'` anyway (the settings cache can predate this).
 */
class Migration_AddSalesAgentRetentionKey extends Migration
{
    private const TABLE   = 'app_config';
    public const DEFAULTS = [
        'sales_agent_retention_days' => '90',
    ];

    /**
     * Perform a migration step.
     */
    public function up(): void
    {
        $seeded = 0;

        foreach (self::DEFAULTS as $key => $value) {
            // Never overwrite: a business may already have configured it.
            if ($this->db->table(self::TABLE)->where('key', $key)->countAllResults() > 0) {
                continue;
            }

            $this->db->table(self::TABLE)->insert(['key' => $key, 'value' => $value]);
            $seeded++;
        }

        $this->report('AddSalesAgentRetentionKey: ' . $seeded . ' of ' . count(self::DEFAULTS) . ' setting(s) seeded; existing values left alone.');

        $this->refreshSettingsCache();
    }

    /**
     * Revert a migration step. Only an untouched default is removed: a value somebody changed is data.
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

    private function refreshSettingsCache(): void
    {
        try {
            config(OSPOS::class)->update_settings();
        } catch (Throwable $e) {
            $this->report('  ! AddSalesAgentRetentionKey: could not refresh the settings cache (' . $e->getMessage() . '). Clear it by hand for this tenant.');
            log_message('warning', 'AddSalesAgentRetentionKey: settings cache not refreshed: ' . $e->getMessage());
        }
    }

    private function report(string $message): void
    {
        if (is_cli()) {
            CLI::write($message);
        }
    }
}
