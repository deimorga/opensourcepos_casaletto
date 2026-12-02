<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Order_ticket;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * The model methods the proposed order's library (Sales_agent_orders) relies on: reading one line,
 * counting lines, reading products deleted or not, and naming the account an order was built for.
 *
 * SHARED DATABASE: own rows, told apart by token and name, deleted in tearDown. Never a truncate.
 *
 * @internal
 */
final class SalesAgentOrdersModelsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const TOKEN  = 'test-sales-agent-orders-models-token-00000000000000000000000000000';
    private const PREFIX = 'SAO-MODEL-TEST ';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sales_agent_order $orders;
    private Sales_agent_order_line $lines;

    /**
     * @var list<int>
     */
    private array $orderIds = [];

    /**
     * @var list<int>
     */
    private array $itemIds = [];

    /**
     * @var list<int>
     */
    private array $tableIds = [];

    /**
     * @var list<int>
     */
    private array $saleIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->resetDataCache();

        $this->orders = model(Sales_agent_order::class, false);
        $this->lines  = model(Sales_agent_order_line::class, false);

        $this->orderIds = [];
        $this->itemIds  = [];
        $this->tableIds = [];
        $this->saleIds  = [];
    }

    protected function tearDown(): void
    {
        if ($this->orderIds !== []) {
            $this->db->table('sales_agent_order_lines')->whereIn('sales_agent_order_id', $this->orderIds)->delete();
            $this->db->table('sales_agent_orders')->whereIn('sales_agent_order_id', $this->orderIds)->delete();
        }

        if ($this->saleIds !== []) {
            $this->db->table('order_tickets')->whereIn('sale_id', $this->saleIds)->delete();
            $this->db->table('sales')->whereIn('sale_id', $this->saleIds)->delete();
        }

        if ($this->tableIds !== []) {
            $this->db->table('dinner_tables')->whereIn('dinner_table_id', $this->tableIds)->delete();
        }

        if ($this->itemIds !== []) {
            $this->db->table('items')->whereIn('item_id', $this->itemIds)->delete();
        }

        parent::tearDown();
    }

    private function open(): int
    {
        $id               = $this->orders->create_open(1, self::TOKEN, null);
        $this->orderIds[] = $id;

        return $id;
    }

    private function makeItem(string $name, int $deleted = 0, int $type = ITEM, ?string $unit = null): int
    {
        $this->db->table('items')->insert([
            'name'                  => self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => null,
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => '10.00',
            'reorder_level'         => '3',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => $type,
            'stock_type'            => HAS_STOCK,
            'deleted'               => $deleted,
            'unit_of_measure'       => $unit ?? 'unit',
        ]);
        $id              = (int) $this->db->insertID();
        $this->itemIds[] = $id;

        return $id;
    }

    private function makeTable(string $name): int
    {
        $this->db->table('dinner_tables')->insert(['name' => self::PREFIX . $name, 'status' => 0, 'deleted' => 0, 'location_id' => 1]);
        $id               = (int) $this->db->insertID();
        $this->tableIds[] = $id;

        return $id;
    }

    // ---------------------------------------------------------------------------------------------
    // Sales_agent_order_line
    // ---------------------------------------------------------------------------------------------

    public function testGetLineReturnsTheLineOfThatOrderOnly(): void
    {
        $order = $this->open();
        $other = $this->open();
        $item  = $this->makeItem('a');
        $line  = $this->lines->add_line($order, $item, '2.000', '10.00', 'dos');

        $found = $this->lines->get_line($order, $line);

        $this->assertNotNull($found);
        $this->assertSame($item, (int) $found['item_id']);
        $this->assertNull($this->lines->get_line($other, $line), 'a line of another order is not found');
        $this->assertNull($this->lines->get_line($order, 2147483000));
    }

    public function testCountLinesCountsPerOrder(): void
    {
        $order = $this->open();
        $other = $this->open();
        $item  = $this->makeItem('b');

        $this->assertSame(0, $this->lines->count_lines($order));

        $this->lines->add_line($order, $item, '1.000', '10.00', '');
        $this->lines->add_line($order, $item, '1.000', '10.00', '');
        $this->lines->add_line($other, $item, '1.000', '10.00', '');

        $this->assertSame(2, $this->lines->count_lines($order));
        $this->assertSame(1, $this->lines->count_lines($other));
    }

    public function testGetItemsInfoReturnsDeletedProductsToo(): void
    {
        $live    = $this->makeItem('live', 0, ITEM, 'kg');
        $deleted = $this->makeItem('deleted', 1);
        $kit     = $this->makeItem('kit', 0, ITEM_KIT);

        $info = $this->lines->get_items_info([$live, $deleted, $kit, $live, 2147483000]);

        $this->assertSame([$live, $deleted, $kit], array_keys($info), 'keyed by id, duplicates and unknown ids dropped');
        $this->assertSame(self::PREFIX . 'live', $info[$live]['name']);
        $this->assertSame('kg', $info[$live]['unit_of_measure']);
        $this->assertSame('10.00', $info[$live]['unit_price']);
        $this->assertSame(1, (int) $info[$deleted]['deleted']);
        $this->assertSame(ITEM_KIT, (int) $info[$kit]['item_type']);
        $this->assertSame(HAS_STOCK, (int) $info[$live]['stock_type']);
        $this->assertSame(3, (int) $info[$live]['reorder_level']);
        $this->assertSame([], $this->lines->get_items_info([]));
    }

    // ---------------------------------------------------------------------------------------------
    // Sales_agent_order::get_dinner_table_name()
    // ---------------------------------------------------------------------------------------------

    public function testNoAccountHasNoName(): void
    {
        $this->assertNull($this->orders->get_dinner_table_name(null));
    }

    public function testAnAccountIsNamedAfterItsTable(): void
    {
        $table = $this->makeTable('Mesa 4');

        $this->assertSame(self::PREFIX . 'Mesa 4', $this->orders->get_dinner_table_name($table));
    }

    public function testAnAccountWithoutATableRowFallsBackToItsId(): void
    {
        $this->assertSame('#2147483000', $this->orders->get_dinner_table_name(2147483000));
    }

    /**
     * An order ticket's tab carries the ticket's name, as the register's tab bar shows it.
     */
    public function testAnOrderTicketsNameWinsOverItsTablesName(): void
    {
        $table = $this->makeTable('Mesa 9');
        $sale  = 987001 + random_int(0, 5000);

        $this->db->table('sales')->insert([
            'sale_id'         => $sale,
            'sale_time'       => '2026-12-02 12:00:00',
            'customer_id'     => null,
            'employee_id'     => 1,
            'comment'         => '',
            'sale_status'     => OPENED,
            'dinner_table_id' => $table,
        ]);
        $this->saleIds[] = $sale;

        $this->db->table('order_tickets')->insert([
            'sale_id'     => $sale,
            'name'        => self::PREFIX . 'Comanda de Ana',
            'status'      => Order_ticket::STATUS_OPEN,
            'location_id' => 1,
            'note'        => '',
            'opened_by'   => 1,
            'opened_at'   => '2026-12-02 12:00:00',
        ]);

        $this->assertSame(self::PREFIX . 'Comanda de Ana', $this->orders->get_dinner_table_name($table));
    }
}
