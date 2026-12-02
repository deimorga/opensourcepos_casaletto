<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Sale_lib;
use App\Models\Item;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockSession;
use Config\OSPOS;
use Config\Services;

/**
 * A kit's components go into the sale by their id, and their stock warning is about them.
 *
 * Sale_lib::add_item_kit() used to hand add_item() each component's BARE id, and add_item() reads a
 * bare number as a printed code first (Item::get_info_by_id_or_number()). A component whose id was
 * another product's code brought that other product into every sale of the kit -- the defect the
 * register's own search had and fixed with Item::id_token(). out_of_stock() had the same reading:
 * the quantities were counted by id, the stock type and reorder level came from the product with
 * that code.
 *
 * SHARED DATABASE: own items and kits, removed in tearDown. Never a truncate; app_config is never
 * written.
 *
 * @internal
 */
final class SaleLibKitComponentIdTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const LOCATION = 1;    // The 'stock' location seeded by initial_schema.sql
    private const PREFIX   = 'SLKC-TEST ';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sale_lib $saleLib;
    private int $ambientScale;

    /**
     * @var list<int>
     */
    private array $items = [];

    /**
     * @var list<int>
     */
    private array $kits = [];

    protected function setUp(): void
    {
        parent::setUp();

        db_connect()->resetDataCache();

        config(OSPOS::class)->settings['multi_pack_enabled'] = '0';

        $sessionConfig = config('Session');
        $session       = new MockSession(new ArrayHandler($sessionConfig, '0.0.0.0'), $sessionConfig);
        $session->setLogger(service('logger'));
        $session->start();
        Services::injectMock('session', $session);

        $this->ambientScale = bcscale();
        bcscale(4);

        $this->items = [];
        $this->kits  = [];

        $this->saleLib = new Sale_lib();
    }

    protected function tearDown(): void
    {
        bcscale($this->ambientScale);

        if ($this->kits !== []) {
            $this->db->table('item_kit_items')->whereIn('item_kit_id', $this->kits)->delete();
            $this->db->table('item_kits')->whereIn('item_kit_id', $this->kits)->delete();
        }

        if ($this->items !== []) {
            $this->db->table('item_quantities')->whereIn('item_id', $this->items)->delete();
            $this->db->table('items')->whereIn('item_id', $this->items)->delete();
        }

        parent::tearDown();
    }

    /**
     * THE TEST THIS FILE EXISTS FOR. The component is out of stock; the product that carries the
     * component's id as its code has plenty. The component goes in, and the warning is the
     * component's.
     */
    public function testAKitComponentGoesInByItsIdAndItsStockWarningIsAboutIt(): void
    {
        $component = $this->makeItem('ingrediente', '0');
        $this->makeItem('impostor', '1000', (string) $component);
        $kit = $this->makeKit('combo', [[$component, '1']]);

        // The premise, so this test cannot pass by accident: a bare id resolves to the impostor.
        $bare = model(Item::class)->get_info_by_id_or_number((string) $component);
        $this->assertSame(self::PREFIX . 'impostor', $bare->name ?? null, 'The fixture reproduces the collision.');

        $stockWarning = null;
        $this->assertTrue($this->saleLib->add_item_kit((string) $kit, self::LOCATION, 0.0, (string) PERCENT, true, true, $stockWarning, '1'));

        $cart = array_values($this->saleLib->get_cart());
        $this->assertCount(1, $cart);
        $this->assertSame($component, (int) $cart[0]['item_id'], 'The component, not the product carrying its id as a code.');
        $this->assertSame(self::PREFIX . 'ingrediente', $cart[0]['name']);
        $this->assertSame(lang('Sales.quantity_less_than_zero'), $stockWarning, 'The warning is the component\'s: none of it is in stock.');
    }

    /**
     * out_of_stock() on its own: asked about an id, it judges that product. The impostor does not
     * keep stock, so read by code first there was no warning at all.
     */
    public function testOutOfStockJudgesTheProductOfTheId(): void
    {
        $item = $this->makeItem('agotado', '0');
        $this->makeItem('impostor sin inventario', '0', (string) $item, HAS_NO_STOCK);

        $token = Item::id_token($item);
        $this->assertTrue($this->saleLib->add_item($token, self::LOCATION, '1'));

        $this->assertSame(lang('Sales.quantity_less_than_zero'), $this->saleLib->out_of_stock($item, self::LOCATION));
    }

    /**
     * An id with no product behind it answers no warning instead of ending the request.
     */
    public function testOutOfStockOfAnIdWithNoProductIsNoWarning(): void
    {
        $gone = $this->makeItem('ya no existe', '0');
        $this->db->table('item_quantities')->where('item_id', $gone)->delete();
        $this->db->table('items')->where('item_id', $gone)->delete();

        $this->assertSame('', $this->saleLib->out_of_stock($gone, self::LOCATION));
        $this->assertSame('', $this->saleLib->out_of_stock(NEW_ENTRY, self::LOCATION));
    }

    private function makeItem(string $name, string $quantity, ?string $number = null, int $stock = HAS_STOCK): int
    {
        $this->db->table('items')->insert([
            'name'                  => self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => $number,
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => '10.00',
            'reorder_level'         => '0',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => ITEM,
            'stock_type'            => $stock,
            'deleted'               => 0,
        ]);
        $id            = (int) $this->db->insertID();
        $this->items[] = $id;

        if ($stock === HAS_STOCK) {
            $this->db->table('item_quantities')->insert(['item_id' => $id, 'location_id' => self::LOCATION, 'quantity' => $quantity]);
        }

        return $id;
    }

    /**
     * A kit and its representative item. Returns the item_kit_id.
     *
     * @param list<array{0: int, 1: string}> $components [item_id, quantity]
     */
    private function makeKit(string $name, array $components): int
    {
        $this->db->table('items')->insert([
            'name'                  => self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => null,
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => '30.00',
            'reorder_level'         => '0',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => ITEM_KIT,
            'stock_type'            => HAS_NO_STOCK,
            'deleted'               => 0,
        ]);
        $kitItem       = (int) $this->db->insertID();
        $this->items[] = $kitItem;

        $this->db->table('item_kits')->insert([
            'item_kit_number'   => null,
            'name'              => self::PREFIX . $name,
            'description'       => '',
            'item_id'           => $kitItem,
            'kit_discount'      => '0.00',
            'kit_discount_type' => PERCENT,
            'price_option'      => PRICE_OPTION_ALL,
            'print_option'      => PRINT_ALL,
        ]);
        $kit          = (int) $this->db->insertID();
        $this->kits[] = $kit;

        $sequence = 1;

        foreach ($components as [$item, $quantity]) {
            $this->db->table('item_kit_items')->insert([
                'item_kit_id'  => $kit,
                'item_id'      => $item,
                'quantity'     => $quantity,
                'kit_sequence' => $sequence++,
            ]);
        }

        return $kit;
    }
}
