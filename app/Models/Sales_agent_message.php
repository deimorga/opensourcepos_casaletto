<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * The log of what was said to the sales agent, and what came back. It is the audit trail, the
 * conversation memory the interpreter reads, and the counter behind the business's daily cap.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md sections 2 and 4.
 */
class Sales_agent_message extends Model
{
    protected $table            = 'sales_agent_messages';
    protected $primaryKey       = 'sales_agent_message_id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    /**
     * Must stay identical to Migration_AddSalesAgent::WRITABLE_COLUMNS_MESSAGES.
     */
    protected $allowedFields = [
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

    protected $useTimestamps = false;

    /**
     * Stores one exchange and returns its id. Sets `seq` (the next number inside the order) and
     * `created_at`; whatever the caller passed for either is ignored.
     *
     * `sales_agent_order_id` and `utterance` are required. `error` is cut to its 255 characters: it
     * arrives already redacted, and the cut only protects the row.
     */
    public function log_message(array $row): int
    {
        $order_id = (int) ($row['sales_agent_order_id'] ?? 0);

        $row['seq'] = (int) ($this->db->table($this->table)
            ->selectMax('seq')
            ->where('sales_agent_order_id', $order_id)
            ->get()
            ->getRow()->seq ?? 0) + 1;

        $row['created_at'] = date('Y-m-d H:i:s');
        $row['utterance']  = (string) ($row['utterance'] ?? '');

        if (isset($row['error'])) {
            $row['error'] = mb_substr((string) $row['error'], 0, 255);
        }

        return (int) $this->insert($row, true);
    }

    /**
     * The last messages of an order, oldest first, so they read as a conversation.
     *
     * @return list<array>
     */
    public function recent(int $order_id, int $limit = 6): array
    {
        $rows = $this->where('sales_agent_order_id', $order_id)
            ->orderBy('seq', 'DESC')
            ->findAll(max(1, $limit));

        return array_reverse($rows);
    }

    /**
     * Messages logged since midnight, for the whole business: the tenant's own schema is the scope.
     */
    public function count_today(): int
    {
        return $this->db->table($this->table)
            ->where('created_at >=', date('Y-m-d 00:00:00'))
            ->countAllResults();
    }
}
