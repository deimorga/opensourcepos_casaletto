<?php

namespace App\Database\Migrations;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Migration;

/**
 * Who sent each message to the sales agent: `employee_id` on sales_agent_messages, with an index on
 * (employee_id, created_at).
 *
 * The per-employee-per-minute limit is a count of this table (messages of this employee in the last
 * 60 seconds) instead of CodeIgniter's Throttler: the Throttler read and then wrote a cache that could
 * fall back to `dummy` without a word, and then the limit let everything through. A row is logged
 * before any provider is called, so the count also sees the calls still in flight.
 *
 * Rows logged before this migration keep 0: nobody is throttled by them.
 *
 * A new migration and not a change to 20261202010000_AddSalesAgent: that one may already have run on a
 * database. See docs/Tecnico/agente-de-ventas-contratos.md section 2.
 */
class Migration_AddSalesAgentMessageEmployee extends Migration
{
    private const TABLE = 'sales_agent_messages';
    private const INDEX = 'idx_employee_created';

    /**
     * Columns this migration adds to sales_agent_messages, for the check against the model's
     * $allowedFields (tests/Database/SalesAgentMigrationTest.php).
     */
    public const WRITABLE_COLUMNS_ADDED = ['employee_id'];

    /**
     * Perform a migration step.
     */
    public function up(): void
    {
        // Before any fieldExists(): the driver answers from a schema list built at process start.
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('employee_id', self::TABLE)) {
            $this->forge->addColumn(self::TABLE, [
                'employee_id' => ['type' => 'INT', 'constraint' => 10, 'null' => false, 'default' => 0, 'after' => 'sales_agent_order_id'],
            ]);
            $this->report('AddSalesAgentMessageEmployee: added ' . self::TABLE . '.employee_id.');
        } else {
            $this->report('AddSalesAgentMessageEmployee: ' . self::TABLE . '.employee_id already exists, nothing to do.');
        }

        if (! $this->index_exists()) {
            $this->db->query('ALTER TABLE ' . $this->db->prefixTable(self::TABLE) . ' ADD INDEX ' . self::INDEX . ' (employee_id, created_at)');
        }
    }

    /**
     * Revert a migration step.
     */
    public function down(): void
    {
        $this->db->resetDataCache();

        if ($this->index_exists()) {
            $this->db->query('ALTER TABLE ' . $this->db->prefixTable(self::TABLE) . ' DROP INDEX ' . self::INDEX);
        }

        if ($this->db->fieldExists('employee_id', self::TABLE)) {
            $this->forge->dropColumn(self::TABLE, 'employee_id');
        }
    }

    private function index_exists(): bool
    {
        foreach ($this->db->getIndexData(self::TABLE) as $index) {
            if ($index->name === self::INDEX) {
                return true;
            }
        }

        return false;
    }

    private function report(string $message): void
    {
        if (is_cli()) {
            CLI::write($message);
        }
    }
}
