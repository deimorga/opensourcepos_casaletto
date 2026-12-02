<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\OSPOS;
use Throwable;

/**
 * The log of what was said to the sales agent, and what came back. It is the audit trail, the
 * conversation memory the interpreter reads, and the counter behind the business's daily cap and the
 * employee's per-minute one.
 *
 * It is kept sales_agent_retention_days (90 by default) and no longer: what a seller says is free text
 * tied to the employee, and can carry a customer's data (Ley 1581 de 2012). Every insert deletes the
 * expired rows (purge_expired()).
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md sections 2 and 4.
 */
class Sales_agent_message extends Model
{
    public const DEFAULT_RETENTION_DAYS = 90;

    /**
     * Expired rows deleted per insert. A business logs at most its daily cap a day, so this keeps up
     * with any backlog while bounding the work one request does.
     */
    public const PURGE_BATCH = 500;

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

        $id = (int) $this->insert($row, true);

        $this->purge_expired();

        return $id;
    }

    /**
     * Days a row is kept: sales_agent_retention_days, at least 1. A missing or unreadable key is the
     * seeded 90.
     */
    public function retention_days(): int
    {
        try {
            $value = trim((string) (config(OSPOS::class)->settings['sales_agent_retention_days'] ?? '90'));
        } catch (Throwable) {
            $value = '';
        }

        return preg_match('/^\d{1,5}$/', $value) === 1 && (int) $value >= 1 ? (int) $value : self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * Deletes the rows older than the retention, at most PURGE_BATCH per call, oldest first, through
     * the created_at index. Called on every insert: a business that writes keeps its log trimmed, and
     * one that writes nothing has nothing new to trim. No cron and no service.
     *
     * Never throws: the message that was just logged is what matters, and a purge that failed is tried
     * again on the next one.
     *
     * @return int rows deleted
     */
    public function purge_expired(): int
    {
        try {
            $cutoff = date('Y-m-d H:i:s', time() - $this->retention_days() * 86400);

            // A plain DELETE … ORDER BY … LIMIT: the query builder's delete() has no ORDER BY.
            $this->db->query(
                'DELETE FROM ' . $this->db->prefixTable($this->table) . ' WHERE created_at < ? ORDER BY created_at LIMIT ' . self::PURGE_BATCH,
                [$cutoff],
            );

            return $this->db->affectedRows();
        } catch (Throwable $e) {
            log_message('error', 'Agente de ventas (retención): ' . $e->getMessage());

            return 0;
        }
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
