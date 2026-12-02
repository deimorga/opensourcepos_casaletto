<?php

namespace Tests\Controllers;

use App\Libraries\Sales_agent_gate;
use App\Libraries\Sales_agent_orders;
use App\Libraries\Sales_agent_register;
use App\Models\Appconfig;
use App\Models\Sale;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\OSPOS;
use RuntimeException;

/**
 * The sales agent's order into the REAL register (Sales::postAgentApply()): the money path.
 *
 * - On a real table the order is autosaved into the tab's OPENED sale and gets its sale_id; when that
 *   save fails, the cart and the tab are left as they were.
 * - On Delivery / Take Away the cart lives in the session: the order waits under
 *   Sales_agent_gate::SESSION_APPLIED_KEY, postComplete() links it to the sale, clear_all() drops the
 *   key.
 * - An F5 after approving does not load the order twice.
 * - A presale delivery and an employee without the permission are refused.
 * - THE GATES: with the agent switched off, without its tables, or throwing, the register renders and
 *   charges exactly as before.
 *
 * Built like OrderTicketsRegisterTest (getReq()/postReq() re-arm the session from the LIVE $_SESSION,
 * so each request finds the cart the previous one left), but on the shared database without a
 * refresh: app_config is saved whole and put back whole, and the items, sales, tables, shift, grant,
 * orders and presale made here are deleted in tearDown.
 *
 * @internal
 */
