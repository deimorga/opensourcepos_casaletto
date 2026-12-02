<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Order_ticket_register;
use App\Libraries\Register_line_adder;
use App\Libraries\Sale_lib;
use App\Models\Item;
use App\Models\Order_ticket;
use App\Models\Order_ticket_line;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockSession;
use Config\OSPOS;
use Config\Services;
use RuntimeException;

/**
 * One product into a register cart, the way the till adds it (App\Libraries\Register_line_adder):
 * the function order tickets and the sales agent share.
 *
 * THE TEST THIS FILE EXISTS FOR is the first one. Sale_lib::add_item() reads a bare number as a
 * printed code before it reads it as an id, so a dish whose item_id was some other product's code
 * brought that other product into the sale. The adder always hands the id over as an
 * Item::id_token(); here that is proved directly, through the order-ticket path, for a kit and for
 * a deleted product.
 *
 * SHARED DATABASE: own items, kits and tickets, removed in tearDown. Never a truncate. Settings are
 * changed in memory only -- CIUnitTestCase rebuilds Config\OSPOS from the database before every
 * test -- and app_config is never written.
 *
 * @internal
 */
final class RegisterLineAdderTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const LOCATION = 1;    // The 'stock' location seeded by initial_schema.sql
    private const PREFIX   = 'RLA-TEST ';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sale_lib $saleLib;
    private Register_line_adder $adder;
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
    private array $tickets = [];

    protected function setUp(): void
    {
        parent::setUp();

        // See SalesControllerTest::setUp(): a stale table list makes Config\OSPOS fall back to
        // defaults that lack most keys.
        db_connect()->resetDataCache();

        // With multi-pack on, add_item() appends the pack name to the line's name.
        config(OSPOS::class)->settings['multi_pack_enabled'] = '0';

        $sessionConfig = config('Session');
        $session       = new MockSession(new ArrayHandler($sessionConfig, '0.0.0.0'), $sessionConfig);
        $session->setLogger(service('logger'));
        $session->start();
        Services::injectMock('session', $session);

        // What Load_config sets on a request with the seeded decimals; other test files leave
        // whatever they needed.
        $this->ambientScale = bcscale();
        bcscale(4);

        $this->items   = [];
        $this->kits    = [];
        $this->tickets = [];

        $this->saleLib = new Sale_lib();
        $this->adder   = new Register_line_adder();
    }

    protected function tearDown(): void
    {
        bcscale($this->ambientScale);

        if ($this->tickets !== []) {
            $this->db->table('order_ticket_lines')->whereIn('order_ticket_id', $this->tickets)->delete();
            $this->db->table('order_tickets')->whereIn('order_ticket_id', $this->tickets)->delete();
        }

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

    // ---------------------------------------------------------------------------------------------
    // The id travels marked
    // ---------------------------------------------------------------------------------------------

    /**
     * Product N is asked for, and another product carries "N" as its printed code. The product of
     * the id goes in.
     */
    public function testTheProductOfTheIdGoesInWhenAnotherProductCarriesThatIdAsItsCode(): void
    {
        $ordered = $this->makeItem('pedido', '10.00');
        $this->makeItem('impostor', '99.00', (string) $ordered);

        // The premise, so this test cannot pass by accident: a bare id resolves to the impostor.
        $bare = model(Item::class)->get_info_by_id_or_number((string) $ordered);
        $this->assertSame(self::PREFIX . 'impostor', $bare->name ?? null, 'The fixture reproduces the collision.');

        $this->assertTrue($this->adder->add($this->saleLib, $ordered, '1', self::LOCATION));

        $line = $this->onlyLine();
        $this->assertSame($ordered, (int) $line['item_id']);
        $this->assertSame(self::PREFIX . 'pedido', $line['name']);
        $this->assertSame('10.00', (string) $line['price'], 'And at its own price.');
    }

    /**
     * The same collision through order tickets, where the defect lived: the till pulls the dish the
     * waiter ordered, not the product whose code equals its id.
     */
    public function testAnOrderTicketBringsTheDishOrderedWhenAnotherProductCarriesItsIdAsItsCode(): void
    {
        $ordered = $this->makeItem('plato', '10.00');
        $this->makeItem('impostor', '99.00', (string) $ordered);

        $ticket          = model(Order_ticket::class, false)->create_ticket(self::PREFIX . 'mesa', self::LOCATION, 1);
        $this->tickets[] = $ticket;
        $ticketLine      = model(Order_ticket_line::class, false)->add_line($ticket, $ordered, self::PREFIX . 'plato', '2', '10.00', '', 1);
        $this->assertGreaterThan(0, $ticketLine, 'The fixture line was written.');

        $pulled = (new Order_ticket_register())->add_unbilled_to_cart($this->saleLib, $ticket, self::LOCATION);

        $this->assertSame(['added' => [$ticketLine], 'skipped' => 0], $pulled);

        $line = $this->onlyLine();
        $this->assertSame($ordered, (int) $line['item_id']);
        $this->assertSame(self::PREFIX . 'plato', $line['name']);
        $this->assertQuantity('2', $line);
    }

    /**
     * A kit is asked for by the id of its representative item, which collides too: the kit arrives,
     * with its components.
     */
    public function testAKitArrivesWhenAnotherProductCarriesItsIdAsItsCode(): void
    {
        $component = $this->makeItem('componente', '10.00');
        $kitItem   = $this->makeKit('combo', '30.00', [[$component, '1']]);
        $this->makeItem('impostor', '99.00', (string) $kitItem);

        $this->assertTrue($this->adder->add($this->saleLib, $kitItem, '1', self::LOCATION));

        $lines = $this->linesByItem();
        $this->assertSame([$kitItem, $component], array_keys($lines));
        $this->assertSame(self::PREFIX . 'combo', $lines[$kitItem]['name']);
    }

    // ---------------------------------------------------------------------------------------------
    // A normal product
    // ---------------------------------------------------------------------------------------------

    public function testANormalProductGoesInWithItsQuantityAndTheGivenDiscount(): void
    {
        $item = $this->makeItem('normal', '10.00');

        $this->assertTrue($this->adder->add($this->saleLib, $item, '3', self::LOCATION, ['discount' => '10', 'discount_type' => PERCENT]));

        $line = $this->onlyLine();
        $this->assertQuantity('3', $line);
        $this->assertDiscount('10', PERCENT, $line);
        $this->assertSame('10.00', (string) $line['price']);
        $this->assertSame(ITEM, (int) $line['item_type']);
    }

    public function testWithoutOptionsThereIsNoDiscount(): void
    {
        $item = $this->makeItem('sin descuento', '10.00');

        $this->assertTrue($this->adder->add($this->saleLib, $item, '1', self::LOCATION));

        $this->assertDiscount('0', PERCENT, $this->onlyLine());
    }

    /**
     * As at the till: the same product again adds to the line it already has.
     */
    public function testTheSameProductAgainAddsToItsLine(): void
    {
        $item = $this->makeItem('repetido', '10.00');

        $this->assertTrue($this->adder->add($this->saleLib, $item, '1', self::LOCATION));
        $this->assertTrue($this->adder->add($this->saleLib, $item, '2.5', self::LOCATION));

        $this->assertQuantity('3.5', $this->onlyLine());
    }

    // ---------------------------------------------------------------------------------------------
    // A kit
    // ---------------------------------------------------------------------------------------------

    /**
     * Two kits are two of each thing in them: the quantity multiplies the components.
     */
    public function testTwoKitsMultiplyTheirComponents(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $cheese  = $this->makeItem('queso', '10.00');
        $kitItem = $this->makeKit('combo doble', '30.00', [[$bread, '1'], [$cheese, '2']]);

        $this->assertTrue($this->adder->add($this->saleLib, $kitItem, '2', self::LOCATION));

        $lines = $this->linesByItem();
        $this->assertSame([$kitItem, $bread, $cheese], array_keys($lines), 'The kit itself, then its components.');
        $this->assertQuantity('2', $lines[$kitItem]);
        $this->assertQuantity('2', $lines[$bread]);
        $this->assertQuantity('4', $lines[$cheese]);
        $this->assertSame(ITEM_KIT, (int) $lines[$kitItem]['item_type']);
        $this->assertSame('30.00', (string) $lines[$kitItem]['price']);
    }

    /**
     * Without merge_kit_discount -- order tickets -- a kit carries its own discount and nothing
     * else, whatever discount is given.
     */
    public function testAKitUsesOnlyItsOwnDiscountUnlessToldToMerge(): void
    {
        $component = $this->makeItem('componente', '10.00');
        $kitItem   = $this->makeKit('combo con descuento', '30.00', [[$component, '1']], '5.00', PERCENT);

        $this->assertTrue($this->adder->add($this->saleLib, $kitItem, '1', self::LOCATION, ['discount' => '10', 'discount_type' => PERCENT]));

        $lines = $this->linesByItem();
        $this->assertDiscount('5', PERCENT, $lines[$kitItem]);
        $this->assertDiscount('5', PERCENT, $lines[$component], 'The components follow the kit.');
    }

    /**
     * With merge_kit_discount -- the agent, like the cashier typing the kit -- the rule of
     * Sales::postAdd(): same type, the larger of the two; different types, the kit's.
     */
    public function testMergingAKitDiscountFollowsTheTillsRule(): void
    {
        $component = $this->makeItem('componente', '10.00');
        $kitItem   = $this->makeKit('combo con descuento', '30.00', [[$component, '1']], '5.00', PERCENT);

        $larger = $this->kitLineAfterAdding($kitItem, ['discount' => '10', 'discount_type' => PERCENT, 'merge_kit_discount' => true]);
        $this->assertDiscount('10', PERCENT, $larger, 'Same type: the customer\'s 10% beats the kit\'s 5%.');

        $smaller = $this->kitLineAfterAdding($kitItem, ['discount' => '2', 'discount_type' => PERCENT, 'merge_kit_discount' => true]);
        $this->assertDiscount('5', PERCENT, $smaller, 'Same type: the kit\'s 5% beats the customer\'s 2%.');

        $otherType = $this->kitLineAfterAdding($kitItem, ['discount' => '3', 'discount_type' => FIXED, 'merge_kit_discount' => true]);
        $this->assertDiscount('5', PERCENT, $otherType, 'Different types: the kit\'s discount and its type.');
    }

    /**
     * An item typed as a kit that no kit claims cannot be priced or expanded: it is not added.
     */
    public function testAKitItemWithoutItsKitIsNotAdded(): void
    {
        $orphan = $this->makeItem('combo huérfano', '30.00', null, ITEM_KIT, HAS_NO_STOCK);

        $this->assertFalse($this->adder->add($this->saleLib, $orphan, '1', self::LOCATION));
        $this->assertSame([], $this->saleLib->get_cart());
    }

    // ---------------------------------------------------------------------------------------------
    // What cannot be added
    // ---------------------------------------------------------------------------------------------

    /**
     * A deleted product goes in only when asked -- and when it does not, the product whose code
     * equals its id does not take its place.
     */
    public function testADeletedProductGoesInOnlyWhenAsked(): void
    {
        $deleted = $this->makeItem('borrado', '10.00', null, ITEM, HAS_STOCK, 1);
        $this->makeItem('impostor', '99.00', (string) $deleted);

        $this->assertFalse($this->adder->add($this->saleLib, $deleted, '1', self::LOCATION));
        $this->assertFalse($this->adder->add($this->saleLib, $deleted, '1', self::LOCATION, ['include_deleted' => false]));
        $this->assertSame([], $this->saleLib->get_cart(), 'Nothing went in, the impostor least of all.');

        $this->assertTrue($this->adder->add($this->saleLib, $deleted, '1', self::LOCATION, ['include_deleted' => true]));

        $line = $this->onlyLine();
        $this->assertSame($deleted, (int) $line['item_id']);
        $this->assertSame(self::PREFIX . 'borrado', $line['name']);
    }

    // ---------------------------------------------------------------------------------------------
    // All or nothing
    // ---------------------------------------------------------------------------------------------

    /**
     * A kit that fails halfway -- it contains itself after its first ingredient, which no till can
     * expand -- has its representative item and its first ingredient in the cart by then. All of it
     * comes back out, and what the cart already had stays exactly as it was.
     */
    public function testAKitThatFailsHalfwayLeavesTheCartAsItWas(): void
    {
        $already = $this->makeItem('ya en la cuenta', '10.00');
        $first   = $this->makeItem('primero', '10.00');
        $kitItem = $this->makeBrokenKit('combo roto', [$first, '1']);

        $this->assertTrue($this->adder->add($this->saleLib, $already, '2', self::LOCATION));
        $before = $this->saleLib->get_cart();

        $this->assertFalse($this->adder->add($this->saleLib, $kitItem, '2', self::LOCATION));

        $this->assertSame($before, $this->saleLib->get_cart());
    }

    /**
     * THE REGRESSION THIS PINS: a recipe with a deleted ingredient (Casaletto has them, "Pavo
     * navideño") went in at the till -- postAdd() keeps the kit's line -- but the all-or-nothing
     * reverted it, and the dish was never charged. The components go in deleted or not, whatever
     * the caller's include_deleted, so the kit is charged whole.
     */
    public function testAKitWithADeletedIngredientGoesInWhole(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $deleted = $this->makeItem('ingrediente borrado', '4.00', null, ITEM, HAS_STOCK, 1);
        $kitItem = $this->makeKit('receta', '30.00', [[$bread, '1'], [$deleted, '2']]);

        foreach ([false, true] as $includeDeleted) {
            $this->saleLib->empty_cart();

            $this->assertTrue($this->adder->add($this->saleLib, $kitItem, '1', self::LOCATION, ['include_deleted' => $includeDeleted]));

            $lines = $this->linesByItem();
            $this->assertSame([$kitItem, $bread, $deleted], array_keys($lines), 'The kit, then both ingredients.');
            $this->assertSame('30.00', (string) $lines[$kitItem]['price'], 'The dish is charged.');
            $this->assertQuantity('2', $lines[$deleted]);
        }
    }

    /**
     * The cashier's own path is unchanged: add_item_kit() without the switch does not add a deleted
     * ingredient and answers false, and postAdd() keeps the kit's line as it always did.
     */
    public function testTheTillsKitExpansionStillLeavesADeletedIngredientOut(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $deleted = $this->makeItem('ingrediente borrado', '4.00', null, ITEM, HAS_STOCK, 1);
        $kitItem = $this->makeKit('receta', '30.00', [[$bread, '1'], [$deleted, '1']]);
        $kitId   = (int) $this->db->table('item_kits')->where('item_id', $kitItem)->get()->getRow()->item_kit_id;
        $warning = null;

        $this->assertFalse($this->saleLib->add_item_kit((string) $kitId, self::LOCATION, 0.0, (string) PERCENT, false, false, $warning));
        $this->assertSame([$bread], array_keys($this->linesByItem()));
    }

    /**
     * The same recipe through order tickets: the dish arrives, kit and ingredients, and is charged.
     */
    public function testAnOrderTicketDishWithADeletedIngredientIsCharged(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $deleted = $this->makeItem('ingrediente borrado', '4.00', null, ITEM, HAS_STOCK, 1);
        $kitItem = $this->makeKit('pavo', '30.00', [[$bread, '1'], [$deleted, '1']]);

        $ticket          = model(Order_ticket::class, false)->create_ticket(self::PREFIX . 'mesa', self::LOCATION, 1);
        $this->tickets[] = $ticket;
        $ticketLine      = model(Order_ticket_line::class, false)->add_line($ticket, $kitItem, self::PREFIX . 'pavo', '2', '30.00', '', 1);

        $pulled = (new Order_ticket_register())->add_unbilled_to_cart($this->saleLib, $ticket, self::LOCATION);

        $this->assertSame(['added' => [$ticketLine], 'skipped' => 0], $pulled);

        $lines = $this->linesByItem();
        $this->assertSame([$kitItem, $bread, $deleted], array_keys($lines));
        $this->assertSame('30.00', (string) $lines[$kitItem]['price']);
        $this->assertQuantity('2', $lines[$kitItem]);
        $this->assertQuantity('2', $lines[$deleted]);
    }

    /**
     * Whatever Sale_lib throws halfway is not passed on: the answer is false and the cart is put
     * back.
     */
    public function testWhatSaleLibThrowsHalfwayIsUndoneAndAnsweredFalse(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $kitItem = $this->makeKit('combo', '30.00', [[$bread, '1']]);

        $throwing = new class () extends Sale_lib {
            public function add_item_kit(string $external_item_kit_id, int $item_location, float $discount, string $discount_type, bool $kit_price_option, bool $kit_print_option, ?string &$stock_warning, string $quantity_multiplier = '1', array $ancestor_kit_ids = [], bool $include_deleted = false): bool
            {
                parent::add_item_kit($external_item_kit_id, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning, $quantity_multiplier, $ancestor_kit_ids, $include_deleted);

                throw new RuntimeException('falla a mitad del combo');
            }
        };

        $this->assertFalse($this->adder->add($throwing, $kitItem, '1', self::LOCATION));
        $this->assertSame([], $throwing->get_cart());
    }

    /**
     * The order-ticket defect the all-or-nothing closes: a dish that is a broken kit is reported
     * skipped and leaves nothing in the cart, so there is no half kit to autosave and re-add on the
     * next redraw.
     */
    public function testAnOrderTicketDishThatIsABrokenKitLeavesNothingBehind(): void
    {
        $first   = $this->makeItem('primero', '10.00');
        $kitItem = $this->makeBrokenKit('combo roto', [$first, '1']);

        $ticket          = model(Order_ticket::class, false)->create_ticket(self::PREFIX . 'mesa', self::LOCATION, 1);
        $this->tickets[] = $ticket;
        model(Order_ticket_line::class, false)->add_line($ticket, $kitItem, self::PREFIX . 'combo roto', '1', '30.00', '', 1);

        $pulled = (new Order_ticket_register())->add_unbilled_to_cart($this->saleLib, $ticket, self::LOCATION);

        $this->assertSame(['added' => [], 'skipped' => 1], $pulled);
        $this->assertSame([], $this->saleLib->get_cart());
    }

    public function testWhatIsNotAProductOrNotAQuantityIsNotAdded(): void
    {
        $item = $this->makeItem('existe', '10.00');
        $gone = $this->makeItem('ya no existe', '10.00');
        $this->db->table('item_quantities')->where('item_id', $gone)->delete();
        $this->db->table('items')->where('item_id', $gone)->delete();

        $this->assertFalse($this->adder->add($this->saleLib, $gone, '1', self::LOCATION), 'An id nothing has.');
        $this->assertFalse($this->adder->add($this->saleLib, $gone, '1', self::LOCATION, ['include_deleted' => true]));
        $this->assertFalse($this->adder->add($this->saleLib, 0, '1', self::LOCATION));
        $this->assertFalse($this->adder->add($this->saleLib, NEW_ENTRY, '1', self::LOCATION));
        $this->assertFalse($this->adder->add($this->saleLib, $item, 'dos', self::LOCATION));
        $this->assertFalse($this->adder->add($this->saleLib, $item, '', self::LOCATION));
        $this->assertFalse($this->adder->add($this->saleLib, $item, '1e3', self::LOCATION));

        $this->assertSame([], $this->saleLib->get_cart());
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyLine(): array
    {
        $cart = array_values($this->saleLib->get_cart());

        $this->assertCount(1, $cart, 'Exactly one line in the cart.');

        return $cart[0];
    }

    /**
     * The cart's lines keyed by item_id, in the order they went in.
     *
     * @return array<int, array<string, mixed>>
     */
    private function linesByItem(): array
    {
        $lines = [];

        foreach ($this->saleLib->get_cart() as $line) {
            $lines[(int) $line['item_id']] = $line;
        }

        return $lines;
    }

    /**
     * The kit's own line after adding one kit with these options to an empty cart.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function kitLineAfterAdding(int $kitItem, array $options): array
    {
        $this->saleLib->empty_cart();

        $this->assertTrue($this->adder->add($this->saleLib, $kitItem, '1', self::LOCATION, $options));

        return $this->linesByItem()[$kitItem];
    }

    /**
     * @param array<string, mixed> $line
     */
    private function assertQuantity(string $expected, array $line): void
    {
        $this->assertSame(0, bccomp((string) $line['quantity'], $expected, 4), 'Quantity ' . $line['quantity'] . ', expected ' . $expected . '.');
    }

    /**
     * @param array<string, mixed> $line
     */
    private function assertDiscount(string $expected, int $expectedType, array $line, string $message = ''): void
    {
        $this->assertSame(0, bccomp((string) $line['discount'], $expected, 4), trim($message . ' Discount ' . $line['discount'] . ', expected ' . $expected . '.'));
        $this->assertSame($expectedType, (int) $line['discount_type'], $message);
    }

    private function makeItem(string $name, string $price, ?string $number = null, int $type = ITEM, int $stock = HAS_STOCK, int $deleted = 0): int
    {
        $this->db->table('items')->insert([
            'name'                  => self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => $number,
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
     * A kit priced by all its parts, like SalesKitControllerTest::createItemKit(): the representative
     * item plus the kit. Returns the representative item's id -- what a ticket or an order holds.
     *
     * @param list<array{0: int, 1: string}> $components [item_id, quantity]
     */
    private function makeKit(string $name, string $price, array $components, string $discount = '0.00', int $discountType = PERCENT): int
    {
        $kitItem = $this->makeItem($name, $price, null, ITEM_KIT, HAS_NO_STOCK);

        $this->db->table('item_kits')->insert([
            'item_kit_number'   => null,
            'name'              => self::PREFIX . $name,
            'description'       => '',
            'item_id'           => $kitItem,
            'kit_discount'      => $discount,
            'kit_discount_type' => $discountType,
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

        return $kitItem;
    }

    /**
     * A kit no till can expand: its first ingredient, then the kit itself, a cycle add_item_kit()
     * refuses. With deleted ingredients added, this is how a kit still fails halfway.
     *
     * @param array{0: int, 1: string} $first [item_id, quantity]
     */
    private function makeBrokenKit(string $name, array $first): int
    {
        $kitItem = $this->makeKit($name, '30.00', [$first]);

        $this->db->table('item_kit_items')->insert([
            'item_kit_id'  => $this->kits[array_key_last($this->kits)],
            'item_id'      => $kitItem,
            'quantity'     => '1',
            'kit_sequence' => 2,
        ]);

        return $kitItem;
    }
}
