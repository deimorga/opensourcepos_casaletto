<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\Migration_AddSalesAgent;
use App\Database\Migrations\Migration_AddSalesAgentConfigKeys;
use App\Database\Migrations\Migration_AddSalesAgentMessageEmployee;
use App\Database\Migrations\Migration_AddSalesAgentPermission;
use App\Database\Migrations\Migration_AddSalesAgentRetentionKey;
use App\Models\Sales_agent_message;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use ReflectionProperty;

/**
 * What the sales agent migrations may and may not do to a database that is already selling.
 *
 * The agent ships off and granted to nobody: a business notices nothing until its administrator
 * turns the switch on AND gives an employee the permission. These tests are that promise written down.
 *
 * Nothing here drops a table: the test database is shared between files.
 *
 * @internal
 */
final class SalesAgentMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    /**
     * The whole app_config table, saved and put back: it is shared between test files, and a key left
     * changed breaks another file far from the cause.
     *
     * @var array<string, string>
     */
    private array $configBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        Database::connect()->resetDataCache();

        $this->configBefore = [];

        foreach (Database::connect()->table('app_config')->get()->getResultArray() as $row) {
            $this->configBefore[$row['key']] = (string) $row['value'];
        }
    }

    protected function tearDown(): void
    {
        $db = Database::connect();

        foreach ($this->configBefore as $key => $value) {
            $db->table('app_config')->replace(['key' => $key, 'value' => $value]);
        }

        $extra = array_diff(array_column($db->table('app_config')->get()->getResultArray(), 'key'), array_keys($this->configBefore));

        if ($extra !== []) {
            $db->table('app_config')->whereIn('key', $extra)->delete();
        }

        $db->resetDataCache();
        config(OSPOS::class)->update_settings();

        parent::tearDown();
    }

    public function testTheThreeTablesExist(): void
    {
        foreach ([Migration_AddSalesAgent::TABLE_ORDERS, Migration_AddSalesAgent::TABLE_LINES, Migration_AddSalesAgent::TABLE_MESSAGES] as $table) {
            $this->assertTrue(Database::connect()->tableExists($table), "{$table} is missing.");
        }
    }

    /**
     * CodeIgniter drops a field missing from $allowedFields without raising anything. Each model's list
     * is checked against the constant and against the live table.
     */
    public function testTheWritableColumnsMatchEveryTableAndModel(): void
    {
        $this->assertWritable('sales_agent_orders', 'sales_agent_order_id', Migration_AddSalesAgent::WRITABLE_COLUMNS_ORDERS, Sales_agent_order::class);
        $this->assertWritable('sales_agent_order_lines', 'sales_agent_order_line_id', Migration_AddSalesAgent::WRITABLE_COLUMNS_LINES, Sales_agent_order_line::class);
        $this->assertWritable(
            'sales_agent_messages',
            'sales_agent_message_id',
            array_merge(Migration_AddSalesAgent::WRITABLE_COLUMNS_MESSAGES, Migration_AddSalesAgentMessageEmployee::WRITABLE_COLUMNS_ADDED),
            Sales_agent_message::class,
        );
    }

    /**
     * The per-minute limit counts one employee's rows of the last minute: the index serves it.
     */
    public function testEachMessageSaysWhoSentIt(): void
    {
        $field = $this->fieldOf('sales_agent_messages', 'employee_id');

        $this->assertFalse($field->nullable);
        $this->assertSame('0', (string) $field->default);
        $this->assertSame(['employee_id', 'created_at'], $this->indexOf('sales_agent_messages', 'idx_employee_created')->fields);
    }

    /**
     * down() and up() again leave the table as it was, and running up() twice changes nothing.
     */
    public function testTheEmployeeMigrationGoesDownAndUpAgain(): void
    {
        $db = Database::connect();

        $this->runQuietly(new Migration_AddSalesAgentMessageEmployee(), 'down');
        $db->resetDataCache();
        $this->assertFalse($db->fieldExists('employee_id', 'sales_agent_messages'));

        $this->runQuietly(new Migration_AddSalesAgentMessageEmployee());
        $this->runQuietly(new Migration_AddSalesAgentMessageEmployee());
        $db->resetDataCache();

        $this->assertTrue($db->fieldExists('employee_id', 'sales_agent_messages'));
        $this->assertSame(['employee_id', 'created_at'], $this->indexOf('sales_agent_messages', 'idx_employee_created')->fields);
    }

    public function testTheOrderIsFoundByItsSessionTokenAndStatus(): void
    {
        $index = $this->indexOf('sales_agent_orders', 'idx_token_status');

        $this->assertSame(['session_token_hash', 'status'], $index->fields);
        $this->assertSame(['sale_id'], $this->indexOf('sales_agent_orders', 'idx_sale_id')->fields);
        $this->assertSame(['sales_agent_order_id'], $this->indexOf('sales_agent_order_lines', 'idx_order')->fields);
        $this->assertSame(['sales_agent_order_id'], $this->indexOf('sales_agent_messages', 'idx_order')->fields);
        $this->assertSame(['created_at'], $this->indexOf('sales_agent_messages', 'idx_created_at')->fields);
    }

    public function testNullableColumnsAndDefaults(): void
    {
        $this->assertTrue($this->fieldOf('sales_agent_orders', 'dinner_table_id')->nullable);
        $this->assertTrue($this->fieldOf('sales_agent_orders', 'sale_id')->nullable);
        $this->assertTrue($this->fieldOf('sales_agent_orders', 'applied_at')->nullable);
        $this->assertFalse($this->fieldOf('sales_agent_orders', 'status')->nullable);
        $this->assertSame('1', (string) $this->fieldOf('sales_agent_orders', 'next_question_id')->default);
        $this->assertTrue($this->fieldOf('sales_agent_messages', 'model_output')->nullable);
        $this->assertTrue($this->fieldOf('sales_agent_messages', 'error')->nullable);
    }

    /**
     * Three decimals for the quantity (a product sold by weight), two for the price.
     */
    public function testQuantityAndPriceHoldTheirDecimals(): void
    {
        $this->assertSame('decimal(15,3)', $this->columnType('sales_agent_order_lines', 'quantity'));
        $this->assertSame('decimal(15,2)', $this->columnType('sales_agent_order_lines', 'unit_price_shown'));
        $this->assertSame('char(64)', $this->columnType('sales_agent_orders', 'session_token_hash'));
    }

    // ---------------------------------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------------------------------

    public function testTheAgentShipsOffWithItsLimits(): void
    {
        $this->assertSame('0', $this->setting('sales_agent_enable'));
        $this->assertSame('300', $this->setting('sales_agent_daily_limit'));
        $this->assertSame('20', $this->setting('sales_agent_quantity_alert'));
    }

    public function testRunningTheConfigMigrationAgainDoesNotOverwriteAConfiguredValue(): void
    {
        Database::connect()->table('app_config')->replace(['key' => 'sales_agent_enable', 'value' => '1']);
        Database::connect()->table('app_config')->replace(['key' => 'sales_agent_daily_limit', 'value' => '50']);

        $this->runQuietly(new Migration_AddSalesAgentConfigKeys());

        $this->assertSame('1', $this->setting('sales_agent_enable'));
        $this->assertSame('50', $this->setting('sales_agent_daily_limit'));
    }

    public function testTheConfigMigrationSeedsAMissingKey(): void
    {
        Database::connect()->table('app_config')->where('key', 'sales_agent_quantity_alert')->delete();

        $this->runQuietly(new Migration_AddSalesAgentConfigKeys());

        $this->assertSame('20', $this->setting('sales_agent_quantity_alert'));
    }

    /**
     * down() removes only the untouched defaults: a value somebody changed is data. Run on the shared
     * database and put back by tearDown().
     */
    public function testTheConfigMigrationDownKeepsAChangedValue(): void
    {
        Database::connect()->table('app_config')->replace(['key' => 'sales_agent_enable', 'value' => '1']);

        $this->runQuietly(new Migration_AddSalesAgentConfigKeys(), 'down');

        $this->assertSame('1', $this->setting('sales_agent_enable'), 'A switch somebody turned on is not schema.');
        $this->assertNull($this->setting('sales_agent_daily_limit'), 'An untouched default goes away.');
    }

    /**
     * The message log is kept 90 days unless the business says otherwise (Ley 1581).
     */
    public function testTheRetentionIsSeededAt90Days(): void
    {
        $this->assertSame('90', $this->setting('sales_agent_retention_days'));
    }

    public function testTheRetentionMigrationNeverOverwritesAndGoesDownCleanly(): void
    {
        $db = Database::connect();

        $db->table('app_config')->replace(['key' => 'sales_agent_retention_days', 'value' => '30']);
        $this->runQuietly(new Migration_AddSalesAgentRetentionKey());
        $this->assertSame('30', $this->setting('sales_agent_retention_days'), 'A configured value is data.');

        $this->runQuietly(new Migration_AddSalesAgentRetentionKey(), 'down');
        $this->assertSame('30', $this->setting('sales_agent_retention_days'), 'down() keeps a changed value.');

        $db->table('app_config')->where('key', 'sales_agent_retention_days')->delete();
        $this->runQuietly(new Migration_AddSalesAgentRetentionKey());
        $this->assertSame('90', $this->setting('sales_agent_retention_days'), 'A missing key is seeded.');

        $this->runQuietly(new Migration_AddSalesAgentRetentionKey(), 'down');
        $this->assertNull($this->setting('sales_agent_retention_days'), 'An untouched default goes away.');
    }

    // ---------------------------------------------------------------------------------------------
    // Permission
    // ---------------------------------------------------------------------------------------------

    public function testThePermissionLivesUnderSalesAndIsGrantedToNobody(): void
    {
        $db  = Database::connect();
        $row = $db->table('permissions')->where('permission_id', 'sales_agent')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertSame('sales', $row['module_id']);
        $this->assertSame(0, $db->table('grants')->where('permission_id', 'sales_agent')->countAllResults(), 'Granted by hand, never by a migration.');
    }

    public function testNoNewModuleWasCreated(): void
    {
        $this->assertSame(0, Database::connect()->table('modules')->where('module_id', 'sales_agent')->countAllResults());
    }

    public function testRunningEveryMigrationAgainChangesNothing(): void
    {
        $db = Database::connect();

        $before = [
            'modules'     => $db->table('modules')->countAllResults(),
            'permissions' => $db->table('permissions')->countAllResults(),
            'grants'      => $db->table('grants')->countAllResults(),
            'app_config'  => $db->table('app_config')->countAllResults(),
        ];

        $this->runQuietly(new Migration_AddSalesAgent());
        $this->runQuietly(new Migration_AddSalesAgentConfigKeys());
        $this->runQuietly(new Migration_AddSalesAgentPermission());
        $this->runQuietly(new Migration_AddSalesAgentMessageEmployee());
        $this->runQuietly(new Migration_AddSalesAgentRetentionKey());

        foreach ($before as $table => $count) {
            $this->assertSame($count, $db->table($table)->countAllResults(), "Re-running the migrations changed {$table}.");
        }
    }

    public function testTheLabelResolvesInEveryMaintainedLanguage(): void
    {
        foreach (['en', 'es-MX', 'es-ES'] as $locale) {
            $file = require APPPATH . "Language/{$locale}/Sales.php";

            $this->assertArrayHasKey('agent', $file, "Sales.agent is missing in {$locale}.");
            $this->assertNotSame('', $file['agent']);
        }
    }

    public function testTheLanguageBlockCarriesTheSameKeysInTheThreeLocales(): void
    {
        $en = array_keys(require APPPATH . 'Language/en/Sales_agent.php');
        $mx = array_keys(require APPPATH . 'Language/es-MX/Sales_agent.php');
        $es = array_keys(require APPPATH . 'Language/es-ES/Sales_agent.php');

        sort($en);
        sort($mx);
        sort($es);

        $this->assertSame($en, $mx);
        $this->assertSame($en, $es);
    }

    /**
     * @param list<string> $expected
     */
    private function assertWritable(string $table, string $primaryKey, array $expected, string $model): void
    {
        $columns = array_values(array_diff(Database::connect()->getFieldNames($table), [$primaryKey]));

        sort($expected);
        sort($columns);
        $this->assertSame($expected, $columns, "WRITABLE_COLUMNS and {$table} disagree.");

        $allowed = (new ReflectionProperty($model, 'allowedFields'))->getValue(model($model, false));
        sort($allowed);
        $this->assertSame($expected, $allowed, "{$model}::\$allowedFields and the migration disagree.");
    }

    private function runQuietly(object $migration, string $direction = 'up'): void
    {
        ob_start();

        try {
            $migration->{$direction}();
        } finally {
            ob_end_clean();
        }
    }

    private function setting(string $key): ?string
    {
        $row = Database::connect()->table('app_config')->where('key', $key)->get()->getRowArray();

        return $row === null ? null : (string) $row['value'];
    }

    private function columnType(string $table, string $column): string
    {
        $db  = Database::connect();
        $row = $db->query('SHOW COLUMNS FROM ' . $db->prefixTable($table) . " LIKE '{$column}'")->getRowArray();

        return strtolower((string) $row['Type']);
    }

    private function fieldOf(string $table, string $column): object
    {
        foreach (Database::connect()->getFieldData($table) as $candidate) {
            if ($candidate->name === $column) {
                return $candidate;
            }
        }

        $this->fail("{$table}.{$column} does not exist.");
    }

    private function indexOf(string $table, string $name): object
    {
        foreach (Database::connect()->getIndexData($table) as $candidate) {
            if ($candidate->name === $name) {
                return $candidate;
            }
        }

        $this->fail("{$table} has no index {$name}.");
    }
}
