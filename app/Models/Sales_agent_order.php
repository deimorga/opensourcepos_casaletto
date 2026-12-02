<?php

namespace App\Models;

use CodeIgniter\Model;
use RuntimeException;
use Throwable;

/**
 * The proposed order of the sales agent: what a seller dictated or typed, held OUTSIDE the cart until
 * they approve it. It is not a sale and not a comanda.
 *
 * It belongs to one browser session, through the SHA-256 of a token kept in the session: the cart
 * itself lives in the session, so the order that goes with it must be found by the same key.
 *
 * Statuses are stable codes and never labels, like every other status in this schema.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md sections 2 and 4.
 */
class Sales_agent_order extends Model
{
    public const STATUS_OPEN = 'open';

    /**
     * Claimed by one approval that is loading it into the account right now (claim_for_apply()).
     * It goes on to `applied`, or back to `open` if the load or the tab's save fails. An order left
     * here -- the request died halfway, or recording `applied` failed after the account was already
     * saved -- is never offered again: get_open() does not return it, and the seller dictates it
     * anew. Offering it again could load it into the account twice.
     */
    public const STATUS_APPLYING = 'applying';

    public const STATUS_APPLIED   = 'applied';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED   = 'expired';
    public const STATUS_FAILED    = 'failed';

    /**
     * An open order untouched for this long is abandoned: a seller who left the till for a while.
     */
    public const EXPIRY_MINUTES = 30;

    /**
     * Lines one order may hold.
     */
    public const MAX_LINES = 50;

    /**
     * The only columns set_status() accepts besides the status itself.
     */
    private const STATUS_EXTRAS = ['approved_via', 'applied_at', 'sale_id'];

