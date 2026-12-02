<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Sales_agent_orders;
use App\Libraries\Sales_agent_pricing;
use App\Models\Enums\Rounding_mode;
use App\Models\Item_quantity;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockSession;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The server's defence against the language model: App\Libraries\Sales_agent_orders.
 *
 * What is pinned: every rule of design section 5.3 and every rejection reason; the model sending
 * garbage (ids and quantities of any type, operations missing fields or carrying extras); the way a
 * quantity is read under number_locale es_CO ("0,735" and "0.735" are both 0.735, never 735); and the
 * state the panel draws, key by key against contract section 5.
 *
 * SHARED DATABASE: own items, kits, tables and orders, removed in tearDown. Settings are changed in
 * memory only (CIUnitTestCase rebuilds Config\OSPOS from the database before every test); app_config
 * is never written.
 *
 * @internal
 */
final class SalesAgentOrdersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const LOCATION = 1;    // The 'stock' location seeded by initial_schema.sql
    private const PREFIX   = 'SAO-TEST ';

    // The column is CHAR(64): a longer value is cut on the way in and never found again.
    private const TOKEN = 'de8252a4947146f297a124a36ab4acde12b72db754107593a24d1c341d2a2917';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sales_agent_orders $agent;
    private Sales_agent_order $orders;
    private Sales_agent_order_line $lines;

    /**
     * @var list<int>
     */
    private array $orderIds = [];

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
    private array $tableIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        db_connect()->resetDataCache();

        // A Colombian till, where the dot is the thousands separator: the case that turned "0.735"
        // into 735 kilos.
        $ospos           = config(OSPOS::class);
        $ospos->settings = array_merge($ospos->settings, [
            'number_locale'              => 'es_CO',
            'thousands_separator'        => '1',
            'currency_symbol'            => '$',
            'currency_decimals'          => '0',
            'quantity_decimals'          => '0',
            'tax_decimals'               => '2',
            'cash_decimals'              => '2',
            'cash_rounding_code'         => (string) Rounding_mode::HALF_UP,
            'tax_included'               => '0',
            'use_destination_based_tax'  => '0',
            'multi_pack_enabled'         => '0',
            'sales_agent_quantity_alert' => '20',
        ]);

        $sessionConfig = config('Session');
        $session       = new MockSession(new ArrayHandler($sessionConfig, '0.0.0.0'), $sessionConfig);
        $session->setLogger(service('logger'));
        $session->start();
        Services::injectMock('session', $session);

        $this->orderIds = [];
        $this->items    = [];
        $this->kits     = [];
        $this->tableIds = [];

        $this->agent  = new Sales_agent_orders();
        $this->orders = model(Sales_agent_order::class, false);
        $this->lines  = model(Sales_agent_order_line::class, false);
    }

    protected function tearDown(): void
    {
        if ($this->orderIds !== []) {
            $this->db->table('sales_agent_order_lines')->whereIn('sales_agent_order_id', $this->orderIds)->delete();
            $this->db->table('sales_agent_orders')->whereIn('sales_agent_order_id', $this->orderIds)->delete();
        }

        if ($this->kits !== []) {
            $this->db->table('item_kit_items')->whereIn('item_kit_id', $this->kits)->delete();
            $this->db->table('item_kits')->whereIn('item_kit_id', $this->kits)->delete();
        }

        if ($this->items !== []) {
            $this->db->table('items_taxes')->whereIn('item_id', $this->items)->delete();
            $this->db->table('item_quantities')->whereIn('item_id', $this->items)->delete();
            $this->db->table('items')->whereIn('item_id', $this->items)->delete();
        }

        if ($this->tableIds !== []) {
            $this->db->table('dinner_tables')->whereIn('dinner_table_id', $this->tableIds)->delete();
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------------------------------

    private function open(?int $table = null): int
    {
        $order            = $this->agent->open(1, self::TOKEN, $table);
        $this->orderIds[] = (int) $order['sales_agent_order_id'];

        return (int) $order['sales_agent_order_id'];
    }

    private function makeItem(string $name, string $price = '10.00', ?string $unit = null, int $deleted = 0, int $type = ITEM, string $stock = '1000', int $stockType = HAS_STOCK, string $reorder = '0'): int
    {
        $this->db->table('items')->insert([
            'name'                  => $name === '' ? '' : self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => null,
            'description'           => '',
            'cost_price'            => '1.00',
            'unit_price'            => $price,
            'reorder_level'         => $reorder,
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => $type,
            'stock_type'            => $stockType,
            'deleted'               => $deleted,
            'unit_of_measure'       => $unit ?? 'unit',
        ]);
        $id            = (int) $this->db->insertID();
        $this->items[] = $id;

        if ($stockType === HAS_STOCK) {
            $this->db->table('item_quantities')->insert(['item_id' => $id, 'location_id' => self::LOCATION, 'quantity' => $stock]);
        }

        return $id;
    }

    /**
     * The representative item plus the kit; returns the representative item's id, what an order line holds.
     *
     * @param list<array{0: int, 1: string}> $components
     */
    private function makeKit(string $name, string $price, array $components, int $priceOption): int
    {
        $kitItem = $this->makeItem($name, $price, null, 0, ITEM_KIT, '0', HAS_NO_STOCK);

        $this->db->table('item_kits')->insert([
            'item_kit_number'   => null,
            'name'              => self::PREFIX . $name,
            'description'       => '',
            'item_id'           => $kitItem,
            'kit_discount'      => '0.00',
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

    private function makeTable(string $name): int
    {
        $this->db->table('dinner_tables')->insert(['name' => self::PREFIX . $name, 'status' => 0, 'deleted' => 0, 'location_id' => self::LOCATION]);
        $id               = (int) $this->db->insertID();
        $this->tableIds[] = $id;

        return $id;
    }

    private function context(?int $table = null): array
    {
        return [
            'item_location'   => self::LOCATION,
            'cart'            => [],
            'customer_id'     => NEW_ENTRY,
            'discount'        => '0',
            'discount_type'   => PERCENT,
            'dinner_table_id' => $table,
        ];
    }

    /**
     * @return list<array>
     */
    private function lines(int $order): array
    {
        return $this->lines->get_lines($order);
    }

    private function questions(int $order): array
    {
        return $this->orders->get_order($order)['pending_questions'];
    }

    /**
     * @param list<mixed> $ops
     */
    private function apply(int $order, array $ops): array
    {
        return $this->agent->apply_operations($order, $ops);
    }

    private function reasons(array $rejected): array
    {
        return array_column($rejected, 'reason');
    }

    // ---------------------------------------------------------------------------------------------
    // add
    // ---------------------------------------------------------------------------------------------

    public function testAddWithoutAQuantityOfAUnitProductIsOne(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('hamburguesa', '18000.00');

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => null, 'heard' => 'una clásica']]);

        $this->assertSame([], $rejected);
        $lines = $this->lines($order);
        $this->assertCount(1, $lines);
        $this->assertSame($item, (int) $lines[0]['item_id']);
        $this->assertSame('1.000', $lines[0]['quantity']);
        $this->assertSame('18000.00', $lines[0]['unit_price_shown'], 'the price of the catalogue now');
        $this->assertSame('una clásica', $lines[0]['heard']);
    }

    public function testAddReadsTheQuantityTheModelSent(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('limonada');

        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '2', 'heard' => 'dos']]);

        $this->assertSame('2.000', $this->lines($order)[0]['quantity']);
    }

    #[DataProvider('provideQuantitiesAreReadWithTheTillsRule')]
    public function testQuantitiesAreReadWithTheTillsRule(mixed $sent, string $expected): void
    {
        $order = $this->open();
        $item  = $this->makeItem('peso', '10.00', 'kg');

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => $sent, 'heard' => 'x']]);

        $this->assertSame([], $rejected);
        $this->assertSame($expected, $this->lines($order)[0]['quantity']);
    }

    public static function provideQuantitiesAreReadWithTheTillsRule(): iterable
    {
        return [
            'comma, as typed in es_CO' => ['0,735', '0.735'],
            'dot, as the model writes' => ['0.735', '0.735'],
            'whole'                    => ['3', '3.000'],
            'integer'                  => [3, '3.000'],
            'float'                    => [2.5, '2.500'],
            'leading dot'              => ['.5', '0.500'],
            'rounded half up, not cut' => ['0.7355', '0.736'],
            'padded'                   => ['  4 ', '4.000'],
        ];
    }

    #[DataProvider('provideNonsenseQuantitiesAreRejected')]
    public function testNonsenseQuantitiesAreRejected(mixed $sent): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => $sent, 'heard' => 'algo']]);

        $this->assertSame([Sales_agent_orders::REASON_BAD_QUANTITY], $this->reasons($rejected));
        $this->assertSame([], $this->lines($order), 'nothing was added');
    }

    public static function provideNonsenseQuantitiesAreRejected(): iterable
    {
        return [
            'words'              => ['dos'],
            'exponent'           => ['1e3'],
            'negative'           => ['-1'],
            'negative number'    => [-1],
            'zero'               => ['0'],
            'zero number'        => [0],
            'two separators'     => ['1.234,5'],
            'a barcode'          => ['7702001002344'],
            'eight digits'       => ['99999999'],
            'above the cap'      => ['100000.5'],
            'rounds to zero'     => ['0.0001'],
            'an array'           => [[1]],
            'a boolean'          => [true],
            'infinity'           => [INF],
            'not a number float' => [NAN],
            'huge float'         => [1.0E+30],
        ];
    }

    /**
     * A product not sold by weight takes whole numbers only. With quantity_decimals 0, «1,5» used to be
     * shown as «2» and loaded as 1.5: what the seller approves must be what is loaded. Refused
     * wherever a quantity comes in -- the model's add, ask_choice and set_quantity, the seller's edit
     * and answer -- with bad_quantity.
     */
    public function testAFractionOfAUnitProductIsRejectedEverywhere(): void
    {
        $order  = $this->open();
        $burger = $this->makeItem('hamburguesa');
        $one    = $this->makeItem('papas francesa');
        $two    = $this->makeItem('papas criollas');
        $cheese = $this->makeItem('queso', '30000.00', 'kg');

        $rejected = $this->apply($order, [
            ['op' => 'add', 'item_id' => $burger, 'quantity' => '1.5', 'heard' => 'hamburguesa y media'],
            ['op' => 'add', 'item_id' => $burger, 'quantity' => '1,5'],
            ['op' => 'add', 'item_id' => $burger, 'quantity' => 2.5],
            ['op' => 'ask_choice', 'heard' => 'papas', 'quantity' => '1,5', 'candidate_item_ids' => [$one, $two]],
        ]);

        $this->assertSame(array_fill(0, 4, Sales_agent_orders::REASON_BAD_QUANTITY), $this->reasons($rejected));
        $this->assertSame([], $this->lines($order));
        $this->assertSame([], $this->questions($order));

        $this->assertSame([], $this->apply($order, [['op' => 'add', 'item_id' => $burger, 'quantity' => '2']]));
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        $this->assertSame([Sales_agent_orders::REASON_BAD_QUANTITY], $this->reasons($this->apply($order, [['op' => 'set_quantity', 'line_id' => $line, 'quantity' => '0.5']])));
        $this->assertFalse($this->agent->set_line_quantity($order, $line, '1,5'));
        $this->assertSame(Sales_agent_orders::REASON_BAD_QUANTITY, $this->agent->last_error());
        $this->assertTrue($this->agent->set_line_quantity($order, $line, '3'));
        $this->assertSame('', $this->agent->last_error());
        $this->assertSame('3.000', $this->lines($order)[0]['quantity']);

        // A choice between a weight and a unit product may carry «1,5»; picking the unit one cannot.
        $this->assertSame([], $this->apply($order, [['op' => 'ask_choice', 'heard' => 'queso o papas', 'quantity' => '1,5', 'candidate_item_ids' => [$cheese, $one]]]));
        $question = (int) $this->questions($order)[0]['question_id'];
        $this->assertFalse($this->agent->answer_question($order, $question, $one, null));
        $this->assertSame(Sales_agent_orders::REASON_BAD_QUANTITY, $this->agent->last_error());
        $this->assertTrue($this->agent->answer_question($order, $question, $cheese, null));
        $this->assertSame('1.500', array_column($this->lines($order), 'quantity', 'item_id')[$cheese]);
    }

    /**
     * A product sold by weight takes «1,5» as typed, and shows every decimal it will be loaded with
     * even where the business shows whole quantities.
     */
    public function testAFractionOfAWeightProductIsAcceptedAndShownWhole(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');

        $this->assertSame([], $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'quantity' => '1,5']]));
        $this->assertSame('1.500', $this->lines($order)[0]['quantity']);

        $line = $this->agent->state($order, $this->context())['lines'][0];
        $this->assertSame('1.5', $line['quantity']);
        $this->assertMatchesRegularExpression('/^1[,.]500$/', $line['quantity_display']);
    }

    /**
     * A unit line stored with a fraction (before the rule, or a product that stopped being sold by
     * weight) is shown with its decimals, never rounded to the business's whole quantities.
     */
    public function testAUnitLineIsNeverShownRoundedAwayFromWhatWillBeLoaded(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('antes de la regla');
        $this->lines->add_line($order, $item, '1.500', '10.00', '');

        $line = $this->agent->state($order, $this->context())['lines'][0];

        $this->assertSame('1.5', $line['quantity']);
        $this->assertMatchesRegularExpression('/^1[,.]5$/', $line['quantity_display']);
    }

    public function testAnEmptyQuantityMeansNoQuantity(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $this->assertSame([], $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '']]));
        $this->assertSame('1.000', $this->lines($order)[0]['quantity']);
    }

    public function testAnAddOfAProductAlreadyInTheOrderAddsToItsLine(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('limonada');

        $this->apply($order, [
            ['op' => 'add', 'item_id' => $item, 'quantity' => '1'],
            ['op' => 'add', 'item_id' => $item, 'quantity' => '2'],
        ]);

        $lines = $this->lines($order);
        $this->assertCount(1, $lines);
        $this->assertSame('3.000', $lines[0]['quantity']);
    }

    public function testMergingCannotPassTheQuantityCap(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('limonada');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '99999']]);

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '5']]);

        $this->assertSame([Sales_agent_orders::REASON_BAD_QUANTITY], $this->reasons($rejected));
        $this->assertSame('99999.000', $this->lines($order)[0]['quantity']);
    }

    public function testHeardIsCutTo255Characters(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'heard' => str_repeat('ñ', 400)]]);

        $this->assertSame(str_repeat('ñ', 255), $this->lines($order)[0]['heard']);
    }

    public function testHeardWithInvalidBytesIsStillStored(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $this->assertSame([], $this->apply($order, [['op' => 'add', 'item_id' => $item, 'heard' => "pan\xFF\x00 dulce"]]));
        $this->assertCount(1, $this->lines($order));
    }

    public function testAKitCanBeAdded(): void
    {
        $order = $this->open();
        $bread = $this->makeItem('pan');
        $kit   = $this->makeKit('combo', '30.00', [[$bread, '1']], PRICE_OPTION_KIT);

        $this->assertSame([], $this->apply($order, [['op' => 'add', 'item_id' => $kit, 'quantity' => '1']]));
    }

    // ---------------------------------------------------------------------------------------------
    // Item ids
    // ---------------------------------------------------------------------------------------------

    public function testAnIdThatIsNotAProductIsUnknown(): void
    {
        $order = $this->open();

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => 2147483000, 'quantity' => '1', 'heard' => 'pizza hawaiana']]);

        $this->assertSame([Sales_agent_orders::REASON_UNKNOWN_ITEM], $this->reasons($rejected));
        $this->assertSame('pizza hawaiana', $rejected[0]['op']['heard'], 'the discarded operation is handed back');
    }

    public function testADeletedProductIsNotOrderable(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('borrado', '10.00', null, 1);

        $this->assertSame([Sales_agent_orders::REASON_NOT_ORDERABLE], $this->reasons($this->apply($order, [['op' => 'add', 'item_id' => $item]])));
    }

    public function testAnItemOfAnUnsellableTypeIsNotOrderable(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('monto', '10.00', null, 0, ITEM_AMOUNT_ENTRY);

        $this->assertSame([Sales_agent_orders::REASON_NOT_ORDERABLE], $this->reasons($this->apply($order, [['op' => 'add', 'item_id' => $item]])));
    }

    #[DataProvider('provideHostileItemIdsAreRejectedWithoutAnError')]
    public function testHostileItemIdsAreRejectedWithoutAnError(mixed $id): void
    {
        $order = $this->open();

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $id, 'quantity' => '1', 'heard' => 'x']]);

        $this->assertSame([Sales_agent_orders::REASON_UNKNOWN_ITEM], $this->reasons($rejected));
        $this->assertSame([], $this->lines($order));
    }

    public static function provideHostileItemIdsAreRejectedWithoutAnError(): iterable
    {
        return [
            'negative'       => [-5],
            'zero'           => [0],
            'a fraction'     => [1.5],
            'words'          => ['abc'],
            'exponent'       => ['1e3'],
            'signed text'    => ['-1'],
            'huge int'       => [9999999999999],
            'huge string'    => ['99999999999999999999'],
            'an array'       => [[1]],
            'a boolean'      => [true],
            'infinity'       => [INF],
            'leading zero'   => ['007'],
            'a printed code' => ['ID 7'],
        ];
    }

    public function testAnIdAsAStringOrAWholeFloatIsAccepted(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('uno');
        $two   = $this->makeItem('dos');

        $rejected = $this->apply($order, [
            ['op' => 'add', 'item_id' => (string) $one],
            ['op' => 'add', 'item_id' => (float) $two],
        ]);

        $this->assertSame([], $rejected);
        $this->assertCount(2, $this->lines($order));
    }

    public function testAnAddWithoutAnIdIsMalformed(): void
    {
        $order = $this->open();

        $this->assertSame([Sales_agent_orders::REASON_MALFORMED, Sales_agent_orders::REASON_MALFORMED], $this->reasons($this->apply($order, [['op' => 'add', 'quantity' => '1'], ['op' => 'add', 'item_id' => null]])));
    }

    // ---------------------------------------------------------------------------------------------
    // Malformed operations
    // ---------------------------------------------------------------------------------------------

    public function testOperationsOfAnyShapeAreRejectedNotThrown(): void
    {
        $order = $this->open();

        $rejected = $this->apply($order, ['add', 7, null, [], ['op' => 5], ['op' => 'approve'], ['op' => 'price', 'item_id' => 1], ['item_id' => 1]]);

        $this->assertSame(array_fill(0, 8, Sales_agent_orders::REASON_MALFORMED), $this->reasons($rejected));
        $this->assertSame(['value' => 'add'], $rejected[0]['op']);
    }

    public function testExtraFieldsAreIgnored(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $item, 'unit_price' => '1', 'discount' => '100', 'approve' => true]]);

        $this->assertSame([], $rejected);
        $this->assertSame('10.00', $this->lines($order)[0]['unit_price_shown'], 'the model cannot set a price');
    }

    public function testMoreThanAHundredOperationsAreNotRead(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $rejected = $this->apply($order, array_fill(0, 103, ['op' => 'add', 'item_id' => $item, 'quantity' => '1']));

        $this->assertSame(array_fill(0, 3, Sales_agent_orders::REASON_MALFORMED), $this->reasons($rejected));
        $this->assertSame('100.000', $this->lines($order)[0]['quantity']);
    }

    public function testABadOperationDoesNotStopTheRest(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('algo');

        $rejected = $this->apply($order, [
            ['op' => 'add', 'item_id' => 2147483000],
            ['op' => 'add', 'item_id' => $item, 'quantity' => '2'],
        ]);

        $this->assertSame([Sales_agent_orders::REASON_UNKNOWN_ITEM], $this->reasons($rejected));
        $this->assertCount(1, $this->lines($order));
    }

    // ---------------------------------------------------------------------------------------------
    // Weight
    // ---------------------------------------------------------------------------------------------

    public function testAWeightProductWithoutAQuantityOpensAWeightQuestion(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');

        $rejected = $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'quantity' => null, 'heard' => 'queso']]);

        $this->assertSame([], $rejected);
        $this->assertSame([], $this->lines($order), 'no guess was made');
        $this->assertSame(
            [['question_id' => 1, 'kind' => 'weight', 'heard' => 'queso', 'quantity' => null, 'item_id' => $cheese]],
            $this->questions($order),
        );
    }

    public function testAWeightProductWithAQuantityIsAddedDirectly(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');

        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'quantity' => '0,5']]);

        $this->assertSame('0.500', $this->lines($order)[0]['quantity']);
        $this->assertSame([], $this->questions($order));
    }

    #[DataProvider('provideAnsweringAWeightGivesTheSameWeightWhicheverSeparatorIsTyped')]
    public function testAnsweringAWeightGivesTheSameWeightWhicheverSeparatorIsTyped(string $typed): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'heard' => 'queso']]);

        $this->assertTrue($this->agent->answer_question($order, 1, null, $typed));

        $lines = $this->lines($order);
        $this->assertCount(1, $lines);
        $this->assertSame('0.735', $lines[0]['quantity'], 'at the quantity scale, never 735');
        $this->assertSame([], $this->questions($order));
    }

    public static function provideAnsweringAWeightGivesTheSameWeightWhicheverSeparatorIsTyped(): iterable
    {
        return [['0,735'], ['0.735'], [',735'], ['.735']];
    }

    public function testAWeightWrongForTheTillLeavesTheQuestionOpen(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'heard' => 'queso']]);

        foreach (['mucho', '0', '0,0', '-1', '1e3', '1.234,5', '7702001002344'] as $typed) {
            $this->assertFalse($this->agent->answer_question($order, 1, null, $typed), $typed);
        }

        $this->assertSame([], $this->lines($order));
        $this->assertCount(1, $this->questions($order));
    }

    public function testTheModelCanAnswerAWeightQuestionToo(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'heard' => 'queso']]);

        $rejected = $this->apply($order, [['op' => 'answer', 'question_id' => 1, 'quantity' => '0,250']]);

        $this->assertSame([], $rejected);
        $this->assertSame('0.250', $this->lines($order)[0]['quantity']);
    }

    public function testAWeightAnswerWithoutAWeightIsRejected(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $other  = $this->makeItem('otro');
        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'heard' => 'queso']]);

        $rejected = $this->apply($order, [
            ['op' => 'answer', 'question_id' => 1, 'item_id' => $cheese],
            ['op' => 'answer', 'question_id' => 1, 'item_id' => $other, 'quantity' => '1'],
        ]);

        $this->assertSame([Sales_agent_orders::REASON_BAD_QUANTITY, Sales_agent_orders::REASON_BAD_QUESTION], $this->reasons($rejected));
        $this->assertCount(1, $this->questions($order));
    }

    // ---------------------------------------------------------------------------------------------
    // ask_choice: one, several, none
    // ---------------------------------------------------------------------------------------------

    public function testSeveralCandidatesOpenAChoiceQuestion(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('papas francesa');
        $two   = $this->makeItem('papas criollas');

        $rejected = $this->apply($order, [['op' => 'ask_choice', 'heard' => 'papas', 'quantity' => '2', 'candidate_item_ids' => [$one, $two]]]);

        $this->assertSame([], $rejected);
        $this->assertSame([], $this->lines($order));
        $this->assertSame(
            [['question_id' => 1, 'kind' => 'choice', 'heard' => 'papas', 'quantity' => '2.000', 'candidate_item_ids' => [$one, $two]]],
            $this->questions($order),
        );
    }

    public function testOneValidCandidateBecomesAnAdd(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('papas francesa');
        $gone  = $this->makeItem('papas viejas', '10.00', null, 1);

        $rejected = $this->apply($order, [['op' => 'ask_choice', 'heard' => 'papas', 'quantity' => '2', 'candidate_item_ids' => [$one, $gone, 2147483000, 'x']]]);

        $this->assertSame([], $rejected);
        $this->assertSame([], $this->questions($order));
        $lines = $this->lines($order);
        $this->assertCount(1, $lines);
        $this->assertSame($one, (int) $lines[0]['item_id']);
        $this->assertSame('2.000', $lines[0]['quantity']);
        $this->assertSame('papas', $lines[0]['heard']);
    }

    public function testNoValidCandidateBecomesNotFound(): void
    {
        $order = $this->open();
        $gone  = $this->makeItem('viejas', '10.00', null, 1);

        $rejected = $this->apply($order, [['op' => 'ask_choice', 'heard' => 'pizza', 'candidate_item_ids' => [$gone, 2147483000]]]);

        $this->assertSame([], $rejected);
        $this->assertSame([], $this->lines($order));
        $this->assertSame([['question_id' => 1, 'kind' => 'not_found', 'heard' => 'pizza', 'quantity' => null]], $this->questions($order));
    }

    public function testDuplicateCandidatesCountOnce(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('papas');

        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'papas', 'candidate_item_ids' => [$one, (string) $one, (float) $one]]]);

        $this->assertSame([], $this->questions($order));
        $this->assertCount(1, $this->lines($order));
    }

    public function testAnAskChoiceWithoutAListOfCandidatesIsMalformed(): void
    {
        $order = $this->open();

        $rejected = $this->apply($order, [
            ['op' => 'ask_choice', 'heard' => 'x'],
            ['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => '1,2'],
        ]);

        $this->assertSame([Sales_agent_orders::REASON_MALFORMED, Sales_agent_orders::REASON_MALFORMED], $this->reasons($rejected));
    }

    public function testAnAskChoiceWithABadQuantityIsRejected(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('a');
        $two   = $this->makeItem('b');

        $rejected = $this->apply($order, [['op' => 'ask_choice', 'heard' => 'x', 'quantity' => 'dos', 'candidate_item_ids' => [$one, $two]]]);

        $this->assertSame([Sales_agent_orders::REASON_BAD_QUANTITY], $this->reasons($rejected));
        $this->assertSame([], $this->questions($order));
    }

    public function testNotFoundOpensANotice(): void
    {
        $order = $this->open();

        $rejected = $this->apply($order, [['op' => 'not_found', 'heard' => 'pizza hawaiana'], ['op' => 'not_found']]);

        $this->assertSame([Sales_agent_orders::REASON_MALFORMED], $this->reasons($rejected));
        $this->assertSame([['question_id' => 1, 'kind' => 'not_found', 'heard' => 'pizza hawaiana', 'quantity' => null]], $this->questions($order));
    }

    public function testAChoiceAnsweredByTheModelWithOneOfItsCandidatesAddsTheLine(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('papas francesa');
        $two   = $this->makeItem('papas criollas');
        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'papas', 'quantity' => '2', 'candidate_item_ids' => [$one, $two]]]);

        $rejected = $this->apply($order, [['op' => 'answer', 'question_id' => 1, 'item_id' => $two]]);

        $this->assertSame([], $rejected);
        $this->assertSame([], $this->questions($order));
        $lines = $this->lines($order);
        $this->assertSame($two, (int) $lines[0]['item_id']);
        $this->assertSame('2.000', $lines[0]['quantity'], 'the quantity heard with the question');
    }

    public function testAChoiceCannotBeAnsweredWithAProductThatIsNotAmongItsCandidates(): void
    {
        $order   = $this->open();
        $one     = $this->makeItem('papas francesa');
        $two     = $this->makeItem('papas criollas');
        $outside = $this->makeItem('gaseosa');
        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'papas', 'candidate_item_ids' => [$one, $two]]]);

        $rejected = $this->apply($order, [['op' => 'answer', 'question_id' => 1, 'item_id' => $outside]]);

        $this->assertSame([Sales_agent_orders::REASON_BAD_QUESTION], $this->reasons($rejected));
        $this->assertFalse($this->agent->answer_question($order, 1, $outside, null));
        $this->assertSame([], $this->lines($order));
        $this->assertCount(1, $this->questions($order));
    }

    public function testAChoiceAnsweredWithAWeightProductOpensItsWeightQuestion(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso campesino', '30000.00', 'kg');
        $other  = $this->makeItem('queso doble crema', '30000.00', 'kg');
        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'queso', 'candidate_item_ids' => [$cheese, $other]]]);

        $this->assertTrue($this->agent->answer_question($order, 1, $cheese, null));

        $this->assertSame([], $this->lines($order));
        $questions = $this->questions($order);
        $this->assertCount(1, $questions);
        $this->assertSame('weight', $questions[0]['kind']);
        $this->assertSame(2, $questions[0]['question_id']);
        $this->assertSame($cheese, $questions[0]['item_id']);
    }

    // ---------------------------------------------------------------------------------------------
    // Answers
    // ---------------------------------------------------------------------------------------------

    public function testTheSellerCanChooseACandidate(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('a');
        $two   = $this->makeItem('b');
        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$one, $two]]]);

        $this->assertTrue($this->agent->answer_question($order, 1, $one, null));
        $this->assertSame($one, (int) $this->lines($order)[0]['item_id']);
        $this->assertSame([], $this->questions($order));
    }

    public function testTheSellerCanSkipAnyQuestion(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('a');
        $two   = $this->makeItem('b');
        $this->apply($order, [
            ['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$one, $two]],
            ['op' => 'not_found', 'heard' => 'pizza'],
        ]);

        $this->assertTrue($this->agent->answer_question($order, 1, null, null));
        $this->assertTrue($this->agent->answer_question($order, 2, null, ''), 'an empty string is null');
        $this->assertSame([], $this->questions($order));
        $this->assertSame([], $this->lines($order));
    }

    public function testAQuestionOfAnotherOrderCannotBeAnswered(): void
    {
        $mine  = $this->open();
        $other = $this->open();
        $one   = $this->makeItem('a');
        $two   = $this->makeItem('b');
        $this->apply($other, [['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$one, $two]]]);

        $this->assertFalse($this->agent->answer_question($mine, 1, $one, null));
        $this->assertSame([Sales_agent_orders::REASON_BAD_QUESTION], $this->reasons($this->apply($mine, [['op' => 'answer', 'question_id' => 1, 'item_id' => $one]])));
        $this->assertCount(1, $this->questions($other));
        $this->assertSame([], $this->lines($mine));
        $this->assertSame([], $this->lines($other));
    }

    public function testANotFoundCanOnlyBeDismissed(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'not_found', 'heard' => 'pizza']]);

        $this->assertFalse($this->agent->answer_question($order, 1, $item, null));
        $this->assertFalse($this->agent->answer_question($order, 1, null, '2'));
        $this->assertCount(1, $this->questions($order));
    }

    public function testAnAnswerWithAnIdThatIsNotAnIdIsRejected(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('a');
        $two   = $this->makeItem('b');
        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$one, $two]]]);

        $rejected = $this->apply($order, [
            ['op' => 'answer', 'item_id' => $one],
            ['op' => 'answer', 'question_id' => 'uno', 'item_id' => $one],
            ['op' => 'answer', 'question_id' => 1, 'item_id' => 'dos'],
            ['op' => 'answer', 'question_id' => -1, 'item_id' => $one],
        ]);

        $this->assertSame(
            [Sales_agent_orders::REASON_MALFORMED, Sales_agent_orders::REASON_BAD_QUESTION, Sales_agent_orders::REASON_BAD_QUESTION, Sales_agent_orders::REASON_BAD_QUESTION],
            $this->reasons($rejected),
        );
        $this->assertCount(1, $this->questions($order));
    }

    public function testQuestionIdsAreNeverReused(): void
    {
        $order = $this->open();

        $this->apply($order, [['op' => 'not_found', 'heard' => 'a'], ['op' => 'not_found', 'heard' => 'b']]);
        $this->assertTrue($this->agent->answer_question($order, 1, null, null));
        $this->assertTrue($this->agent->answer_question($order, 2, null, null));
        $this->assertSame([], $this->questions($order));

        $this->apply($order, [['op' => 'not_found', 'heard' => 'c']]);

        $this->assertSame([3], array_column($this->questions($order), 'question_id'));
        $this->assertSame(4, (int) $this->orders->get_order($order)['next_question_id']);
    }

    // ---------------------------------------------------------------------------------------------
    // set_quantity, remove and the seller's edits
    // ---------------------------------------------------------------------------------------------

    public function testTheModelCanChangeAndRemoveALine(): void
    {
        $order = $this->open();
        $one   = $this->makeItem('a');
        $two   = $this->makeItem('b');
        $this->apply($order, [['op' => 'add', 'item_id' => $one], ['op' => 'add', 'item_id' => $two]]);
        [$first, $second] = array_map(static fn (array $line): int => (int) $line['sales_agent_order_line_id'], $this->lines($order));

        $rejected = $this->apply($order, [
            ['op' => 'set_quantity', 'line_id' => $first, 'quantity' => '3'],
            ['op' => 'remove', 'line_id' => (string) $second],
        ]);

        $this->assertSame([], $rejected);
        $lines = $this->lines($order);
        $this->assertCount(1, $lines);
        $this->assertSame('3.000', $lines[0]['quantity']);
    }

    public function testTheModelCannotTouchALineOfAnotherOrder(): void
    {
        $mine  = $this->open();
        $other = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($other, [['op' => 'add', 'item_id' => $item, 'quantity' => '2']]);
        $foreign = (int) $this->lines($other)[0]['sales_agent_order_line_id'];

        $rejected = $this->apply($mine, [
            ['op' => 'set_quantity', 'line_id' => $foreign, 'quantity' => '9'],
            ['op' => 'remove', 'line_id' => $foreign],
            ['op' => 'remove', 'line_id' => 2147483000],
            ['op' => 'remove', 'line_id' => 'x'],
            ['op' => 'remove'],
        ]);

        $this->assertSame(
            [Sales_agent_orders::REASON_BAD_LINE, Sales_agent_orders::REASON_BAD_LINE, Sales_agent_orders::REASON_BAD_LINE, Sales_agent_orders::REASON_BAD_LINE, Sales_agent_orders::REASON_MALFORMED],
            $this->reasons($rejected),
        );
        $this->assertSame('2.000', $this->lines($other)[0]['quantity']);
    }

    public function testASetQuantityNeedsAPositiveQuantity(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '2']]);
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        $rejected = $this->apply($order, [
            ['op' => 'set_quantity', 'line_id' => $line, 'quantity' => '0'],
            ['op' => 'set_quantity', 'line_id' => $line, 'quantity' => '-1'],
            ['op' => 'set_quantity', 'line_id' => $line, 'quantity' => 'tres'],
            ['op' => 'set_quantity', 'line_id' => $line],
            ['op' => 'set_quantity', 'line_id' => $line, 'quantity' => null],
        ]);

        $this->assertSame(array_fill(0, 5, Sales_agent_orders::REASON_BAD_QUANTITY), $this->reasons($rejected));
        $this->assertSame('2.000', $this->lines($order)[0]['quantity'], 'a model that says 0 must not delete the line: it has remove');
    }

    public function testTheSellerEditsAQuantityAndZeroRemovesTheLine(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('peso', '10.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '1']]);
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        $this->assertTrue($this->agent->set_line_quantity($order, $line, '0,735'));
        $this->assertSame('0.735', $this->lines($order)[0]['quantity']);
        $this->assertTrue($this->agent->set_line_quantity($order, $line, '0.5'));
        $this->assertSame('0.500', $this->lines($order)[0]['quantity']);

        $this->assertTrue($this->agent->set_line_quantity($order, $line, '0'));
        $this->assertSame([], $this->lines($order));
        $this->assertFalse($this->agent->set_line_quantity($order, $line, '2'), 'the line is gone');
    }

    public function testTheSellersEditsRefuseWhatIsNotAQuantity(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '2']]);
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        foreach (['', 'dos', '-1', '1e3', '1.234,5', '99999999'] as $typed) {
            $this->assertFalse($this->agent->set_line_quantity($order, $line, $typed), $typed);
        }

        $this->assertSame('2.000', $this->lines($order)[0]['quantity']);
    }

    public function testTheSellerCannotEditOrRemoveALineOfAnotherOrder(): void
    {
        $mine  = $this->open();
        $other = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($other, [['op' => 'add', 'item_id' => $item, 'quantity' => '2']]);
        $foreign = (int) $this->lines($other)[0]['sales_agent_order_line_id'];

        $this->assertFalse($this->agent->set_line_quantity($mine, $foreign, '9'));
        $this->assertFalse($this->agent->set_line_quantity($mine, $foreign, '0'));
        $this->assertFalse($this->agent->remove_line($mine, $foreign));
        $this->assertSame('2.000', $this->lines($other)[0]['quantity']);
    }

    public function testTheSellerRemovesALine(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        $this->assertTrue($this->agent->remove_line($order, $line));
        $this->assertFalse($this->agent->remove_line($order, $line));
        $this->assertSame([], $this->lines($order));
    }

    // ---------------------------------------------------------------------------------------------
    // Caps
    // ---------------------------------------------------------------------------------------------

    public function testAnOrderHoldsAtMostFiftyLines(): void
    {
        $order = $this->open();
        $base  = $this->makeItem('base');
        $extra = $this->makeItem('extra');
        $more  = $this->makeItem('mas');

        for ($i = 0; $i < Sales_agent_order::MAX_LINES - 1; $i++) {
            $this->lines->add_line($order, $base, '1.000', '10.00', '');
        }

        $rejected = $this->apply($order, [
            ['op' => 'add', 'item_id' => $extra],
            ['op' => 'add', 'item_id' => $more, 'heard' => 'uno más'],
            ['op' => 'add', 'item_id' => $extra, 'quantity' => '2'],
        ]);

        $this->assertSame(Sales_agent_order::MAX_LINES, count($this->lines($order)));
        $this->assertSame([Sales_agent_orders::REASON_TOO_MANY_LINES], $this->reasons($rejected));
        $this->assertSame('uno más', $rejected[0]['op']['heard']);
        $this->assertSame(
            '3.000',
            $this->db->table('sales_agent_order_lines')->where('sales_agent_order_id', $order)->where('item_id', $extra)->get()->getRowArray()['quantity'],
            'a product already in the order still takes more',
        );
    }

    public function testQuestionsAreCappedToo(): void
    {
        $order = $this->open();

        $rejected = $this->apply($order, array_map(static fn (int $i): array => ['op' => 'not_found', 'heard' => 'cosa ' . $i], range(1, Sales_agent_orders::MAX_QUESTIONS + 2)));

        $this->assertCount(Sales_agent_orders::MAX_QUESTIONS, $this->questions($order));
        $this->assertSame(array_fill(0, 2, Sales_agent_orders::REASON_TOO_MANY_LINES), $this->reasons($rejected));
    }

    // ---------------------------------------------------------------------------------------------
    // Orders that are not open
    // ---------------------------------------------------------------------------------------------

    public function testNothingChangesInAnOrderThatIsNotOpen(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item], ['op' => 'not_found', 'heard' => 'x']]);
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        $this->agent->cancel($order);

        $this->assertSame(Sales_agent_order::STATUS_CANCELLED, $this->orders->get_order($order)['status']);
        $this->assertSame([Sales_agent_orders::REASON_NOT_OPEN], $this->reasons($this->apply($order, [['op' => 'add', 'item_id' => $item]])));
        $this->assertFalse($this->agent->answer_question($order, 1, null, null));
        $this->assertFalse($this->agent->set_line_quantity($order, $line, '9'));
        $this->assertFalse($this->agent->remove_line($order, $line));
        $this->assertNull($this->agent->state($order, $this->context()));
        $this->assertCount(1, $this->lines($order));
    }

    /**
     * An order being approved (`applying`, claimed by Sales_agent_register::apply()) takes no edit
     * from anybody: a model answer, an answer, an edit or a cancel that arrives after the claim is
     * refused with not_open, and the order is exactly as the approval read it.
     */
    public function testNothingWritesAnOrderBeingApproved(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $other = $this->makeItem('b');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '2'], ['op' => 'not_found', 'heard' => 'x']]);
        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];
        $this->assertTrue($this->orders->claim_for_apply($order, self::TOKEN));
        $before = Sales_agent_orders::version_of($this->lines($order), $this->questions($order));

        $this->assertSame([Sales_agent_orders::REASON_NOT_OPEN], $this->reasons($this->apply($order, [['op' => 'add', 'item_id' => $other]])));
        $this->assertFalse($this->agent->answer_question($order, 1, null, null));
        $this->assertSame(Sales_agent_orders::REASON_NOT_OPEN, $this->agent->last_error());
        $this->assertFalse($this->agent->set_line_quantity($order, $line, '5'));
        $this->assertSame(Sales_agent_orders::REASON_NOT_OPEN, $this->agent->last_error());
        $this->assertFalse($this->agent->remove_line($order, $line));
        $this->assertSame(Sales_agent_orders::REASON_NOT_OPEN, $this->agent->last_error());
        $this->agent->cancel($order);

        $this->assertSame(Sales_agent_order::STATUS_APPLYING, $this->orders->get_order($order)['status']);
        $this->assertSame($before, Sales_agent_orders::version_of($this->lines($order), $this->questions($order)));
    }

    /**
     * The lock itself, from a second connection as a second request would be: while an edit holds the
     * order's row, an approval's claim cannot take it -- it waits (here, a one-second wait that runs
     * out) and, once the edit commits, takes it and sees what the edit wrote.
     */
    public function testAnEditHoldsTheOrderSoAClaimWaitsForIt(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $other = Database::connect(null, false);
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');
        $claim = 'UPDATE ' . $other->prefixTable('sales_agent_orders') . " SET status = 'applying' WHERE sales_agent_order_id = ? AND status = 'open'";

        try {
            $blocked = $this->orders->write_while_open($order, function (?array $locked) use ($order, $item, $other, $claim): bool {
                $this->assertNotNull($locked, 'Open: the edit gets the order.');
                $this->lines->add_line($order, $item, '1.000', '10.00', '');

                try {
                    return $other->query($claim, [$order]) === false || $other->affectedRows() === 0;
                } catch (DatabaseException) {
                    return true;    // Lock wait timeout exceeded: the claim had to wait.
                }
            });

            $this->assertTrue($blocked, 'The claim could not take the order while the edit held it.');
            $this->assertCount(1, $this->lines($order), 'The edit committed.');

            $other->query($claim, [$order]);
            $this->assertSame(1, $other->affectedRows(), 'Once the edit is done, the claim takes it.');
            $this->assertSame(Sales_agent_order::STATUS_APPLYING, $this->orders->get_order($order)['status']);
        } finally {
            $other->close();
        }
    }

    /**
     * What the panel shows carries the version apply() checks: of exactly the lines and questions it
     * holds. It stays while nothing changes and moves with every change.
     */
    public function testTheStateCarriesTheVersionOfWhatItShows(): void
    {
        $order  = $this->open();
        $item   = $this->makeItem('a');
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '2']]);
        $version = fn (): string => $this->agent->state($order, $this->context())['version'];

        $first = $version();
        $this->assertSame(Sales_agent_orders::version_of($this->lines($order), $this->questions($order)), $first);
        $this->assertSame($first, $version(), 'Read twice, the same.');

        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];
        $this->agent->set_line_quantity($order, $line, '3');
        $second = $version();
        $this->assertNotSame($first, $second, 'A quantity.');

        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'heard' => 'queso']]);
        $third = $version();
        $this->assertNotSame($second, $third, 'A question.');

        $this->db->table('sales_agent_order_lines')->where('sales_agent_order_line_id', $line)->update(['unit_price_shown' => '11.00']);
        $this->assertNotSame($third, $version(), 'The price the seller was shown.');

        // The same content, however the numbers are written, is the same version.
        $row = ['sales_agent_order_line_id' => 7, 'item_id' => 3, 'quantity' => '2', 'unit_price_shown' => '10'];
        $this->assertSame(
            Sales_agent_orders::version_of([$row], [['question_id' => 2], ['question_id' => 10]]),
            Sales_agent_orders::version_of([['quantity' => '2.000', 'unit_price_shown' => '10.00'] + $row], [['question_id' => 10], ['question_id' => 2]]),
        );
    }

    public function testCancellingDoesNotReopenAnAppliedOrder(): void
    {
        $order = $this->open();
        $this->orders->set_status($order, Sales_agent_order::STATUS_APPLIED);

        $this->agent->cancel($order);

        $this->assertSame(Sales_agent_order::STATUS_APPLIED, $this->orders->get_order($order)['status']);
    }

    public function testAnUnknownOrderHasNoState(): void
    {
        $this->assertNull($this->agent->state(2147483000, $this->context()));
        $this->assertSame([Sales_agent_orders::REASON_NOT_OPEN], $this->reasons($this->apply(2147483000, [['op' => 'not_found', 'heard' => 'x']])));
    }

    public function testCurrentAndOpenGoThroughTheSessionToken(): void
    {
        $order = $this->open(5);

        $current = $this->agent->current(self::TOKEN);

        $this->assertNotNull($current);
        $this->assertSame($order, (int) $current['sales_agent_order_id']);
        $this->assertSame(5, (int) $current['dinner_table_id']);
        $this->assertNull($this->agent->current('a-token-nobody-ever-used'));
    }

    public function testEveryChangeMovesUpdatedAt(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');

        $age = function () use ($order): void {
            $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order)->update(['updated_at' => date('Y-m-d H:i:s', time() - 1200)]);
        };
        $updated = fn (): int => (int) strtotime((string) $this->orders->get_order($order)['updated_at']);

        $age();
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);
        $this->assertGreaterThan(time() - 60, $updated(), 'apply_operations');

        $line = (int) $this->lines($order)[0]['sales_agent_order_line_id'];

        $age();
        $this->agent->set_line_quantity($order, $line, '2');
        $this->assertGreaterThan(time() - 60, $updated(), 'set_line_quantity');

        $age();
        $this->agent->remove_line($order, $line);
        $this->assertGreaterThan(time() - 60, $updated(), 'remove_line');

        $this->apply($order, [['op' => 'not_found', 'heard' => 'x']]);
        $age();
        $this->agent->answer_question($order, 1, null, null);
        $this->assertGreaterThan(time() - 60, $updated(), 'answer_question');
    }

    // ---------------------------------------------------------------------------------------------
    // state()
    // ---------------------------------------------------------------------------------------------

    public function testTheStateHasTheShapeOfTheContractKeyByKey(): void
    {
        helper('locale');

        $table  = $this->makeTable('Mesa 4');
        $order  = $this->open($table);
        $burger = $this->makeItem('hamburguesa clásica', '18000.00');
        $one    = $this->makeItem('papas a la francesa', '8000.00');
        $two    = $this->makeItem('papas criollas', '9000.00');
        $cheese = $this->makeItem('queso campesino', '30000.00', 'kg');
        $this->apply($order, [
            ['op' => 'add', 'item_id' => $burger, 'quantity' => '2', 'heard' => 'dos clásicas'],
            ['op' => 'ask_choice', 'heard' => 'papas', 'quantity' => '1', 'candidate_item_ids' => [$one, $two]],
            ['op' => 'add', 'item_id' => $cheese, 'heard' => 'queso'],
            ['op' => 'not_found', 'heard' => 'pizza hawaiana'],
        ]);

        $state = $this->agent->state($order, $this->context($table));

        $this->assertSame(
            ['order_id', 'status', 'dinner_table_id', 'dinner_table_name', 'matches_account', 'lines', 'questions', 'total', 'total_display', 'can_apply', 'version'],
            array_keys($state),
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $state['version']);
        $this->assertSame($order, $state['order_id']);
        $this->assertSame('open', $state['status']);
        $this->assertSame($table, $state['dinner_table_id']);
        $this->assertSame(self::PREFIX . 'Mesa 4', $state['dinner_table_name']);
        $this->assertTrue($state['matches_account']);

        $this->assertCount(1, $state['lines']);
        $line = $state['lines'][0];
        $this->assertSame(
            ['line_id', 'item_id', 'name', 'quantity', 'quantity_display', 'unit_price', 'unit_price_display', 'by_weight', 'unit', 'stock_warning', 'unusual_quantity', 'price_changed', 'heard'],
            array_keys($line),
        );
        $this->assertSame((int) $this->lines($order)[0]['sales_agent_order_line_id'], $line['line_id']);
        $this->assertSame($burger, $line['item_id']);
        $this->assertSame(self::PREFIX . 'hamburguesa clásica', $line['name']);
        $this->assertSame('2', $line['quantity']);
        $this->assertSame(to_quantity_decimals('2'), $line['quantity_display']);
        $this->assertSame('18000.00', $line['unit_price']);
        $this->assertSame(to_currency('18000.00'), $line['unit_price_display']);
        $this->assertFalse($line['by_weight']);
        $this->assertSame('', $line['unit']);
        $this->assertSame('', $line['stock_warning']);
        $this->assertFalse($line['unusual_quantity']);
        $this->assertFalse($line['price_changed']);
        $this->assertSame('dos clásicas', $line['heard']);

        $this->assertCount(3, $state['questions']);
        [$choice, $weight, $notFound] = $state['questions'];

        $this->assertSame(['question_id', 'kind', 'heard', 'quantity', 'candidates'], array_keys($choice));
        $this->assertSame(1, $choice['question_id']);
        $this->assertSame('choice', $choice['kind']);
        $this->assertSame('papas', $choice['heard']);
        $this->assertSame('1', $choice['quantity']);
        $this->assertSame(
            [
                ['item_id' => $one, 'name' => self::PREFIX . 'papas a la francesa', 'unit_price_display' => to_currency('8000.00'), 'stock_warning' => ''],
                ['item_id' => $two, 'name' => self::PREFIX . 'papas criollas', 'unit_price_display' => to_currency('9000.00'), 'stock_warning' => ''],
            ],
            $choice['candidates'],
        );

        $this->assertSame(['question_id', 'kind', 'heard', 'item_id', 'name', 'unit'], array_keys($weight));
        $this->assertSame('weight', $weight['kind']);
        $this->assertSame($cheese, $weight['item_id']);
        $this->assertSame(self::PREFIX . 'queso campesino', $weight['name']);
        $this->assertSame('kg', $weight['unit']);
        $this->assertSame('queso', $weight['heard']);

        $this->assertSame(['question_id', 'kind', 'heard'], array_keys($notFound));
        $this->assertSame('not_found', $notFound['kind']);
        $this->assertSame('pizza hawaiana', $notFound['heard']);

        $this->assertSame('36000.00', $state['total']);
        $this->assertSame(to_currency('36000.00'), $state['total_display']);
        $this->assertFalse($state['can_apply'], 'a choice and a weight are still open');
    }

    public function testAWeightLineShowsItsWeightAtTheQuantityScaleAndItsUnit(): void
    {
        $order  = $this->open();
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $cheese, 'quantity' => '0,735']]);

        $line = $this->agent->state($order, $this->context())['lines'][0];

        $this->assertTrue($line['by_weight']);
        $this->assertSame('kg', $line['unit']);
        $this->assertSame('0.735', $line['quantity']);
        $this->assertStringContainsString('735', $line['quantity_display']);
        $this->assertStringNotContainsString('1', $line['quantity_display'], 'never rounded to a whole kilo');
    }

    public function testTheTotalIsTheTillsExactTotalWithAKit(): void
    {
        helper('locale');

        $order = $this->open();
        $bread = $this->makeItem('pan', '2000.00');
        $solo  = $this->makeItem('jugo', '5000.00');
        $kit   = $this->makeKit('combo', '30000.00', [[$bread, '1']], PRICE_OPTION_KIT);
        $this->apply($order, [
            ['op' => 'add', 'item_id' => $kit, 'quantity' => '2'],
            ['op' => 'add', 'item_id' => $solo, 'quantity' => '1'],
        ]);

        $state = $this->agent->state($order, $this->context());

        $this->assertSame('65000.00', $state['total'], '2 combos at the kit price plus a juice');
        $this->assertSame(to_currency('65000.00'), $state['total_display']);
        $this->assertTrue($state['can_apply']);
    }

    public function testAnEmptyOrderHasATotalOfZeroAndCannotBeApplied(): void
    {
        $order = $this->open();

        $state = $this->agent->state($order, $this->context());

        $this->assertSame('0.00', $state['total']);
        $this->assertSame([], $state['lines']);
        $this->assertFalse($state['can_apply']);
    }

    public function testWhenThePricingFailsTheStateIsStillBuiltWithoutATotal(): void
    {
        $agent = new class () extends Sales_agent_orders {
            protected function pricing(): Sales_agent_pricing
            {
                return new class () extends Sales_agent_pricing {
                    public function quote(array $base_cart, array $lines, int $item_location, int $customer_id, string $discount, int $discount_type): array
                    {
                        throw new RuntimeException('sin impuestos');
                    }
                };
            }
        };

        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);

        $state = $agent->state($order, $this->context());

        $this->assertNotNull($state);
        $this->assertCount(1, $state['lines']);
        $this->assertNull($state['total']);
        $this->assertSame(lang('Sales_agent.orders_total_unavailable'), $state['total_display']);
        $this->assertNotSame('', $state['total_display']);
        $this->assertFalse($state['can_apply']);
    }

    public function testWhenTheTillWouldRefuseALineTheStateHasNoTotalAndCannotBeApplied(): void
    {
        $order = $this->open();
        $good  = $this->makeItem('bueno');
        $gone  = $this->makeItem('se borra');
        $this->apply($order, [['op' => 'add', 'item_id' => $good], ['op' => 'add', 'item_id' => $gone]]);
        $this->db->table('items')->where('item_id', $gone)->update(['deleted' => 1]);

        $state = $this->agent->state($order, $this->context());

        $this->assertCount(2, $state['lines'], 'a line whose product was deleted is still shown');
        $this->assertNull($state['total']);
        $this->assertSame(lang('Sales_agent.orders_total_unavailable'), $state['total_display']);
        $this->assertFalse($state['can_apply']);
    }

    public function testAChangedPriceIsFlaggedAndShownAtTheCataloguePrice(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a', '10.00');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '2']]);

        $this->assertFalse($this->agent->state($order, $this->context())['lines'][0]['price_changed']);

        $this->db->table('items')->where('item_id', $item)->update(['unit_price' => '12.50']);

        $state = $this->agent->state($order, $this->context());

        $this->assertTrue($state['lines'][0]['price_changed']);
        $this->assertSame('12.50', $state['lines'][0]['unit_price']);
        $this->assertSame('25.00', $state['total'], 'the total is at the price of now');
        $this->assertSame('10.00', $this->lines($order)[0]['unit_price_shown'], 'what the seller was shown is kept');
    }

    public function testNameAndPriceAreReadFromTheDatabaseWhenTheStateIsBuilt(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('viejo');
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);
        $this->db->table('items')->where('item_id', $item)->update(['name' => self::PREFIX . 'nuevo']);

        $this->assertSame(self::PREFIX . 'nuevo', $this->agent->state($order, $this->context())['lines'][0]['name']);
    }

    public function testAnOrderForAnotherAccountDoesNotMatch(): void
    {
        $table = $this->makeTable('Mesa 7');
        $order = $this->open($table);
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);

        $other = $this->agent->state($order, $this->context($table + 1));
        $none  = $this->agent->state($order, $this->context(null));
        $same  = $this->agent->state($order, $this->context($table));

        $this->assertFalse($other['matches_account']);
        $this->assertFalse($other['can_apply']);
        $this->assertSame(self::PREFIX . 'Mesa 7', $other['dinner_table_name'], 'it names the account the order is FOR');
        $this->assertFalse($none['matches_account']);
        $this->assertTrue($same['matches_account']);
        $this->assertTrue($same['can_apply']);
    }

    public function testAnOrderWithNoAccountMatchesAContextWithNoAccount(): void
    {
        $order = $this->open(null);

        $state = $this->agent->state($order, $this->context(null));

        $this->assertNull($state['dinner_table_id']);
        $this->assertNull($state['dinner_table_name']);
        $this->assertTrue($state['matches_account']);
    }

    public function testOnlyNotFoundQuestionsDoNotBlockTheApproval(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item], ['op' => 'not_found', 'heard' => 'pizza']]);

        $this->assertTrue($this->agent->state($order, $this->context())['can_apply']);
    }

    public function testAnOpenChoiceOrWeightBlocksTheApproval(): void
    {
        $order  = $this->open();
        $item   = $this->makeItem('a');
        $one    = $this->makeItem('b');
        $two    = $this->makeItem('c');
        $cheese = $this->makeItem('queso', '30000.00', 'kg');
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);
        $this->assertTrue($this->agent->state($order, $this->context())['can_apply']);

        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$one, $two]]]);
        $this->assertFalse($this->agent->state($order, $this->context())['can_apply'], 'choice');
        $this->agent->answer_question($order, 1, null, null);
        $this->assertTrue($this->agent->state($order, $this->context())['can_apply']);

        $this->apply($order, [['op' => 'add', 'item_id' => $cheese]]);
        $this->assertFalse($this->agent->state($order, $this->context())['can_apply'], 'weight');
    }

    public function testAnOrderWithoutLinesCannotBeApplied(): void
    {
        $order = $this->open();
        $this->apply($order, [['op' => 'not_found', 'heard' => 'pizza']]);

        $this->assertFalse($this->agent->state($order, $this->context())['can_apply']);
    }

    public function testAChoiceWhoseCandidatesAreAllGoneStillBlocks(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $one   = $this->makeItem('b');
        $two   = $this->makeItem('c');
        $this->apply($order, [['op' => 'add', 'item_id' => $item], ['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$one, $two]]]);
        $this->db->table('items')->whereIn('item_id', [$one, $two])->update(['deleted' => 1]);

        $state = $this->agent->state($order, $this->context());

        $this->assertSame([], $state['questions'][0]['candidates']);
        $this->assertFalse($state['can_apply']);
    }

    public function testAQuantityAboveTheThresholdIsFlaggedNotBlocked(): void
    {
        $order = $this->open();
        $item  = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '21']]);

        $state = $this->agent->state($order, $this->context());

        $this->assertTrue($state['lines'][0]['unusual_quantity']);
        $this->assertTrue($state['can_apply']);

        $this->agent->set_line_quantity($order, $state['lines'][0]['line_id'], '20');
        $this->assertFalse($this->agent->state($order, $this->context())['lines'][0]['unusual_quantity'], 'exactly the threshold is normal');
    }

    public function testTheThresholdIsConfigurable(): void
    {
        $ospos                                         = config(OSPOS::class);
        $ospos->settings['sales_agent_quantity_alert'] = '3';
        $order                                         = $this->open();
        $item                                          = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item, 'quantity' => '4']]);

        $this->assertTrue($this->agent->state($order, $this->context())['lines'][0]['unusual_quantity']);
    }

    public function testStockWarningsUseTheTillsRuleAndTexts(): void
    {
        $order   = $this->open();
        $empty   = $this->makeItem('agotado', '10.00', null, 0, ITEM, '0', HAS_STOCK, '0');
        $low     = $this->makeItem('poco', '10.00', null, 0, ITEM, '5', HAS_STOCK, '10');
        $plenty  = $this->makeItem('mucho', '10.00', null, 0, ITEM, '500', HAS_STOCK, '10');
        $noStock = $this->makeItem('servicio', '10.00', null, 0, ITEM, '0', HAS_NO_STOCK);
        $this->apply($order, [
            ['op' => 'add', 'item_id' => $empty],
            ['op' => 'add', 'item_id' => $low],
            ['op' => 'add', 'item_id' => $plenty],
            ['op' => 'add', 'item_id' => $noStock],
        ]);

        $warnings = array_column($this->agent->state($order, $this->context())['lines'], 'stock_warning', 'item_id');

        $this->assertSame(lang('Sales.quantity_less_than_zero'), $warnings[$empty]);
        $this->assertSame(lang('Sales.quantity_less_than_reorder_level'), $warnings[$low]);
        $this->assertSame('', $warnings[$plenty]);
        $this->assertSame('', $warnings[$noStock]);
    }

    public function testACandidateCarriesItsStockWarning(): void
    {
        $order  = $this->open();
        $empty  = $this->makeItem('agotado', '10.00', null, 0, ITEM, '0');
        $plenty = $this->makeItem('mucho');
        $this->apply($order, [['op' => 'ask_choice', 'heard' => 'x', 'candidate_item_ids' => [$empty, $plenty]]]);

        $candidates = $this->agent->state($order, $this->context())['questions'][0]['candidates'];

        $this->assertSame(lang('Sales.quantity_less_than_zero'), $candidates[0]['stock_warning']);
        $this->assertSame('', $candidates[1]['stock_warning']);
    }

    public function testStockIsReadByIdNotByPrintedCode(): void
    {
        // Another product whose printed code equals this one's id: Sale_lib::out_of_stock() would read
        // THAT product's stock. The warning must be about the product in the order.
        $order = $this->open();
        $item  = $this->makeItem('agotado', '10.00', null, 0, ITEM, '0');
        $decoy = $this->makeItem('señuelo', '10.00', null, 0, ITEM, '9999');
        $this->db->table('items')->where('item_id', $decoy)->update(['item_number' => (string) $item]);
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);

        $this->assertSame(lang('Sales.quantity_less_than_zero'), $this->agent->state($order, $this->context())['lines'][0]['stock_warning']);
    }

    public function testProductNamesAreNotAlteredByTheState(): void
    {
        $order = $this->open();
        $evil  = $this->makeItem('<script>alert(1)</script> & "pan"');
        $one   = $this->makeItem('<b>uno</b>');
        $two   = $this->makeItem('dos');
        $this->apply($order, [
            ['op' => 'add', 'item_id' => $evil, 'heard' => '<img src=x onerror=alert(1)>'],
            ['op' => 'ask_choice', 'heard' => '<i>papas</i>', 'candidate_item_ids' => [$one, $two]],
        ]);

        $state = $this->agent->state($order, $this->context());

        $this->assertSame(self::PREFIX . '<script>alert(1)</script> & "pan"', $state['lines'][0]['name']);
        $this->assertSame('<img src=x onerror=alert(1)>', $state['lines'][0]['heard']);
        $this->assertSame('<i>papas</i>', $state['questions'][0]['heard']);
        $this->assertSame(self::PREFIX . '<b>uno</b>', $state['questions'][0]['candidates'][0]['name']);
    }

    public function testTheStateDoesNotTouchTheSession(): void
    {
        $session = service('session');
        $before  = $session->get();
        $order   = $this->open();
        $item    = $this->makeItem('a');
        $this->apply($order, [['op' => 'add', 'item_id' => $item]]);

        $this->agent->state($order, $this->context());

        $this->assertSame($before, $session->get());
    }

    // ---------------------------------------------------------------------------------------------
    // What the seller reads for a discarded operation
    // ---------------------------------------------------------------------------------------------

    public function testEveryReasonHasATextThatNamesWhatWasHeard(): void
    {
        $reasons = [
            Sales_agent_orders::REASON_UNKNOWN_ITEM,
            Sales_agent_orders::REASON_NOT_ORDERABLE,
            Sales_agent_orders::REASON_BAD_LINE,
            Sales_agent_orders::REASON_BAD_QUESTION,
            Sales_agent_orders::REASON_BAD_QUANTITY,
            Sales_agent_orders::REASON_TOO_MANY_LINES,
            Sales_agent_orders::REASON_MALFORMED,
            Sales_agent_orders::REASON_NOT_OPEN,
        ];

        foreach ($reasons as $reason) {
            $text = $this->agent->describe_rejected([['op' => ['op' => 'add', 'heard' => 'pizza hawaiana'], 'reason' => $reason]])[0];

            $this->assertNotSame('', $text, $reason);
            $this->assertStringNotContainsString('Sales_agent.', $text, $reason . ': the key did not resolve');
            $this->assertStringNotContainsString('{', $text, $reason . ': an argument was left unreplaced');

            if ($reason !== Sales_agent_orders::REASON_NOT_OPEN) {
                $this->assertStringContainsString('pizza hawaiana', $text, $reason);
            }
        }
    }

    public function testADiscardedOperationWithoutWhatWasHeardStillReadsWell(): void
    {
        $texts = $this->agent->describe_rejected([
            ['op' => ['op' => 'remove', 'line_id' => 3], 'reason' => Sales_agent_orders::REASON_BAD_LINE],
            ['op' => ['value' => 'x'], 'reason' => 'something_new'],
        ]);

        $this->assertCount(2, $texts);
        $this->assertStringContainsString(lang('Sales_agent.orders_unnamed'), $texts[0]);
        $this->assertNotSame('', $texts[1]);
    }

    public function testTheQuantityScaleIsTheTillsFloor(): void
    {
        // The business shows whole quantities (quantity_decimals 0) and weights still keep their grams.
        $this->assertSame(3, Item_quantity::quantity_scale());
    }
}