final class SalesAgentApplyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    private const TOKEN    = 'sales-agent-apply-test-session-token';
    private const PREFIX   = 'SAA-TEST ';
    private const PRESALE  = 933_501;
    private const ENV_NAME = 'SALES_AGENT_AI_DRIVER';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private int $itemA;
    private int $itemB;
    private int $shiftId;
    private int $maxSaleId;

    /**
     * @var array<string, string>
     */
    private array $configBefore = [];

    /**
     * @var list<array>
     */
    private array $grantsBefore = [];

    /**
     * @var list<int>
     */
    private array $items = [];

    /**
     * @var list<int>
     */
    private array $tables = [];

    /**
     * @var array{putenv: false|string, env: ?string, server: ?string}
     */
    private array $envBefore;

    protected function setUp(): void
    {
        parent::setUp();

        // See SalesControllerTest::setUp(): a stale table list makes Config\OSPOS fall back to
        // defaults that crash Email_lib's constructor.
        $this->db->resetDataCache();

        foreach ($this->db->table('app_config')->get()->getResultArray() as $row) {
            $this->configBefore[$row['key']] = (string) $row['value'];
        }

        $this->grantsBefore = $this->db->table('grants')->where('person_id', 1)->where('permission_id', 'sales_agent')->get()->getResultArray();
        $this->db->table('grants')->where('person_id', 1)->where('permission_id', 'sales_agent')->delete();
        $this->db->table('grants')->insert(['permission_id' => 'sales_agent', 'person_id' => 1, 'menu_group' => '--']);

        $this->envBefore = [
            'putenv' => getenv(self::ENV_NAME),
            'env'    => $_ENV[self::ENV_NAME] ?? null,
            'server' => $_SERVER[self::ENV_NAME] ?? null,
        ];
        putenv(self::ENV_NAME . '=fake');
        $_ENV[self::ENV_NAME]    = 'fake';
        $_SERVER[self::ENV_NAME] = 'fake';

        $this->setConfig(['dinner_table_enable' => '1', 'sales_agent_enable' => '1']);

        $this->deleteOrders();
        $this->maxSaleId = (int) ($this->db->query('SELECT COALESCE(MAX(sale_id), 0) AS max_id FROM ' . $this->db->prefixTable('sales'))->getRow()->max_id);

        $this->items  = [];
        $this->tables = [];
        $this->itemA  = $this->createItem('A', '10.00');
        $this->itemB  = $this->createItem('B', '7.00');

        $this->shiftId = $this->openShift();

        $this->loginAsCashier();
    }

    protected function tearDown(): void
    {
        $this->deleteOrders();
        $this->deleteSalesMadeHere();

        $this->db->table('presales')->where('presale_id', self::PRESALE)->delete();
        $this->db->table('cash_up')->where('cashup_id', $this->shiftId ?? 0)->delete();

        if ($this->items !== []) {
            $this->db->table('inventory')->whereIn('trans_items', $this->items)->delete();
            $this->db->table('item_quantities')->whereIn('item_id', $this->items)->delete();
            $this->db->table('items')->whereIn('item_id', $this->items)->delete();
        }

        if ($this->tables !== []) {
            $this->db->table('dinner_tables')->whereIn('dinner_table_id', $this->tables)->delete();
        }

        $this->db->table('grants')->where('person_id', 1)->where('permission_id', 'sales_agent')->delete();

        foreach ($this->grantsBefore as $grant) {
            $this->db->table('grants')->insert($grant);
        }

        foreach ($this->configBefore as $key => $value) {
            $this->db->table('app_config')->replace(['key' => $key, 'value' => $value]);
        }

        $extra = array_diff(array_column($this->db->table('app_config')->get()->getResultArray(), 'key'), array_keys($this->configBefore));

        if ($extra !== []) {
            $this->db->table('app_config')->whereIn('key', $extra)->delete();
        }

        $this->db->resetDataCache();
        config(OSPOS::class)->update_settings();

        putenv($this->envBefore['putenv'] === false ? self::ENV_NAME : self::ENV_NAME . '=' . $this->envBefore['putenv']);

        if ($this->envBefore['env'] === null) {
            unset($_ENV[self::ENV_NAME]);
        } else {
            $_ENV[self::ENV_NAME] = $this->envBefore['env'];
        }

        if ($this->envBefore['server'] === null) {
            unset($_SERVER[self::ENV_NAME]);
        } else {
            $_SERVER[self::ENV_NAME] = $this->envBefore['server'];
        }

        Factories::reset('libraries');
        Factories::reset('models');

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // A real table
    // ---------------------------------------------------------------------------------------------

    /**
     * Approved on a real table: the lines are in the tab's OPENED sale, and the order knows it.
     */
    public function testOnARealTableTheOrderIsSavedIntoTheOpenedSale(): void
    {
        $table = $this->createTable();
        $this->openTab($table);
        $order = $this->makeOrder($table, [[$this->itemA, '2', '10.00']]);

        $this->apply($order, 'voice')->assertSee(esc(lang('Sales_agent.apply_done')));

        $sale = model(Sale::class)->get_open_sale_by_table($table);
        $this->assertNotNull($sale, 'The tab was saved.');
        $this->assertSame([self::PREFIX . 'A' => '2.000'], $this->saleItems($sale));

        $row = $this->order($order);
        $this->assertSame(Sales_agent_order::STATUS_APPLIED, $row['status']);
        $this->assertSame($sale, (int) $row['sale_id']);
        $this->assertSame('voice', $row['approved_via']);
        $this->assertNotNull($row['applied_at']);
        $this->assertArrayNotHasKey(Sales_agent_gate::SESSION_APPLIED_KEY, $_SESSION, 'A real table needs no session key.');

        $view = $this->agentViewData();
        $this->assertSame('ready', $view['status']);
        $this->assertTrue($view['usable']);
        $this->assertSame((new Sales_agent_gate())->has_voice(), $view['voice']);
        $this->assertNull($view['state'], 'Nothing left open to show.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $view['apply_token']);
    }

    /**
     * The register does no Post/Redirect/Get: an F5 after approving resends the same form. It loads
     * nothing the second time and says so. A form with no token at all loads nothing either.
     */
    public function testAResubmittedFormDoesNotLoadTheOrderTwice(): void
    {
        $table = $this->createTable();
        $this->openTab($table);
        $order = $this->makeOrder($table, [[$this->itemA, '2', '10.00']]);
        $token = $this->freshToken();

        $this->apply($order, 'button', $token)->assertSee(esc(lang('Sales_agent.apply_done')));
        $this->apply($order, 'button', $token)->assertSee(esc(lang('Sales_agent.apply_already_applied')));

        $sale = model(Sale::class)->get_open_sale_by_table($table);
        $this->assertSame([self::PREFIX . 'A' => '2.000'], $this->saleItems($sale), 'Loaded once.');
        $this->assertSame([$this->itemA => '2'], $this->cartQuantities());

        $other = $this->makeOrder($table, [[$this->itemB, '1', '7.00']]);
        $this->postReq('sales/agentApply', ['order_id' => (string) $other, 'approved_via' => 'button'])
            ->assertSee(esc(lang('Sales_agent.apply_stale_form')));
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($other)['status']);
        $this->assertSame([$this->itemA => '2'], $this->cartQuantities());
    }

    /**
     * The tab could not be saved: neither the cart on screen nor the sale in the database got the
     * order, and the order is still open to approve again.
     */
    public function testWhenTheTabCannotBeSavedTheCartAndTheTabAreLeftAsTheyWere(): void
    {
        $table = $this->createTable();
        $this->openTab($table);
        $this->postReq('sales/add', ['item' => 'ID ' . $this->itemB]);
        $sale = model(Sale::class)->get_open_sale_by_table($table);
        $this->assertNotNull($sale);

        $order = $this->makeOrder($table, [[$this->itemA, '1', '10.00']]);

        $failing = new class () extends Sale {
            public static bool $fail = false;

            public function save_value(int $sale_id, string &$sale_status, array &$items, int $customer_id, int $employee_id, string $comment, ?string $invoice_number, ?string $work_order_number, ?string $quote_number, int $sale_type, ?array $payments, ?int $dinner_table_id, ?array &$sales_taxes): int
            {
                if (self::$fail) {
                    return NEW_ENTRY;
                }

                return parent::save_value($sale_id, $sale_status, $items, $customer_id, $employee_id, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table_id, $sales_taxes);
            }
        };
        Factories::injectMock('models', Sale::class, $failing);
        $failing::$fail = true;

        try {
            $this->apply($order)->assertSee(esc(lang('Sales_agent.apply_save_failed')));
        } finally {
            $failing::$fail = false;
        }

        $this->assertSame([$this->itemB => '1'], $this->cartQuantities(), 'The cart is as it was.');
        $this->assertSame([self::PREFIX . 'B' => '1.000'], $this->saleItems($sale), 'The tab is as it was.');
        $row = $this->order($order);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $row['status']);
        $this->assertNull($row['sale_id']);
    }

    // ---------------------------------------------------------------------------------------------
    // Delivery / Take Away: the cart lives in the session
    // ---------------------------------------------------------------------------------------------

    /**
     * On Delivery the sale does not exist yet: the order waits in the session, and completing the
     * sale links it.
     */
    public function testOnDeliveryTheOrderWaitsForItsSaleAndCompletingLinksIt(): void
    {
        $order = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);

        $this->apply($order)->assertSee(esc(lang('Sales_agent.apply_done')));

        $this->assertSame([$order], $_SESSION[Sales_agent_gate::SESSION_APPLIED_KEY] ?? null);
        $row = $this->order($order);
        $this->assertSame(Sales_agent_order::STATUS_APPLIED, $row['status']);
        $this->assertNull($row['sale_id']);

        $sale = $this->completeSale();

        $this->assertSame($sale, (int) $this->order($order)['sale_id']);
        $this->assertArrayNotHasKey(Sales_agent_gate::SESSION_APPLIED_KEY, $_SESSION);
    }

    /**
     * The order went into the account but recording `applied` failed (mark_applied() swallows its
     * error): the order stays claimed, the panel does not offer it, and approving it again with a
     * fresh form loads nothing.
     */
    public function testWhenRecordingTheApprovalFailsTheOrderIsNeverLoadedTwice(): void
    {
        Factories::injectMock('libraries', Sales_agent_register::class, new class () extends Sales_agent_register {
            public function mark_applied(int $order_id, string $approved_via, ?int $sale_id): void
            {
                // As if the UPDATE had failed and been logged.
            }
        });

        $order = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);

        $this->apply($order)->assertSee(esc(lang('Sales_agent.apply_done')));
        $this->assertSame(Sales_agent_order::STATUS_APPLYING, $this->order($order)['status']);
        $this->assertNull(model(Sales_agent_order::class, false)->get_open(hash('sha256', self::TOKEN)), 'Not offered again.');

        $this->apply($order)->assertSee(esc(lang('Sales_agent.apply_not_open')));
        $this->assertSame([$this->itemA => '1'], $this->cartQuantities(), 'Loaded once.');
    }

    /**
     * The panel showed one line; another arrived after it was drawn (a slow model answer). The
     * approval of what was shown loads nothing, says so, and leaves the order open to look at again.
     */
    public function testAnOrderThatChangedAfterThePanelWasDrawnIsNotLoaded(): void
    {
        $order   = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);
        $version = $this->versionOf($order);
        model(Sales_agent_order_line::class, false)->add_line($order, $this->itemB, '1.000', '7.00', 'tarde');

        $this->apply($order, 'button', null, $version)->assertSee(esc(lang('Sales_agent.apply_changed')));

        $this->assertSame([], $this->cartQuantities());
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($order)['status']);
        $this->assertArrayNotHasKey(Sales_agent_gate::SESSION_APPLIED_KEY, $_SESSION);
    }

    /**
     * Any other way out of the cart (here, cancelling it) forgets the orders waiting for a sale.
     */
    public function testCancellingTheCartForgetsTheOrdersWaitingForASale(): void
    {
        $order = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);
        $this->apply($order);
        $this->assertArrayHasKey(Sales_agent_gate::SESSION_APPLIED_KEY, $_SESSION);

        $this->postReq('sales/cancel', []);

        $this->assertArrayNotHasKey(Sales_agent_gate::SESSION_APPLIED_KEY, $_SESSION);
        $this->assertNull($this->order($order)['sale_id']);
    }

    // ---------------------------------------------------------------------------------------------
    // Refused
    // ---------------------------------------------------------------------------------------------

    public function testDuringAPresaleDeliveryTheOrderIsNotLoaded(): void
    {
        $this->db->table('presales')->insert([
            'presale_id'       => self::PRESALE,
            'campaign_id'      => self::PRESALE,
            'customer_id'      => self::PRESALE,
            'employee_id'      => 1,
            'location_id'      => 1,
            'created_at'       => '2001-03-01 10:00:00',
            'delivery_date_id' => self::PRESALE,
            'delivery_date'    => '2001-03-10',
            'status'           => 'delivered',
            'total'            => '10.00',
            'sale_id'          => null,
            'delivered_at'     => '2001-03-10 12:00:00',
            'delivered_by'     => 1,
        ]);
        $order                        = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);
        $_SESSION['sales_presale_id'] = self::PRESALE;

        $this->apply($order)->assertSee(esc(lang('Presale_register.locked')));

        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($order)['status']);
        $this->assertSame([], $this->cartQuantities());
    }

    public function testAnEmployeeWithoutThePermissionIsRefused(): void
    {
        $this->db->table('grants')->where('person_id', 1)->where('permission_id', 'sales_agent')->delete();
        $order = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);

        $this->apply($order)->assertSee(esc(lang('Sales_agent.gate_no_permission')));

        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($order)['status']);
        $this->assertSame([], $this->cartQuantities());
        $this->assertSame('no_permission', $this->agentViewData()['status']);
    }

    /**
     * A refusal of the register library reaches the screen with its own words, and loads nothing.
     */
    public function testARefusalOfTheRegisterIsShown(): void
    {
        $table = $this->createTable();
        $order = $this->makeOrder($table, [[$this->itemA, '1', '10.00']]);

        $this->apply($order)->assertSee(esc(lang('Sales_agent.apply_wrong_account')));

        $this->assertSame([], $this->cartQuantities());
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($order)['status']);
    }

    // ---------------------------------------------------------------------------------------------
    // The gates: the register works exactly as before
    // ---------------------------------------------------------------------------------------------

    public function testWithTheSwitchOffTheRegisterSellsAsBefore(): void
    {
        $this->setConfig(['sales_agent_enable' => '0']);

        $this->getReq('sales')->assertStatus(200);
        $this->assertSame(['status' => 'disabled', 'usable' => false, 'voice' => false, 'state' => null, 'apply_token' => ''], $this->agentViewData());

        $this->assertRegisterSells();

        $order = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);
        $this->apply($order)->assertSee(esc(lang('Sales_agent.gate_disabled')));
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($order)['status']);
    }

    public function testWithoutTheTablesTheRegisterSellsAsBefore(): void
    {
        Factories::injectMock('libraries', Sales_agent_gate::class, new class () extends Sales_agent_gate {
            protected function tables_present(): bool
            {
                return false;
            }
        });

        $this->getReq('sales')->assertStatus(200);
        $this->assertSame('no_tables', $this->agentViewData()['status']);

        $this->assertRegisterSells();
    }

    /**
     * The agent's pieces throwing -- the gate on every call, the register library when a sale is
     * linked -- cost the panel, never the sale.
     */
    public function testWhenTheAgentThrowsTheRegisterSellsAsBefore(): void
    {
        Factories::injectMock('libraries', Sales_agent_gate::class, new class () extends Sales_agent_gate {
            public function status(int $person_id): string
            {
                throw new RuntimeException('the gate fails');
            }

            public function session_token_hash(): string
            {
                throw new RuntimeException('the gate fails');
            }
        });
        Factories::injectMock('libraries', Sales_agent_register::class, new class () extends Sales_agent_register {
            public function link_sale(int $order_id, int $sale_id): void
            {
                throw new RuntimeException('the register fails');
            }
        });

        $this->getReq('sales')->assertStatus(200);
        $this->assertSame('disabled', $this->agentViewData()['status']);

        $order = $this->makeOrder(1, [[$this->itemA, '1', '10.00']]);
        $this->apply($order)->assertSee(esc(lang('Sales_agent.gate_disabled')));
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $this->order($order)['status']);

        // An order id waiting for its sale, whose link throws: the sale still completes.
        $_SESSION[Sales_agent_gate::SESSION_APPLIED_KEY] = [$order];
        $this->assertRegisterSells();
        $this->assertArrayNotHasKey(Sales_agent_gate::SESSION_APPLIED_KEY, $_SESSION);
    }

    /**
     * The cashier types a product, takes cash and completes: a completed sale with that product.
     */
    private function assertRegisterSells(): void
    {
        $this->postReq('sales/add', ['item' => 'ID ' . $this->itemB])->assertStatus(200);
        $sale = $this->completeSale();

        $this->assertSame(COMPLETED, (int) $this->db->table('sales')->where('sale_id', $sale)->get()->getRow()->sale_status);
        $this->assertSame([self::PREFIX . 'B' => '1.000'], $this->saleItems($sale));
    }

    /**
     * Pays in cash and completes. Returns the id of the sale completed.
     */
    private function completeSale(): int
    {
        $this->postReq('sales/addPayment', ['payment_type' => 'Cash', 'amount_tendered' => '100.00']);
        $this->postReq('sales/complete', [])->assertStatus(200);

        $row = $this->db->table('sales')->where('sale_id >', $this->maxSaleId)->where('sale_status', COMPLETED)
            ->orderBy('sale_id', 'DESC')->limit(1)->get()->getRow();
        $this->assertNotNull($row, 'A sale was completed.');

        return (int) $row->sale_id;
    }

    /**
     * Posts the approval as the panel does, with the version of the order as it is now unless one is
     * given.
     */
    private function apply(int $order, string $approvedVia = 'button', ?string $token = null, ?string $version = null): TestResponse
    {
        return $this->postReq('sales/agentApply', [
            'order_id'      => (string) $order,
            'order_version' => $version ?? $this->versionOf($order),
            'approved_via'  => $approvedVia,
            'request_token' => $token ?? $this->freshToken(),
        ]);
    }

    private function versionOf(int $order): string
    {
        $row = model(Sales_agent_order::class, false)->get_order($order);

        return Sales_agent_orders::version_of(model(Sales_agent_order_line::class, false)->get_lines($order), $row['pending_questions'] ?? []);
    }

    private function freshToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * What the last _reload() handed the view under `sales_agent` (the renderer keeps view data).
     *
     * @return array<string, mixed>
     */
    private function agentViewData(): array
    {
        $data = service('renderer')->getData();
        $this->assertArrayHasKey('sales_agent', $data, 'The register handed the view the agent data.');

        return $data['sales_agent'];
    }

    /**
     * @param list<array{0: int, 1: string, 2: string}> $lines [item_id, quantity, unit_price_shown]
     */
    private function makeOrder(?int $table, array $lines): int
    {
        $order = model(Sales_agent_order::class, false)->create_open(1, hash('sha256', self::TOKEN), $table);

        foreach ($lines as [$item, $quantity, $price]) {
            model(Sales_agent_order_line::class, false)->add_line($order, $item, $quantity, $price, 'dicho');
        }

        return $order;
    }

    private function order(int $order): array
    {
        return model(Sales_agent_order::class, false)->get_order($order);
    }

    private function deleteOrders(): void
    {
        $ids = array_column(
            $this->db->table('sales_agent_orders')->select('sales_agent_order_id')->where('session_token_hash', hash('sha256', self::TOKEN))->get()->getResultArray(),
            'sales_agent_order_id',
        );

        if ($ids !== []) {
            $this->db->table('sales_agent_order_lines')->whereIn('sales_agent_order_id', $ids)->delete();
            $this->db->table('sales_agent_orders')->whereIn('sales_agent_order_id', $ids)->delete();
        }
    }

    /**
     * Every sale made by this test and whatever hangs from it, in every table with a sale_id.
     * Foreign keys are off for the sweep only, so the order of the tables does not matter.
     */
    private function deleteSalesMadeHere(): void
    {
        $tables = $this->db->query(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sale_id'",
        )->getResultArray();

        $this->db->query('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach (array_column($tables, 'TABLE_NAME') as $table) {
                if ($table === $this->db->prefixTable('sales_agent_orders')) {
                    continue;
                }

                $this->db->query('DELETE FROM `' . $table . '` WHERE sale_id > ?', [$this->maxSaleId]);
            }
        } finally {
            $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return array<string, string> item name => quantity as stored
     */
    private function saleItems(int $sale): array
    {
        $rows = $this->db->table('sales_items')
            ->select('items.name, sales_items.quantity_purchased')
            ->join('items', 'items.item_id = sales_items.item_id')
            ->where('sales_items.sale_id', $sale)
            ->get()->getResultArray();

        $items = [];

        foreach ($rows as $row) {
            $items[$row['name']] = (string) $row['quantity_purchased'];
        }

        ksort($items);

        return $items;
    }

    /**
     * The register's cart in the live session: item_id => quantity, without trailing zeros.
     *
     * @return array<int, string>
     */
    private function cartQuantities(): array
    {
        $quantities = [];

        foreach ($_SESSION['sales_cart'] ?? [] as $line) {
            $quantity                           = (string) $line['quantity'];
            $quantities[(int) $line['item_id']] = str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
        }

        return $quantities;
    }

    /**
     * @param array<string, string> $settings
     */
    private function setConfig(array $settings): void
    {
        // One key per call: Appconfig::save() writes only the first key of what it is given.
        foreach ($settings as $key => $value) {
            model(Appconfig::class)->save([$key => $value]);
        }

        config(OSPOS::class)->update_settings();
    }

    private function createTable(): int
    {
        $this->db->table('dinner_tables')->insert(['name' => self::PREFIX . count($this->tables), 'status' => 0, 'deleted' => 0]);
        $table          = (int) $this->db->insertID();
        $this->tables[] = $table;

        return $table;
    }

    /**
     * The cashier taps the tab, exactly as register.php's .open_tab_button does.
     */
    private function openTab(int $table): void
    {
        $this->postReq('sales/changeMode', ['mode' => 'sale', 'dinner_table' => (string) $table]);
    }

    /**
     * An open cash-up: since 2026-11-20 the register charges nothing without one (Sales::postComplete()).
     */
    private function openShift(): int
    {
        $this->db->table('cash_up')->insert([
            'status'               => 'open',
            'open_date'            => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'close_date'           => null,
            'open_amount_cash'     => '0.00',
            'transfer_amount_cash' => '0.00',
            'note'                 => 0,
            'closed_amount_cash'   => '0.00',
            'closed_amount_card'   => '0.00',
            'closed_amount_check'  => '0.00',
            'closed_amount_due'    => '0.00',
            'closed_amount_total'  => '0.00',
            'description'          => 'sales agent apply test fixture',
            'open_employee_id'     => 1,
            'close_employee_id'    => 1,
            'deleted'              => 0,
        ]);

        return (int) $this->db->insertID();
    }

    private function createItem(string $name, string $price): int
    {
        $this->db->table('items')->insert([
            'name'                  => self::PREFIX . $name,
            'category'              => 'Test',
            'item_number'           => null,
            'description'           => 'Fixture item for SalesAgentApplyTest',
            'cost_price'            => '1.00',
            'unit_price'            => $price,
            'reorder_level'         => '0',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => ITEM,
            'stock_type'            => HAS_STOCK,
        ]);
        $id            = (int) $this->db->insertID();
        $this->items[] = $id;

        $this->db->table('item_quantities')->insert(['item_id' => $id, 'location_id' => 1, 'quantity' => '1000']);

        return $id;
    }

    private function loginAsCashier(): void
    {
        // Seeded directly: on the very first request of the process the $_SESSION superglobal is
        // empty, and getReq() re-arms from it. See SalesControllerTest::loginAsAdmin(). The agent's
        // session token is seeded too, so the orders made here are this session's.
        $_SESSION = ['person_id' => 1, 'menu_group' => 'home', Sales_agent_gate::SESSION_TOKEN_KEY => self::TOKEN];
        $this->withSession($_SESSION);

        $this->getReq('sales');
    }

    /**
     * Re-arms the session from the LIVE $_SESSION the previous request left, so the cart carries over.
     */
    private function getReq(string $path): TestResponse
    {
        $this->withSession($_SESSION);

        return $this->get($path);
    }

    /**
     * @param array<string, string> $params
     */
    private function postReq(string $path, array $params): TestResponse
    {
        $this->withSession($_SESSION);

        return $this->post($path, $params);
    }
}
