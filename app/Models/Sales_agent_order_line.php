<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * The lines of a proposed order of the sales agent.
 *
 * Every edit is scoped by BOTH the order id and the line id: the line id comes from a form, and an
 * order id taken from the session is what stops one seller from editing another's lines.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md sections 2 and 4.
 */
class Sales_agent_order_line extends Model
{
    protected $table            = 'sales_agent_order_lines';
    protected $primaryKey       = 'sales_agent_order_line_id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    /**
     * Must stay identical to Migration_AddSalesAgent::WRITABLE_COLUMNS_LINES.
     */
    protected $allowedFields = [
        'sales_agent_order_id',
        'item_id',
        'quantity',
        'unit_price_shown',
        'heard',
        'created_at',
    ];

    protected $useTimestamps = false;

    /**
     * The lines of an order, in the order they were added.
     *
     * @return list<array>
     */
    public function get_lines(int $order_id): array
    {
        return $this->where('sales_agent_order_id', $order_id)
            ->orderBy($this->primaryKey, 'ASC')
            ->findAll();
    }

    /**
     * Adds a line and returns its id. `heard` is cut to the column's 255 characters by mb_substr and
     * not left to the database, which would either split a multibyte character or refuse the row.
     */
    public function add_line(int $order_id, int $item_id, string $quantity, string $unit_price_shown, string $heard): int
    {
        return (int) $this->insert([
            'sales_agent_order_id' => $order_id,
            'item_id'              => $item_id,
            'quantity'             => $quantity,
            'unit_price_shown'     => $unit_price_shown,
            'heard'                => mb_substr($heard, 0, 255),
            'created_at'           => date('Y-m-d H:i:s'),
        ], true);
    }

    /**
     * False when the line is not in that order.
     */
    public function set_quantity(int $order_id, int $line_id, string $quantity): bool
    {
        return $this->update_own($order_id, $line_id, ['quantity' => $quantity]);
    }

    public function set_price_shown(int $order_id, int $line_id, string $unit_price): bool
    {
        return $this->update_own($order_id, $line_id, ['unit_price_shown' => $unit_price]);
    }

    public function remove_line(int $order_id, int $line_id): bool
    {
        if (! $this->owns($order_id, $line_id)) {
            return false;
        }

        $this->db->table($this->table)
            ->where('sales_agent_order_id', $order_id)
            ->where($this->primaryKey, $line_id)
            ->delete();

        return true;
    }

    /**
     * Existence is asked first because MySQL reports 0 affected rows for an UPDATE that wrote the
     * value already there, and that is a success.
     */
    private function update_own(int $order_id, int $line_id, array $set): bool
    {
        if (! $this->owns($order_id, $line_id)) {
            return false;
        }

        $this->db->table($this->table)
            ->where('sales_agent_order_id', $order_id)
            ->where($this->primaryKey, $line_id)
            ->update($set);

        return true;
    }

    private function owns(int $order_id, int $line_id): bool
    {
        return $this->db->table($this->table)
            ->where('sales_agent_order_id', $order_id)
            ->where($this->primaryKey, $line_id)
            ->countAllResults() > 0;
    }
}
