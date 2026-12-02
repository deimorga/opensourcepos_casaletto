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
     * Must stay identical to Migration_AddSalesAgent::WRITABLE_COLUMNS_MESSAGES plus
     * Migration_AddSalesAgentMessageEmployee::WRITABLE_COLUMNS_ADDED.
     */
    protected $allowedFields = [
        'sales_agent_order_id',
        'employee_id',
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

        $row['seq']        = $this->next_seq($order_id);
        $row['created_at'] = date('Y-m-d H:i:s');
        $row['utterance']  = (string) ($row['utterance'] ?? '');

        if (isset($row['error'])) {
            $row['error'] = mb_substr((string) $row['error'], 0, 255);
        }

        return (int) $this->insert($row, true);
    }

    /**
     * Completes a row written before the call (the controller logs first and calls the providers
     * after). `seq`, `created_at` and `employee_id` are the row's own and are never changed from
     * outside; moving the row to another order gives it the next `seq` there, so the conversation of
     * that order still reads in order. `error` is cut to its column.
     */
    public function update_message(int $message_id, array $fields): bool
    {
        unset($fields['seq'], $fields['created_at'], $fields['employee_id'], $fields[$this->primaryKey]);

        if (array_key_exists('sales_agent_order_id', $fields)) {
            $order_id = (int) $fields['sales_agent_order_id'];
            $current  = $this->db->table($this->table)
                ->select('sales_agent_order_id')
                ->where($this->primaryKey, $message_id)
                ->get()
                ->getRow();

            if ($current === null) {
                return false;
            }

            if ((int) $current->sales_agent_order_id === $order_id) {
                unset($fields['sales_agent_order_id']);
            } else {
                $fields['sales_agent_order_id'] = $order_id;
                $fields['seq']                  = $this->next_seq($order_id);
            }
        }

        if (array_key_exists('utterance', $fields)) {
            $fields['utterance'] = (string) $fields['utterance'];
        }

        if (isset($fields['error'])) {
            $fields['error'] = mb_substr((string) $fields['error'], 0, 255);
        }

        $fields = array_intersect_key($fields, array_flip($this->allowedFields));

        if ($fields === []) {
            return true;
        }

        return $this->db->table($this->table)->where($this->primaryKey, $message_id)->update($fields);
    }

    /**
     * The last messages of an order, oldest first, so they read as a conversation. $exclude_id leaves
     * out one row: the message being answered, already logged before the model is called. Rows without
     * an utterance (a recording nobody understood, a transcription that failed) say nothing to the model
     * and are left out too.
     *
     * @return list<array>
     */
    public function recent(int $order_id, int $limit = 6, int $exclude_id = 0): array
    {
        $builder = $this->where('sales_agent_order_id', $order_id)
            ->where('utterance !=', '');

        if ($exclude_id > 0) {
            $builder->where($this->primaryKey . ' !=', $exclude_id);
        }

        $rows = $builder->orderBy('seq', 'DESC')->findAll(max(1, $limit));

        return array_reverse($rows);
    }

    private function next_seq(int $order_id): int
    {
        return (int) ($this->db->table($this->table)
            ->selectMax('seq')
            ->where('sales_agent_order_id', $order_id)
            ->get()
            ->getRow()->seq ?? 0) + 1;
    }

    /**
     * Messages logged since midnight, for the whole business: the tenant's own schema is the scope.
     * A message is logged BEFORE its provider is called, so calls still in flight count too.
     */
    public function count_today(): int
    {
        return $this->db->table($this->table)
            ->where('created_at >=', date('Y-m-d 00:00:00'))
            ->countAllResults();
    }

    /**
     * Messages of one employee in the last $seconds, for the per-minute limit. A count of the table and
     * not a cache: it cannot fail open, and it sees the calls still in flight (logged before the call).
     * The cut is computed in PHP, the same clock that writes `created_at`.
     */
    public function count_recent_for_employee(int $employee_id, int $seconds = 60): int
    {
        return $this->db->table($this->table)
            ->where('employee_id', $employee_id)
            ->where('created_at >=', date('Y-m-d H:i:s', time() - max(1, $seconds)))
            ->countAllResults();
    }
}
