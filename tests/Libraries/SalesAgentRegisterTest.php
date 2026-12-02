<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Register_line_adder;
use App\Libraries\Sale_lib;
use App\Libraries\Sales_agent_orders;
use App\Libraries\Sales_agent_register;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockSession;
use Config\OSPOS;
use Config\Services;

/**
 * The approved order into the account, whole or not at all (App\Libraries\Sales_agent_register).
 *
 * Every error code of apply() is produced here, each one with the cart proved untouched; then what
 * a successful load puts in the cart (a kit with its ingredients, the effective discount, the stock
 * warnings), and what mark_applied() and link_sale() write.
 *
 * SHARED DATABASE: own items, kits and orders -- the orders told apart by their session token hash --
 * removed in tearDown. Never a truncate; app_config is never written.
 *
 * @internal
 */
final class SalesAgentRegisterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const LOCATION   = 1;    // The 'stock' location seeded by initial_schema.sql
    private const PREFIX     = 'SAR-TEST ';
    private const HASH       = 'd0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0';
    private const OTHER_HASH = 'e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sale_lib $saleLib;
    private Sales_agent_register $register;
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
        $this->deleteOrders();

        $this->saleLib  = new Sale_lib();
        $this->register = new Sales_agent_register();
    }

    protected function tearDown(): void
    {
        bcscale($this->ambientScale);

        $this->deleteOrders();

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
    // Every refusal, before the cart is touched
    // ---------------------------------------------------------------------------------------------

    public function testAnOrderThatDoesNotExistIsNotFound(): void
    {
        $cart = $this->seedCart();

        $result = $this->approve(999999999);

        $this->assertRefused('not_found', $result, $cart);
        $this->assertNull($result['order']);
    }

    /**
     * Another session's order is answered exactly like a missing one, and is left alone.
     */
    public function testAnotherSessionsOrderIsNotFound(): void
    {
        $item  = $this->makeItem('ajeno', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00']], null, self::OTHER_HASH);
        $cart  = $this->seedCart();

        $result = $this->approve($order);

        $this->assertRefused('not_found', $result, $cart);
        $this->assertNull($result['order']);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->orderStatus($order));
    }

    public function testAnOrderAlreadyAppliedOrCancelledIsNotOpen(): void
    {
        $item = $this->makeItem('cerrado', '10.00');
        $cart = $this->seedCart();

        foreach ([Sales_agent_order::STATUS_APPLIED, Sales_agent_order::STATUS_CANCELLED, Sales_agent_order::STATUS_FAILED] as $status) {
            $order = $this->makeOrder([[$item, '1', '10.00']]);
            model(Sales_agent_order::class, false)->set_status($order, $status);

            $this->assertRefused('not_open', $this->approve($order), $cart);
        }
    }

    /**
     * Left untouched longer than EXPIRY_MINUTES: expired, and marked so on the way in -- the same
     * rule as Sales_agent_order::get_open().
     */
    public function testAnOrderLeftTooLongIsExpiredAndMarkedSo(): void
    {
        $item  = $this->makeItem('viejo', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00']]);
        $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order)
            ->update(['updated_at' => date('Y-m-d H:i:s', time() - (Sales_agent_order::EXPIRY_MINUTES + 1) * 60)]);
        $cart = $this->seedCart();

        $this->assertRefused('expired', $this->approve($order), $cart);
        $this->assertSame(Sales_agent_order::STATUS_EXPIRED, $this->orderStatus($order));

        $this->assertRefused('expired', $this->approve($order), $cart, 'Already marked: still expired.');
    }

    /**
     * A choice or a weight still to answer stops the load; a "not found" notice does not.
     */
    public function testOpenChoiceOrWeightQuestionsStopTheLoadButNotFoundDoesNot(): void
    {
        $item = $this->makeItem('con pregunta', '10.00');
        $cart = $this->seedCart();

        foreach (['choice', 'weight'] as $kind) {
            $order = $this->makeOrder([[$item, '1', '10.00']]);
            model(Sales_agent_order::class, false)->save_questions($order, [['question_id' => 1, 'kind' => $kind, 'heard' => 'algo']], 2);

            $this->assertRefused('pending_questions', $this->approve($order), $cart, $kind);
        }

        $order = $this->makeOrder([[$item, '1', '10.00']]);
        model(Sales_agent_order::class, false)->save_questions($order, [['question_id' => 1, 'kind' => 'not_found', 'heard' => 'pizza']], 2);

        $this->assertTrue($this->approve($order)['ok']);
    }

    public function testAnOrderWithoutLinesIsEmpty(): void
    {
        $order = $this->makeOrder([]);
        $cart  = $this->seedCart();

        $this->assertRefused('empty', $this->approve($order), $cart);
    }

    public function testOnlyPlainSaleModeLoadsAnOrder(): void
    {
        $item = $this->makeItem('modo', '10.00');
        $cart = $this->seedCart();

        foreach (['return', 'sale_quote', 'sale_invoice', 'sale_work_order'] as $mode) {
            $order = $this->makeOrder([[$item, '1', '10.00']]);

            $this->assertRefused('wrong_mode', $this->approve($order, ['mode' => $mode]), $cart, $mode);
        }
    }

    /**
     * The order was taken for one account and the register shows another: not loaded, in either
     * direction.
     */
    public function testAnOrderForAnotherAccountIsNotLoaded(): void
    {
        $item = $this->makeItem('cuenta', '10.00');
        $cart = $this->seedCart();

        $forTable = $this->makeOrder([[$item, '1', '10.00']], 7);
        $this->assertRefused('wrong_account', $this->approve($forTable, ['dinner_table_id' => 8]), $cart);
        $this->assertRefused('wrong_account', $this->approve($forTable, ['dinner_table_id' => null]), $cart);

        $forNone = $this->makeOrder([[$item, '1', '10.00']], null);
        $this->assertRefused('wrong_account', $this->approve($forNone, ['dinner_table_id' => 7]), $cart);

        $this->assertTrue($this->approve($forTable, ['dinner_table_id' => 7])['ok'], 'The same account loads.');
    }

    /**
     * The catalogue price moved since the seller saw it: not loaded, and the line now carries the
     * new price, so the panel shows it and the next approval is of what the till will charge.
     */
    public function testAChangedPriceIsNotLoadedAndTheLineShowsTheNewOne(): void
    {
        $item  = $this->makeItem('subió', '12.50');
        $same  = $this->makeItem('igual', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00'], [$same, '1', '10.00']]);
        $cart  = $this->seedCart();

        $result = $this->approve($order);

        $this->assertRefused('price_changed', $result, $cart);

        $shown = array_column(model(Sales_agent_order_line::class, false)->get_lines($order), 'unit_price_shown', 'item_id');
        $this->assertSame(0, bccomp((string) $shown[$item], '12.50', 2), 'The changed line shows the new price.');
        $this->assertSame(0, bccomp((string) $shown[$same], '10.00', 2));
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->orderStatus($order));

        $this->assertTrue($this->approve($order)['ok'], 'Approved again at the new price, it loads.');
    }

    // ---------------------------------------------------------------------------------------------
    // All or nothing
    // ---------------------------------------------------------------------------------------------

    /**
     * A product deleted after it was proposed: the first line went in, the second cannot. The cart
     * is exactly as it was, and the order is still open.
     */
    public function testALineThatCannotGoInLeavesTheCartAsItWas(): void
    {
        $first   = $this->makeItem('primero', '10.00');
        $deleted = $this->makeItem('borrado después', '10.00');
        $order   = $this->makeOrder([[$first, '1', '10.00'], [$deleted, '1', '10.00']]);
        $this->db->table('items')->where('item_id', $deleted)->update(['deleted' => 1]);
        $cart = $this->seedCart();

        $this->assertRefused('add_failed', $this->approve($order), $cart);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->orderStatus($order), 'The claim was given back.');

        // Approvable again: once the product can be sold, the same order loads.
        $this->db->table('items')->where('item_id', $deleted)->update(['deleted' => 0]);
        $this->assertTrue($this->approve($order)['ok']);
    }

    // ---------------------------------------------------------------------------------------------
    // Claimed once: never loaded twice
    // ---------------------------------------------------------------------------------------------

    /**
     * Two approvals of the same order one after the other: only the first loads it.
     */
    public function testTwoApprovalsOfTheSameOrderLoadItOnce(): void
    {
        $item  = $this->makeItem('dos veces', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00']]);

        $this->assertTrue($this->approve($order)['ok']);
        $this->assertSame(Sales_agent_order::STATUS_APPLYING, $this->orderStatus($order));
        $cart = $this->saleLib->get_cart();

        $this->assertRefused('not_open', $this->approve($order), $cart);
        $this->assertSame(0, bccomp($this->quantities()[$item], '1', 3), 'Loaded once.');
    }

    /**
     * The claim itself: two approvals that both passed the checks at the same moment cannot both
     * take the order, and another session cannot take it at all.
     */
    public function testOnlyOneClaimTakesTheOrder(): void
    {
        $item   = $this->makeItem('reclamo', '10.00');
        $order  = $this->makeOrder([[$item, '1', '10.00']]);
        $orders = model(Sales_agent_order::class, false);

        $this->assertFalse($orders->claim_for_apply($order, self::OTHER_HASH), 'Not another session\'s.');
        $this->assertTrue($orders->claim_for_apply($order, self::HASH));
        $this->assertFalse($orders->claim_for_apply($order, self::HASH), 'Already taken.');
    }

    /**
     * Loaded, but recording `applied` never happened (it failed, or the request died): the order
     * stays claimed and is never offered or approved again -- the seller dictates it anew.
     */
    public function testAnOrderLeftClaimedIsNeverOfferedOrApprovedAgain(): void
    {
        $item  = $this->makeItem('a medias', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00']]);

        $this->assertTrue($this->approve($order)['ok']);

        $this->assertNull(model(Sales_agent_order::class, false)->get_open(self::HASH), 'Not offered in the panel.');
        $this->assertSame('not_open', $this->approve($order)['error']);
    }

    /**
     * The caller could not save the tab and gives the claim back: open, and approvable again.
     */
    public function testReleasingTheClaimOpensTheOrderAgain(): void
    {
        $item  = $this->makeItem('devuelto', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00']]);
        $this->assertTrue($this->approve($order)['ok']);

        $this->register->release($order);

        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->orderStatus($order));
        $this->assertSame($order, (int) model(Sales_agent_order::class, false)->get_open(self::HASH)['sales_agent_order_id']);

        $this->claim($order);
        $this->register->mark_applied($order, 'button', null);
        $this->register->release($order);
        $this->assertSame(Sales_agent_order::STATUS_APPLIED, $this->orderStatus($order), 'Only a claimed order is released.');
    }

    // ---------------------------------------------------------------------------------------------
    // What is loaded is what the panel showed
    // ---------------------------------------------------------------------------------------------

    /**
     * THE CASE THE VERSION EXISTS FOR. The panel showed one line; a slow model answer (the session is
     * closed while the model thinks) added another after the panel was drawn. Approving what was shown
     * loads nothing: the order is not what the seller saw. It is open again, to look at and approve.
     */
    public function testALineAddedAfterThePanelWasDrawnIsNotLoaded(): void
    {
        $shown  = $this->makeItem('mostrado', '10.00');
        $unseen = $this->makeItem('nunca visto', '10.00');
        $order  = $this->makeOrder([[$shown, '1', '10.00']]);
        $agent  = new Sales_agent_orders();
        $state  = $agent->state($order, ['item_location' => self::LOCATION, 'cart' => [], 'customer_id' => NEW_ENTRY, 'discount' => '0', 'discount_type' => PERCENT, 'dinner_table_id' => null]);
        $this->assertSame($this->versionOf($order), $state['version'], 'The panel shows the version apply() checks.');

        $this->assertSame([], $agent->apply_operations($order, [['op' => 'add', 'item_id' => $unseen, 'quantity' => '1', 'heard' => 'tarde']]));
        $cart = $this->seedCart();

        $result = $this->register->apply($this->saleLib, $order, $this->context(['order_version' => $state['version']]));

        $this->assertRefused('changed', $result, $cart);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->orderStatus($order), 'Released: open again.');
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $result['order']['status']);
        $this->assertCount(2, $result['order']['lines'], 'The order handed back is what it holds now.');

        // Seen again (a new version), it loads -- both lines.
        $this->assertTrue($this->approve($order)['ok']);
        $this->assertSame(0, bccomp($this->quantities()[$unseen], '1', 3));
    }

    /**
     * A question the seller never saw changes the version too, even one that would not block (a
     * "not found" notice), and so does a quantity changed behind the panel.
     */
    public function testAnyChangeAfterThePanelWasDrawnStopsTheLoad(): void
    {
        $item  = $this->makeItem('cambiante', '10.00');
        $agent = new Sales_agent_orders();
        $cart  = $this->seedCart();

        $noticed = $this->makeOrder([[$item, '1', '10.00']]);
        $version = $this->versionOf($noticed);
        $agent->apply_operations($noticed, [['op' => 'not_found', 'heard' => 'pizza']]);
        $this->assertRefused('changed', $this->register->apply($this->saleLib, $noticed, $this->context(['order_version' => $version])), $cart, 'a question');

        $edited  = $this->makeOrder([[$item, '1', '10.00']]);
        $version = $this->versionOf($edited);
        $this->assertTrue($agent->set_line_quantity($edited, (int) model(Sales_agent_order_line::class, false)->get_lines($edited)[0]['sales_agent_order_line_id'], '3'));
        $this->assertRefused('changed', $this->register->apply($this->saleLib, $edited, $this->context(['order_version' => $version])), $cart, 'a quantity');
    }

    /**
     * Without a version -- a page drawn before it existed, a hand-made POST -- nothing is loaded.
     */
    public function testWithoutAVersionNothingIsLoaded(): void
    {
        $item  = $this->makeItem('sin versión', '10.00');
        $order = $this->makeOrder([[$item, '1', '10.00']]);
        $cart  = $this->seedCart();

        $this->assertRefused('changed', $this->register->apply($this->saleLib, $order, $this->context()), $cart);
        $this->assertRefused('changed', $this->register->apply($this->saleLib, $order, $this->context(['order_version' => str_repeat('0', 64)])), $cart);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->orderStatus($order));
    }

    /**
     * The version the panel showed, unchanged: the order loads, exactly its lines.
     */
    public function testTheVersionShownLoadsTheOrder(): void
    {
        $item  = $this->makeItem('igual que se vio', '10.00');
        $order = $this->makeOrder([[$item, '2', '10.00']]);
        $state = (new Sales_agent_orders())->state($order, ['item_location' => self::LOCATION, 'cart' => [], 'customer_id' => NEW_ENTRY, 'discount' => '0', 'discount_type' => PERCENT, 'dinner_table_id' => null]);

        $result = $this->register->apply($this->saleLib, $order, $this->context(['order_version' => $state['version']]));

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame(Sales_agent_order::STATUS_APPLYING, $result['order']['status']);
        $this->assertSame([$item => '2.000'], $this->quantities());
    }

    public function testAQuantityThatIsNotAPositiveNumberIsNotLoaded(): void
    {
        $item  = $this->makeItem('cero', '10.00');
        $other = $this->makeItem('otro', '10.00');
        $order = $this->makeOrder([[$other, '1', '10.00'], [$item, '0', '10.00']]);
        $cart  = $this->seedCart();

        $this->assertRefused('add_failed', $this->approve($order), $cart);
    }

    // ---------------------------------------------------------------------------------------------
    // What goes in
    // ---------------------------------------------------------------------------------------------

    /**
     * Two kits: the kit twice, each ingredient times two, after what the account already had.
     */
    public function testTwoKitsGoInWithTheirIngredientsTimesTwo(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $cheese  = $this->makeItem('queso', '10.00');
        $kitItem = $this->makeKit('combo', '30.00', [[$bread, '1'], [$cheese, '2']]);
        $order   = $this->makeOrder([[$kitItem, '2', '30.00']]);
        $this->seedCart();

        $result = $this->approve($order);

        $this->assertTrue($result['ok']);
        $this->assertSame('', $result['error']);
        $this->assertSame($order, (int) $result['order']['sales_agent_order_id']);

        $quantities = $this->quantities();
        $this->assertSame(0, bccomp($quantities[$kitItem], '2', 3));
        $this->assertSame(0, bccomp($quantities[$bread], '2', 3));
        $this->assertSame(0, bccomp($quantities[$cheese], '4', 3));
        $this->assertCount(4, $this->saleLib->get_cart(), 'The seeded line, the kit and its two ingredients.');
    }

    /**
     * A recipe with a deleted ingredient ("Pavo navideño" in Casaletto) is loaded and charged: the
     * kit and both ingredients. The deleted product itself, asked for on its own, still is not (see
     * testALineThatCannotGoInLeavesTheCartAsItWas).
     */
    public function testAKitWithADeletedIngredientIsLoadedAndCharged(): void
    {
        $bread   = $this->makeItem('pan', '10.00');
        $deleted = $this->makeItem('ingrediente borrado', '4.00');
        $kitItem = $this->makeKit('pavo', '30.00', [[$bread, '1'], [$deleted, '1']]);
        $this->db->table('items')->where('item_id', $deleted)->update(['deleted' => 1]);
        $order = $this->makeOrder([[$kitItem, '1', '30.00']]);

        $result = $this->approve($order);

        $this->assertTrue($result['ok'], $result['error']);

        $quantities = $this->quantities();
        $this->assertSame(0, bccomp($quantities[$kitItem], '1', 3));
        $this->assertSame(0, bccomp($quantities[$deleted], '1', 3));

        $kitLine = array_values(array_filter($this->saleLib->get_cart(), static fn (array $line): bool => (int) $line['item_id'] === $kitItem))[0];
        $this->assertSame(0, bccomp((string) $kitLine['price'], '30.00', 2), 'The dish is charged.');
    }

    /**
     * The discount handed over -- the one Sales::_effective_discount() answers -- is the one each
     * line gets, as when the cashier types the product.
     */
    public function testTheEffectiveDiscountIsApplied(): void
    {
        $item  = $this->makeItem('rebajado', '10.00');
        $order = $this->makeOrder([[$item, '3', '10.00']]);

        $this->assertTrue($this->approve($order, ['discount' => '15', 'discount_type' => PERCENT])['ok']);

        $line = array_values($this->saleLib->get_cart())[0];
        $this->assertSame(0, bccomp((string) $line['discount'], '15', 2));
        $this->assertSame(PERCENT, (int) $line['discount_type']);
        $this->assertSame(0, bccomp((string) $line['quantity'], '3', 3));
    }

    /**
     * The register's own stock warning, said about the product it concerns.
     */
    public function testStockWarningsNameTheProduct(): void
    {
        $empty = $this->makeItem('sin existencias', '10.00', '0');
        $full  = $this->makeItem('con existencias', '10.00');
        $order = $this->makeOrder([[$empty, '1', '10.00'], [$full, '1', '10.00']]);

        $result = $this->approve($order);

        $this->assertTrue($result['ok']);
        $this->assertSame([self::PREFIX . 'sin existencias: ' . lang('Sales.quantity_less_than_zero')], $result['warnings']);
    }

    // ---------------------------------------------------------------------------------------------
    // Afterwards
    // ---------------------------------------------------------------------------------------------

    public function testMarkAppliedRecordsHowAndWhen(): void
    {
        $item   = $this->makeItem('aprobado', '10.00');
        $orders = model(Sales_agent_order::class, false);

        $byVoice = $this->makeOrder([[$item, '1', '10.00']]);
        $this->claim($byVoice);
        $this->register->mark_applied($byVoice, 'voice', 321);
        $row = $orders->get_order($byVoice);
        $this->assertSame(Sales_agent_order::STATUS_APPLIED, $row['status']);
        $this->assertSame('voice', $row['approved_via']);
        $this->assertNotNull($row['applied_at']);
        $this->assertSame(321, (int) $row['sale_id']);

        $unknown = $this->makeOrder([[$item, '1', '10.00']]);
        $this->claim($unknown);
        $this->register->mark_applied($unknown, 'telepathy', null);
        $row = $orders->get_order($unknown);
        $this->assertSame('button', $row['approved_via']);
        $this->assertNull($row['sale_id']);
    }

    /**
     * Only the order apply() claimed is marked applied: one that was released, cancelled, never
     * claimed or already applied is left exactly as it is.
     */
    public function testMarkAppliedOnlyTouchesAClaimedOrder(): void
    {
        $item   = $this->makeItem('sin reclamar', '10.00');
        $orders = model(Sales_agent_order::class, false);

        $open = $this->makeOrder([[$item, '1', '10.00']]);
        $this->register->mark_applied($open, 'button', 77);
        $row = $orders->get_order($open);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $row['status']);
        $this->assertNull($row['sale_id']);
        $this->assertNull($row['applied_at']);

        $cancelled = $this->makeOrder([[$item, '1', '10.00']]);
        $orders->set_status($cancelled, Sales_agent_order::STATUS_CANCELLED);
        $this->register->mark_applied($cancelled, 'button', 77);
        $this->assertSame(Sales_agent_order::STATUS_CANCELLED, $this->orderStatus($cancelled));

        $applied = $this->makeOrder([[$item, '1', '10.00']]);
        $this->claim($applied);
        $this->register->mark_applied($applied, 'voice', 78);
        $this->register->mark_applied($applied, 'button', 79);
        $row = $orders->get_order($applied);
        $this->assertSame('voice', $row['approved_via'], 'The first marking stands.');
        $this->assertSame(78, (int) $row['sale_id']);
    }

    /**
     * Only an applied order without a sale gets one; nothing else is rewritten.
     */
    public function testLinkSaleOnlyLinksAnAppliedOrderWithoutASale(): void
    {
        $item   = $this->makeItem('enlazado', '10.00');
        $orders = model(Sales_agent_order::class, false);

        $waiting = $this->makeOrder([[$item, '1', '10.00']]);
        $this->claim($waiting);
        $this->register->mark_applied($waiting, 'button', null);
        $this->register->link_sale($waiting, 555);
        $this->assertSame(555, (int) $orders->get_order($waiting)['sale_id']);

        $this->register->link_sale($waiting, 556);
        $this->assertSame(555, (int) $orders->get_order($waiting)['sale_id'], 'Already linked: kept.');

        $open = $this->makeOrder([[$item, '1', '10.00']]);
        $this->register->link_sale($open, 557);
        $row = $orders->get_order($open);
        $this->assertNull($row['sale_id']);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $row['status']);

        $this->register->link_sale(999999999, 558);
    }

    /**
     * Claims the order as apply() does, for the tests of what comes after it.
     */
    private function claim(int $order): void
    {
        $this->assertTrue(model(Sales_agent_order::class, false)->claim_for_apply($order, self::HASH));
    }

    /**
     * Approves the order as the panel would: with the version of what it holds right now, unless the
     * overrides say otherwise.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array{ok: bool, error: string, warnings: list<string>, order: ?array}
     */
    private function approve(int $order, array $overrides = []): array
    {
        return $this->register->apply($this->saleLib, $order, $this->context($overrides + ['order_version' => $this->versionOf($order)]));
    }

    /**
     * The version the panel would show for the order now (Sales_agent_orders::state()).
     */
    private function versionOf(int $order): string
    {
        $row = model(Sales_agent_order::class, false)->get_order($order);

        return Sales_agent_orders::version_of(model(Sales_agent_order_line::class, false)->get_lines($order), $row['pending_questions'] ?? []);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{item_location: int, customer_id: int, discount: string, discount_type: int, dinner_table_id: ?int, mode: string, session_token_hash: string}
     */
    private function context(array $overrides = []): array
    {
        return array_merge([
            'item_location'      => self::LOCATION,
            'customer_id'        => NEW_ENTRY,
            'discount'           => '0',
            'discount_type'      => PERCENT,
            'dinner_table_id'    => null,
            'mode'               => 'sale',
            'session_token_hash' => self::HASH,
        ], $overrides);
    }

    /**
     * Something already in the account, so "untouched" means more than "empty". Returns the cart.
     */
    private function seedCart(): array
    {
        $item = $this->makeItem('ya en la cuenta', '5.00');
        $this->assertTrue((new Register_line_adder())->add($this->saleLib, $item, '2', self::LOCATION));

        return $this->saleLib->get_cart();
    }

    /**
     * @param array{ok: bool, error: string, warnings: list<string>, order: ?array} $result
     */
    private function assertRefused(string $error, array $result, array $cart, string $message = ''): void
    {
        $this->assertFalse($result['ok'], $message);
        $this->assertSame($error, $result['error'], $message);
        $this->assertSame([], $result['warnings'], $message);
        $this->assertSame($cart, $this->saleLib->get_cart(), trim($message . ' The cart is untouched.'));
    }

    /**
     * @return array<int, string> item_id => total quantity in the cart
     */
    private function quantities(): array
    {
        $quantities = [];

        foreach ($this->saleLib->get_cart() as $line) {
            $quantities[(int) $line['item_id']] = bcadd($quantities[(int) $line['item_id']] ?? '0', (string) $line['quantity'], 3);
        }

        return $quantities;
    }

    private function orderStatus(int $order): string
    {
        return (string) model(Sales_agent_order::class, false)->get_order($order)['status'];
    }

    /**
     * @param list<array{0: int, 1: string, 2: string}> $lines [item_id, quantity, unit_price_shown]
     */
    private function makeOrder(array $lines, ?int $table = null, string $hash = self::HASH): int
    {
        $order = model(Sales_agent_order::class, false)->create_open(1, $hash, $table);

        foreach ($lines as [$item, $quantity, $price]) {
            model(Sales_agent_order_line::class, false)->add_line($order, $item, $quantity, $price, 'dicho');
        }

        return $order;
    }

    private function deleteOrders(): void
    {
        $ids = array_column(
            $this->db->table('sales_agent_orders')->select('sales_agent_order_id')->whereIn('session_token_hash', [self::HASH, self::OTHER_HASH])->get()->getResultArray(),
            'sales_agent_order_id',
        );

        if ($ids !== []) {
            $this->db->table('sales_agent_order_lines')->whereIn('sales_agent_order_id', $ids)->delete();
            $this->db->table('sales_agent_orders')->whereIn('sales_agent_order_id', $ids)->delete();
        }
    }

    private function makeItem(string $name, string $price, string $quantity = '1000', int $type = ITEM, int $stock = HAS_STOCK): int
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
     * A kit priced by all its parts. Returns the representative item's id -- what an order holds.
     *
     * @param list<array{0: int, 1: string}> $components [item_id, quantity]
     */
    private function makeKit(string $name, string $price, array $components): int
    {
        $kitItem = $this->makeItem($name, $price, '0', ITEM_KIT, HAS_NO_STOCK);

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

        return $kitItem;
    }
}
