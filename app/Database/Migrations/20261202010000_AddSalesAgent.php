<?php

namespace App\Database\Migrations;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Migration;

/**
 * Creates the tables of the sales agent: the proposed order a seller dictates or types, its lines and
 * the log of what was said.
 *
 * The proposed order is NOT a sale and NOT a comanda. It lives here, outside the cart, until the
 * seller approves it; only then does the register load it into the account through its own add logic.
 * See docs/Tecnico/agente-de-ventas.md and docs/Tecnico/agente-de-ventas-contratos.md section 2.
 *
 * NO FOREIGN KEYS, DATETIME AND NOT TIMESTAMP
 *
 * Same reasoning as AddOrderTickets: a record of what somebody said has to survive the sale or the
 * item being deleted, and DATETIME is immune to the implicit "ON UPDATE CURRENT_TIMESTAMP" trap.
 */
class Migration_AddSalesAgent extends Migration
{
    public const TABLE_ORDERS   = 'sales_agent_orders';
    public const TABLE_LINES    = 'sales_agent_order_lines';
    public const TABLE_MESSAGES = 'sales_agent_messages';

    /**
     * Every column of each table except its auto-increment primary key, so each model's
     * $allowedFields can be compared against them (CodeIgniter drops unlisted fields silently).
     */
    public const WRITABLE_COLUMNS_ORDERS = [
        'employee_id',
        'session_token_hash',
        'dinner_table_id',
        'sale_id',
        'status',
        'pending_questions',
        'next_question_id',
        'approved_via',
        'created_at',
        'updated_at',
        'applied_at',
    ];

    public const WRITABLE_COLUMNS_LINES = [
        'sales_agent_order_id',
        'item_id',
        'quantity',
        'unit_price_shown',
        'heard',
        'created_at',
    ];
    public const WRITABLE_COLUMNS_MESSAGES = [
        'sales_agent_order_id',
        'seq',
        'channel',
        'utterance',
        'model_output',
        'rejected_ops',
        'stt_provider',
        'stt_ms',
        'model_ms',
        'model',
        'input_tokens',
        'cached_tokens',
        'output_tokens',
        'error',
        'created_at',
    ];

    /**
     * Perform a migration step.
     */
    public function up(): void
    {
        // Before any tableExists(): the driver answers from a schema list built at process start.
        $this->db->resetDataCache();

        $this->createOrders();
        $this->createLines();
        $this->createMessages();
    }

    /**
     * Revert a migration step. Children first, so a reader who adds foreign keys later finds the
     * order already right.
     */
    public function down(): void
    {
        $this->forge->dropTable(self::TABLE_MESSAGES, true);
        $this->forge->dropTable(self::TABLE_LINES, true);
        $this->forge->dropTable(self::TABLE_ORDERS, true);
    }

    private function createOrders(): void
    {
        if ($this->db->tableExists(self::TABLE_ORDERS)) {
            $this->report('AddSalesAgent: ' . self::TABLE_ORDERS . ' already exists, nothing to do.');

            return;
        }

        $this->forge->addField([
            'sales_agent_order_id' => ['type' => 'INT', 'constraint' => 10, 'null' => false, 'auto_increment' => true],
            'employee_id'          => ['type' => 'INT', 'constraint' => 10, 'null' => false],
            // SHA-256 of the session token: the order belongs to one browser session, and the token
            // itself never reaches the database.
            'session_token_hash' => ['type' => 'CHAR', 'constraint' => 64, 'null' => false],
            // The account the order was built for.
            'dinner_table_id' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            // Written when the order is loaded (real table) or when the sale is closed.
            'sale_id' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            // open | applied | cancelled | expired | failed. A stable code, never a label.
            'status'            => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => false],
            'pending_questions' => ['type' => 'TEXT', 'null' => true],
            // Question ids are never reused inside one order.
            'next_question_id' => ['type' => 'INT', 'constraint' => 10, 'null' => false, 'default' => 1],
            // button | voice
            'approved_via' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'created_at'   => ['type' => 'DATETIME', 'null' => false],
            'updated_at'   => ['type' => 'DATETIME', 'null' => false],
            'applied_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('sales_agent_order_id', true);
        // "The open order of this session" is asked on every message.
        $this->forge->addKey(['session_token_hash', 'status'], false, false, 'idx_token_status');
        $this->forge->addKey('sale_id', false, false, 'idx_sale_id');

        $this->forge->createTable(self::TABLE_ORDERS, true);

        $this->report('AddSalesAgent: created ' . $this->db->prefixTable(self::TABLE_ORDERS) . '.');
    }

    private function createLines(): void
    {
        if ($this->db->tableExists(self::TABLE_LINES)) {
            $this->report('AddSalesAgent: ' . self::TABLE_LINES . ' already exists, nothing to do.');

            return;
        }

        $this->forge->addField([
            'sales_agent_order_line_id' => ['type' => 'INT', 'constraint' => 10, 'null' => false, 'auto_increment' => true],
            'sales_agent_order_id'      => ['type' => 'INT', 'constraint' => 10, 'null' => false],
            'item_id'                   => ['type' => 'INT', 'constraint' => 10, 'null' => false],
            // Three decimals: a product sold by weight.
            'quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => false],
            // The price the seller saw when the line was proposed; apply() compares it with the
            // current one and refuses if it changed.
            'unit_price_shown' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => false],
            // What was heard, for the seller and for the audit.
            'heard'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => false, 'default' => ''],
            'created_at' => ['type' => 'DATETIME', 'null' => false],
        ]);

        $this->forge->addKey('sales_agent_order_line_id', true);
        $this->forge->addKey('sales_agent_order_id', false, false, 'idx_order');

        $this->forge->createTable(self::TABLE_LINES, true);

        $this->report('AddSalesAgent: created ' . $this->db->prefixTable(self::TABLE_LINES) . '.');
    }

    private function createMessages(): void
    {
        if ($this->db->tableExists(self::TABLE_MESSAGES)) {
            $this->report('AddSalesAgent: ' . self::TABLE_MESSAGES . ' already exists, nothing to do.');

            return;
        }

        $this->forge->addField([
            'sales_agent_message_id' => ['type' => 'INT', 'constraint' => 10, 'null' => false, 'auto_increment' => true],
            'sales_agent_order_id'   => ['type' => 'INT', 'constraint' => 10, 'null' => false],
            'seq'                    => ['type' => 'INT', 'constraint' => 10, 'null' => false],
            // text | voice
            'channel'       => ['type' => 'VARCHAR', 'constraint' => 5, 'null' => false],
            'utterance'     => ['type' => 'TEXT', 'null' => false],
            'model_output'  => ['type' => 'TEXT', 'null' => true],
            'rejected_ops'  => ['type' => 'TEXT', 'null' => true],
            'stt_provider'  => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'stt_ms'        => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'model_ms'      => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'model'         => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'input_tokens'  => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'cached_tokens' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'output_tokens' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            // Already redacted: no key ever reaches this column.
            'error'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => false],
        ]);

        $this->forge->addKey('sales_agent_message_id', true);
        $this->forge->addKey('sales_agent_order_id', false, false, 'idx_order');
        // The daily cap counts today's messages of the whole business.
        $this->forge->addKey('created_at', false, false, 'idx_created_at');

        $this->forge->createTable(self::TABLE_MESSAGES, true);

        $this->report('AddSalesAgent: created ' . $this->db->prefixTable(self::TABLE_MESSAGES) . '.');
    }

    private function report(string $message): void
    {
        if (is_cli()) {
            CLI::write($message);
        }
    }
}
