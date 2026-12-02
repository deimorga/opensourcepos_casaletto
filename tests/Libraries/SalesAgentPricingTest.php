<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Register_line_adder;
use App\Libraries\Sale_lib;
use App\Libraries\Sales_agent_pricing;
use App\Models\Enums\Rounding_mode;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockSession;
use Config\OSPOS;
use Config\Services;

/**
 * What a sales agent order adds to the account (App\Libraries\Sales_agent_pricing::quote()).
 *
 * Two promises are pinned here. The amount is the till's, not a sum of lines: kits priced by their
 * parts, taxes the price does not include, the discount of a kit combined with the customer's, a
 * product already in the account at an edited price. And the account is not touched: the session is
 * compared before and after, key by key, with the very keys Sale_lib would write.
 *
 * Amounts come back at scale 4 here: currency and tax decimals are both 2, and the scale is
 * max(2, currency + tax).
 *
 * SHARED DATABASE: own items, kits, taxes and customer, removed in tearDown. Never a truncate.
 * Settings are changed in memory only -- CIUnitTestCase rebuilds Config\OSPOS from the database
 * before every test -- and app_config is never written.
 *
 * @internal
 */
final class SalesAgentPricingTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const LOCATION = 1;    // The 'stock' location seeded by initial_schema.sql
    private const PREFIX   = 'SAP-TEST ';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sales_agent_pricing $pricing;
    private int $ambientScale;

    /**
     * @var list<int>
     */
    private array $items = [];

    /**
     * @var list<int>
     */
    private array $kits = [];

    /**
     * @var list<int>
     */
    private array $customers = [];

    protected function setUp(): void
    {
        parent::setUp();

        // See SalesControllerTest::setUp(): a stale table list makes Config\OSPOS fall back to
        // defaults that lack most keys.
        db_connect()->resetDataCache();

        // The business these figures are worked out for: two decimals, taxes on top of the price
        // and taken from each item. Whatever another file left in app_config does not matter.
        $ospos           = config(OSPOS::class);
        $ospos->settings = array_merge($ospos->settings, [
            'currency_decimals'         => '2',
            'tax_decimals'              => '2',
            'cash_decimals'             => '2',
            'cash_rounding_code'        => (string) Rounding_mode::HALF_UP,
            'tax_included'              => '0',
            'use_destination_based_tax' => '0',
            'multi_pack_enabled'        => '0',
        ]);

        $sessionConfig = config('Session');
        $session       = new MockSession(new ArrayHandler($sessionConfig, '0.0.0.0'), $sessionConfig);
        $session->setLogger(service('logger'));
        $session->start();
        Services::injectMock('session', $session);

        $this->ambientScale = bcscale();

        $this->items     = [];
        $this->kits      = [];
        $this->customers = [];

        $this->pricing = new Sales_agent_pricing();
    }

    protected function tearDown(): void
    {
        bcscale($this->ambientScale);

        if ($this->kits !== []) {
            $this->db->table('item_kit_items')->whereIn('item_kit_id', $this->kits)->delete();
            $this->db->table('item_kits')->whereIn('item_kit_id', $this->kits)->delete();
        }

        if ($this->items !== []) {
            $this->db->table('items_taxes')->whereIn('item_id', $this->items)->delete();
            $this->db->table('item_quantities')->whereIn('item_id', $this->items)->delete();
            $this->db->table('items')->whereIn('item_id', $this->items)->delete();
        }

        if ($this->customers !== []) {
            $this->db->table('customers')->whereIn('person_id', $this->customers)->delete();
            $this->db->table('people')->whereIn('person_id', $this->customers)->delete();
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // The amount is the till's
    // ---------------------------------------------------------------------------------------------

    public function testAProductAddsItsPriceTimesItsQuantity(): void
    {
        $item = $this->makeItem('producto', '10.00');

        $quote = $this->pricing->quote([], [$this->line(1, $item, '2')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame(['added' => '20.0000', 'base_total' => '0.0000', 'total' => '20.0000', 'failed' => []], $quote);
    }

    /**
     * The discount handed over -- the business default or the customer's, which Sales works out --
     * is applied as when the cashier adds the product.
     */
    public function testTheGivenDiscountIsApplied(): void
    {
        $item = $this->makeItem('con descuento', '10.00');

        $quote = $this->pricing->quote([], [$this->line(1, $item, '2')], self::LOCATION, NEW_ENTRY, '10', PERCENT);

        $this->assertSame('18.0000', $quote['added'], '2 x 10.00 less 10%.');
        $this->assertSame([], $quote['failed']);
    }

    /**
     * A tax the price does not include is part of what the till charges, so it is part of what the
     * order adds.
     */
    public function testATaxOnTopOfThePriceIsAdded(): void
    {
        $item = $this->makeItem('gravado', '10.00');
        $this->db->table('items_taxes')->insert(['item_id' => $item, 'name' => 'IVA', 'percent' => '19']);

        $quote = $this->pricing->quote([], [$this->line(1, $item, '2')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame('23.8000', $quote['added'], '2 x 10.00 plus 19%.');
        $this->assertSame('23.8000', $quote['total']);
    }

    /**
     * The taxes are those of the customer handed over, not of whoever the session holds: a customer
     * who is not taxable pays none.
     */
    public function testTheTaxesAreThoseOfTheCustomerGiven(): void
    {
        $item = $this->makeItem('gravado', '10.00');
        $this->db->table('items_taxes')->insert(['item_id' => $item, 'name' => 'IVA', 'percent' => '19']);
        $exempt = $this->makeCustomer(0);

        $quote = $this->pricing->quote([], [$this->line(1, $item, '2')], self::LOCATION, $exempt, '0', PERCENT);

        $this->assertSame('20.0000', $quote['added']);
        $this->assertArrayNotHasKey('sales_customer', $_SESSION, 'And the session still has no customer.');
    }

    /**
     * THE CASE A SUM OF LINES GETS WRONG. In a kit priced by its parts the components carry price
     * too: two kits at 30.00 with one 10.00 and two 10.00 inside are 120.00, not 60.00.
     */
    public function testAKitPricedByItsPartsAddsTheKitAndItsComponents(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $cheese  = $this->makeItem('queso', '10.00');
        $kitItem = $this->makeKit('combo por partes', '30.00', [[$bread, '1'], [$cheese, '2']], PRICE_OPTION_ALL);

        $quote = $this->pricing->quote([], [$this->line(7, $kitItem, '2')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame('120.0000', $quote['added'], '2 x 30.00 + 2 x 10.00 + 4 x 10.00.');
        $this->assertSame([], $quote['failed']);
    }

    /**
     * The same kit priced on the kit alone: its components go in at zero.
     */
    public function testAKitPricedOnTheKitAddsOnlyTheKit(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $cheese  = $this->makeItem('queso', '10.00');
        $kitItem = $this->makeKit('combo cerrado', '30.00', [[$bread, '1'], [$cheese, '2']], PRICE_OPTION_KIT);

        $quote = $this->pricing->quote([], [$this->line(7, $kitItem, '2')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame('60.0000', $quote['added']);
    }

    /**
     * A kit's own discount is combined with the one handed over as Sales::postAdd() does: the larger
     * of the two when both are percentages.
     */
    public function testAKitDiscountIsCombinedWithTheGivenOne(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $cheese  = $this->makeItem('queso', '10.00');
        $kitItem = $this->makeKit('combo rebajado', '30.00', [[$bread, '1'], [$cheese, '2']], PRICE_OPTION_ALL, '10.00');
        $lines   = [$this->line(7, $kitItem, '2')];

        $kitsOwn = $this->pricing->quote([], $lines, self::LOCATION, NEW_ENTRY, '0', PERCENT);
        $this->assertSame('108.0000', $kitsOwn['added'], '120.00 less the kit\'s 10%.');

        $customers = $this->pricing->quote([], $lines, self::LOCATION, NEW_ENTRY, '20', PERCENT);
        $this->assertSame('96.0000', $customers['added'], '120.00 less the customer\'s 20%, the larger.');
    }

    /**
     * A product already in the account goes to its own line, at THAT line's price: the cashier
     * changed it to 8.00, so one more adds 8.00 and not the catalogue's 10.00.
     */
    public function testAProductAlreadyInTheAccountAddsAtItsLinesPrice(): void
    {
        $item    = $this->makeItem('ya en la cuenta', '10.00');
        $saleLib = new Sale_lib();
        $this->assertTrue((new Register_line_adder())->add($saleLib, $item, '1', self::LOCATION));

        $base                                  = $saleLib->get_cart();
        $base[array_key_first($base)]['price'] = '8.00';

        $quote = $this->pricing->quote($base, [$this->line(1, $item, '1')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame(['added' => '8.0000', 'base_total' => '8.0000', 'total' => '16.0000', 'failed' => []], $quote);
    }

    // ---------------------------------------------------------------------------------------------
    // What the till cannot add
    // ---------------------------------------------------------------------------------------------

    /**
     * A line that cannot be added is reported and adds nothing -- not even the part of a kit that
     * did go in before one of its components failed -- and the lines after it still count.
     */
    public function testLinesTheTillCannotAddAreReportedAndNotCounted(): void
    {
        $first   = $this->makeItem('primero', '10.00');
        $second  = $this->makeItem('segundo', '10.00');
        $deleted = $this->makeItem('borrado', '10.00', 1);
        $gone    = $this->makeItem('ya no existe', '10.00');
        $this->db->table('item_quantities')->where('item_id', $gone)->delete();
        $this->db->table('items')->where('item_id', $gone)->delete();
        // A kit that contains itself after its first ingredient: no till can expand it, so it fails
        // halfway. (A deleted ingredient no longer does: see the next test.)
        $brokenKit = $this->makeKit('combo roto', '30.00', [[$first, '1']], PRICE_OPTION_ALL);
        $this->db->table('item_kit_items')->insert([
            'item_kit_id'  => $this->kits[array_key_last($this->kits)],
            'item_id'      => $brokenKit,
            'quantity'     => '1',
            'kit_sequence' => 2,
        ]);

        $quote = $this->pricing->quote([], [
            $this->line(11, $first, '1'),
            $this->line(12, $deleted, '1'),
            $this->line(13, $gone, '1'),
            $this->line(14, $brokenKit, '1'),
            $this->line(15, $first, 'mucho'),
            $this->line(16, $second, '1'),
        ], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame([12, 13, 14, 15], $quote['failed']);
        $this->assertSame('20.0000', $quote['added'], 'Only the two products that went in.');
    }

    /**
     * A recipe with a deleted ingredient is still a dish the till charges: the total is quoted, not
     * refused. Priced on the kit, the ingredients go in at zero.
     */
    public function testAKitWithADeletedIngredientIsQuoted(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $deleted = $this->makeItem('ingrediente borrado', '4.00', 1);
        $kitItem = $this->makeKit('receta', '30.00', [[$bread, '1'], [$deleted, '1']], PRICE_OPTION_KIT);

        $quote = $this->pricing->quote([], [$this->line(7, $kitItem, '2')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame([], $quote['failed']);
        $this->assertSame('60.0000', $quote['added']);
    }

    // ---------------------------------------------------------------------------------------------
    // The account is not touched
    // ---------------------------------------------------------------------------------------------

    /**
     * A sale in progress -- cart, customer, mode, a cash payment, cash rounding on -- is exactly as
     * it was after a quote. Each of those keys is one Sale_lib writes on the way to a total:
     * get_cart() and set_cart() the cart, get_payments_total() `cash_mode` when rounding is on.
     */
    public function testASaleInProgressIsLeftExactlyAsItWas(): void
    {
        $item    = $this->makeItem('en curso', '10.00');
        $bread   = $this->makeItem('pan', '10.00');
        $kitItem = $this->makeKit('combo', '30.00', [[$bread, '1']], PRICE_OPTION_ALL);
        $other   = $this->makeCustomer(0);

        $saleLib = new Sale_lib();
        $this->assertTrue((new Register_line_adder())->add($saleLib, $item, '1', self::LOCATION));
        $saleLib->set_customer($other);
        $saleLib->set_mode('return');
        session()->set('cash_rounding', 1);
        session()->set('cash_mode', CASH_MODE_FALSE);
        $saleLib->add_payment(lang('Sales.cash'), '5.00');

        $base   = $saleLib->get_cart();
        $before = $_SESSION;

        $quote = $this->pricing->quote($base, [
            $this->line(1, $item, '1'),
            $this->line(2, $kitItem, '1'),
            $this->line(3, 0, '1'),
        ], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame($before, $_SESSION);
        $this->assertSame(['added' => '50.0000', 'base_total' => '10.0000', 'total' => '60.0000', 'failed' => [3]], $quote, 'And the figure is the one for sale mode and the customer given.');
    }

    /**
     * With no sale at all, nothing is created: Sale_lib's own get_cart() and get_customer() write
     * an empty cart and a -1 the first time they are asked.
     */
    public function testASessionWithoutASaleGetsNoKeys(): void
    {
        $item   = $this->makeItem('sin venta', '10.00');
        $before = $_SESSION;

        $this->pricing->quote([], [$this->line(1, $item, '1')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame($before, $_SESSION);
        $this->assertArrayNotHasKey('sales_cart', $_SESSION);
        $this->assertArrayNotHasKey('sales_customer', $_SESSION);
        $this->assertArrayNotHasKey('cash_mode', $_SESSION);
    }

    /**
     * The bcmath scale is the caller's again afterwards, also when a line fails.
     */
    public function testTheCallersScaleIsPutBack(): void
    {
        $item = $this->makeItem('escala', '10.00');

        bcscale(7);
        $this->pricing->quote([], [$this->line(1, $item, '1'), $this->line(2, 0, '1')], self::LOCATION, NEW_ENTRY, '0', PERCENT);

        $this->assertSame(7, bcscale());
    }

    /**
     * @return array{line_id: int, item_id: int, quantity: string}
     */
    private function line(int $lineId, int $itemId, string $quantity): array
    {
        return ['line_id' => $lineId, 'item_id' => $itemId, 'quantity' => $quantity];
    }

    private function makeItem(string $name, string $price, int $deleted = 0, int $type = ITEM, int $stock = HAS_STOCK): int
    {
        $this->db->table('items')->insert([
            'name'                  => self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => null,
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => $price,
            'reorder_level'         => '0',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => $type,
            'stock_type'            => $stock,
            'deleted'               => $deleted,
        ]);
        $id            = (int) $this->db->insertID();
        $this->items[] = $id;

        if ($stock === HAS_STOCK) {
            $this->db->table('item_quantities')->insert(['item_id' => $id, 'location_id' => self::LOCATION, 'quantity' => '1000']);
        }

        return $id;
    }

    /**
     * The representative item plus the kit, like SalesKitControllerTest::createItemKit(). Returns
     * the representative item's id -- what an order line holds.
     *
     * @param list<array{0: int, 1: string}> $components [item_id, quantity]
     */
    private function makeKit(string $name, string $price, array $components, int $priceOption, string $discount = '0.00'): int
    {
        $kitItem = $this->makeItem($name, $price, 0, ITEM_KIT, HAS_NO_STOCK);

        $this->db->table('item_kits')->insert([
            'item_kit_number'   => null,
            'name'              => self::PREFIX . $name,
            'description'       => '',
            'item_id'           => $kitItem,
            'kit_discount'      => $discount,
            'kit_discount_type' => PERCENT,
            'price_option'      => $priceOption,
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

        return $kitItem;
    }

    private function makeCustomer(int $taxable): int
    {
        $this->db->table('people')->insert([
            'first_name'   => 'Ana',
            'last_name'    => 'SAP-TEST',
            'phone_number' => '',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $person            = (int) $this->db->insertID();
        $this->customers[] = $person;

        $this->db->table('customers')->insert([
            'person_id'     => $person,
            'taxable'       => $taxable,
            'deleted'       => 0,
            'discount'      => '0.00',
            'discount_type' => PERCENT,
            'employee_id'   => 1,
        ]);

        return $person;
    }
}