    protected $table            = 'sales_agent_orders';
    protected $primaryKey       = 'sales_agent_order_id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    /**
     * Must stay identical to Migration_AddSalesAgent::WRITABLE_COLUMNS_ORDERS: CodeIgniter drops any
     * field missing from here without raising anything. There is a test that compares the two.
     */
    protected $allowedFields = [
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

    // created_at and updated_at are written by hand: updated_at is also what expiry is measured from.
    protected $useTimestamps = false;

    /**
     * One order, or null. `pending_questions` comes back decoded: always an array, empty when there
     * are none.
     */
    public function get_order(int $order_id): ?array
    {
        $row = $this->where($this->primaryKey, $order_id)->first();

        return $row === null ? null : $this->decode($row);
    }

    /**
     * The open order of this session token, or null.
     *
     * Expires lazily: an order untouched for EXPIRY_MINUTES is marked expired here, on the way in,
     * and null is answered. There is no job that does it, on purpose (nothing runs in the host).
     *
     * Only `open`: an order in STATUS_APPLYING is being (or may already have been) loaded into the
     * account and is never offered again.
     */
    public function get_open(string $session_token_hash): ?array
    {
        $row = $this->where('session_token_hash', $session_token_hash)
            ->where('status', self::STATUS_OPEN)
            ->orderBy($this->primaryKey, 'DESC')
            ->first();

        if ($row === null) {
            return null;
        }

        $updated = strtotime((string) $row['updated_at']);

        if ($updated === false || $updated < time() - self::EXPIRY_MINUTES * 60) {
            $this->set_status((int) $row[$this->primaryKey], self::STATUS_EXPIRED);

            return null;
        }

        return $this->decode($row);
    }

    /**
     * Opens a new order and returns its id.
     */
    public function create_open(int $employee_id, string $session_token_hash, ?int $dinner_table_id): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) $this->insert([
            'employee_id'        => $employee_id,
            'session_token_hash' => $session_token_hash,
            'dinner_table_id'    => $dinner_table_id,
            'sale_id'            => null,
            'status'             => self::STATUS_OPEN,
            'pending_questions'  => null,
            'next_question_id'   => 1,
            'created_at'         => $now,
            'updated_at'         => $now,
        ], true);
    }

    /**
     * Marks the order as used just now, so it does not expire while somebody is working on it.
     */
    public function touch(int $order_id): void
    {
        $this->db->table($this->table)
            ->where($this->primaryKey, $order_id)
            ->update(['updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Replaces the open questions. `$next_question_id` is stored with them: ids are never reused
     * inside one order, or an answer to an old question could land on a new one.
     *
     * @param list<array> $questions
     */
    public function save_questions(int $order_id, array $questions, int $next_question_id): void
    {
        $this->db->table($this->table)
            ->where($this->primaryKey, $order_id)
            ->update([
                'pending_questions' => $questions === [] ? null : json_encode(array_values($questions), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'next_question_id'  => $next_question_id,
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Takes the order for one approval, atomically: open -> applying, only if it is still open and
     * belongs to this session token. True when this call took it. Two approvals of the same order
     * arriving together (a double tap, an F5, two tabs) cannot both get true, so it cannot be loaded
     * into the account twice.
     */
    public function claim_for_apply(int $order_id, string $session_token_hash): bool
    {
        $this->db->table($this->table)
            ->where($this->primaryKey, $order_id)
            ->where('status', self::STATUS_OPEN)
            ->where('session_token_hash', $session_token_hash)
            ->update(['status' => self::STATUS_APPLYING, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->db->affectedRows() === 1;
    }

    /**
     * Runs $write -- an edit of the order's lines or questions -- inside a transaction that first
     * locks the order's row (SELECT ... FOR UPDATE), and hands it the order when it is still `open`,
     * null when it is not (missing, being approved, applied, cancelled...). What $write returns is
     * returned.
     *
     * WHY: the approval claims the order with an UPDATE open -> applying and then reads its lines
     * (Sales_agent_register::apply()). Without the lock, a slow edit that had already checked "open"
     * could write a line after the claim, and that line would end in an applied order without ever
     * having been loaded or shown. With it the two take turns on the row: the claim waits for an
     * edit in progress to commit -- and then sees what it wrote, which changes the order's version
     * -- or the edit waits for the claim and finds the order `applying`.
     *
     * Nested in an outer transaction it joins it (CodeIgniter counts the depth): the lock is held
     * until the outer one ends. If $write throws, or a query inside fails without throwing
     * (DBDebug off, as in production), everything it wrote is rolled back and an exception is
     * thrown.
     *
     * @template T
     *
     * @param callable(?array): T $write
     *
     * @return T
     */
    public function write_while_open(int $order_id, callable $write): mixed
    {
        // A failed query earlier in this request leaves the connection's status false (strict mode);
        // it must not roll back this unrelated write. Never reset inside someone else's transaction.
        if ($this->db->transDepth === 0) {
            $this->db->resetTransStatus();
        }

        $this->db->transBegin();

        try {
            $row = $this->db->query(
                'SELECT * FROM ' . $this->db->prefixTable($this->table) . ' WHERE ' . $this->primaryKey . ' = ? FOR UPDATE',
                [$order_id],
            )->getRowArray();

            $order  = $row === null ? null : $this->decode($row);
            $result = $write($order !== null && $order['status'] === self::STATUS_OPEN ? $order : null);
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        if ($this->db->transStatus() === false) {
            $this->db->transRollback();

            throw new RuntimeException('Sales_agent_order::write_while_open(): a query failed on order ' . $order_id . '; rolled back.');
        }

        $this->db->transCommit();

        return $result;
    }

    /**
     * The order went into the account: applying -> applied, with how and when. Only from
     * `applying`, the status the approval's claim left: an order that is not there (released,
     * cancelled, already applied) is left as it is. True when this call wrote it.
     *
     * @param array{approved_via?: string, applied_at?: string, sale_id?: int|null} $extra
     */
    public function mark_applied(int $order_id, array $extra): bool
    {
        $set = ['status' => self::STATUS_APPLIED, 'updated_at' => date('Y-m-d H:i:s')];

        foreach (self::STATUS_EXTRAS as $column) {
            if (array_key_exists($column, $extra)) {
                $set[$column] = $extra[$column];
            }
        }

        $this->db->table($this->table)
            ->where($this->primaryKey, $order_id)
            ->where('status', self::STATUS_APPLYING)
            ->update($set);

        return $this->db->affectedRows() === 1;
    }

    /**
     * The approval that claimed the order did not load it (a line failed, the tab could not be
     * saved): applying -> open, so the seller can approve it again. Only from applying.
     */
    public function release_claim(int $order_id): void
    {
        $this->db->table($this->table)
            ->where($this->primaryKey, $order_id)
            ->where('status', self::STATUS_APPLYING)
            ->update(['status' => self::STATUS_OPEN, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * @param array{approved_via?: string, applied_at?: string, sale_id?: int|null} $extra
     */
    public function set_status(int $order_id, string $status, array $extra = []): void
    {
        $set = ['status' => $status, 'updated_at' => date('Y-m-d H:i:s')];

        foreach (self::STATUS_EXTRAS as $column) {
            if (array_key_exists($column, $extra)) {
                $set[$column] = $extra[$column];
            }
        }

        $this->db->table($this->table)
            ->where($this->primaryKey, $order_id)
            ->update($set);
    }

    /**
     * The name the register's tab bar shows for the account of $dinner_table_id, so a warning can say
     * which account an order was built for. Null when the order has no account.
     *
     * Same precedence as register.php: the name of the order ticket that holds the table's open tab, else
     * the table's own name, else "#id".
     */
    public function get_dinner_table_name(?int $dinner_table_id): ?string
    {
        if ($dinner_table_id === null) {
            return null;
        }

        if ($this->db->tableExists('order_tickets')) {
            $row = $this->db->table('order_tickets')
                ->select('order_tickets.name')
                ->join('sales', 'sales.sale_id = order_tickets.sale_id')
                ->where('sales.dinner_table_id', $dinner_table_id)
                ->where('sales.sale_status', OPENED)
                ->orderBy('sales.sale_id', 'ASC')
                ->limit(1)
                ->get()
                ->getRowArray();

            if ($row !== null && trim((string) ($row['name'] ?? '')) !== '') {
                return (string) $row['name'];
            }
        }

        $row = $this->db->table('dinner_tables')
            ->select('name')
            ->where('dinner_table_id', $dinner_table_id)
            ->get()
            ->getRowArray();

        if ($row !== null && (string) ($row['name'] ?? '') !== '') {
            return (string) $row['name'];
        }

        return '#' . $dinner_table_id;
    }

    private function decode(array $row): array
    {
        $decoded = $row['pending_questions'] === null || $row['pending_questions'] === ''
            ? []
            : json_decode((string) $row['pending_questions'], true);

        $row['pending_questions'] = is_array($decoded) ? $decoded : [];

        return $row;
    }
}
