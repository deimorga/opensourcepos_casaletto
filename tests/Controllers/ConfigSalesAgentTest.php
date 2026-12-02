<?php

declare(strict_types=1);

namespace Tests\Controllers;

use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The sales agent tab of the configuration screen: what the save accepts, what it refuses, who can
 * reach it, and the tab itself.
 *
 * SHARED STATE: the test database is shared between files, and this one writes app_config through the
 * endpoint. The table is saved whole in setUp() and put back whole in tearDown() (rows changed, rows
 * removed and rows added), then the settings cache is rebuilt -- same reason as ConfigWiringLockTest.
 * The employee created for the permission test is deleted with its grants.
 *
 * The tab is rendered on its own, not through /config: the full configuration page lists barcode fonts
 * from a directory the CI runner does not have (same approach as PresalesConfigViewTest).
 *
 * @internal
 */
final class ConfigSalesAgentTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    private const ENV_NAMES = ['SALES_AGENT_MAX_DAILY', 'SALES_AGENT_TENANTS'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    /**
     * @var array<string, string>
     */
    private array $configBefore = [];

    private int $clerk = 0;

    /**
     * @var array<string, array{putenv: false|string, env: mixed, server: mixed}>
     */
    private array $envBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->resetDataCache();
        helper(['form', 'url']);

        $this->configBefore = [];

        foreach ($this->db->table('app_config')->get()->getResultArray() as $row) {
            $this->configBefore[$row['key']] = (string) $row['value'];
        }

        // The platform's ceiling at its default (300) unless a test sets it.
        foreach (self::ENV_NAMES as $name) {
            $this->envBefore[$name] = ['putenv' => getenv($name), 'env' => $_ENV[$name] ?? null, 'server' => $_SERVER[$name] ?? null];
        }

        $this->setEnv('SALES_AGENT_MAX_DAILY', null);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBefore as $name => $before) {
            putenv($before['putenv'] === false ? $name : "{$name}={$before['putenv']}");

            if ($before['env'] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $before['env'];
            }

            if ($before['server'] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $before['server'];
            }
        }

        if ($this->clerk > 0) {
            $this->db->table('grants')->where('person_id', $this->clerk)->delete();
            $this->db->table('employees')->where('person_id', $this->clerk)->delete();
            $this->db->table('people')->where('person_id', $this->clerk)->delete();
            $this->clerk = 0;
        }

        // replace() and not update(): a row the test deleted comes back too.
        foreach ($this->configBefore as $key => $value) {
            $this->db->table('app_config')->replace(['key' => $key, 'value' => $value]);
        }

        $extra = array_diff(array_column($this->db->table('app_config')->get()->getResultArray(), 'key'), array_keys($this->configBefore));

        if ($extra !== []) {
            $this->db->table('app_config')->whereIn('key', $extra)->delete();
        }

        $this->db->resetDataCache();
        config(OSPOS::class)->update_settings();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // The save
    // ---------------------------------------------------------------------------------------------

    public function testTheSwitchAndBothNumbersAreSaved(): void
    {
        $this->given(['sales_agent_enable' => '0', 'sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20']);

        $result = $this->save([
            'sales_agent_enable'         => 'sales_agent_enable',
            'sales_agent_daily_limit'    => '250',
            'sales_agent_quantity_alert' => '12',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(lang('Config.saved_successfully'), $result['message']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_enable', 'value' => '1']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_daily_limit', 'value' => '250']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_quantity_alert', 'value' => '12']);
    }

    /**
     * An unchecked box is absent from the POST. It has to become an explicit '0', not a missing row: a
     * missing row is what an unmigrated tenant looks like.
     */
    public function testUncheckingTheSwitchLeavesAZeroRow(): void
    {
        $this->given(['sales_agent_enable' => '1']);

        $result = $this->save(['sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20']);

        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_enable', 'value' => '0']);
    }

    /**
     * A tenant whose settings predate the seeding migration has no rows at all: the save creates them.
     */
    public function testTheRowsAreCreatedWhenTheyDoNotExistYet(): void
    {
        $this->db->table('app_config')->whereIn('key', ['sales_agent_enable', 'sales_agent_daily_limit', 'sales_agent_quantity_alert'])->delete();
        config(OSPOS::class)->update_settings();

        $result = $this->save(['sales_agent_enable' => 'sales_agent_enable', 'sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20']);

        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_enable', 'value' => '1']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_daily_limit', 'value' => '300']);
    }

    #[DataProvider('provideABadDailyLimitIsRefusedAndNothingIsSaved')]
    public function testABadDailyLimitIsRefusedAndNothingIsSaved(string $value): void
    {
        $this->given(['sales_agent_enable' => '0', 'sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20']);

        $result = $this->save(['sales_agent_enable' => 'sales_agent_enable', 'sales_agent_daily_limit' => $value, 'sales_agent_quantity_alert' => '20']);

        $this->assertFalse($result['success']);
        $this->assertSame(lang('Config.sales_agent_daily_limit_invalid', ['300']), $result['message']);
        $this->assertStringContainsString('300', $result['message'], 'The message names the ceiling.');
        // Refused as a whole: the switch that came ticked in the same POST is not saved either.
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_enable', 'value' => '0']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_daily_limit', 'value' => '300']);
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function provideABadDailyLimitIsRefusedAndNothingIsSaved(): iterable
    {
        yield 'zero' => ['0'];

        yield 'empty' => [''];

        yield 'letters' => ['mucho'];

        yield 'decimal' => ['1,5'];

        yield 'negative' => ['-5'];

        yield 'over the platform ceiling' => ['301'];

        yield 'far over the top' => ['100001'];
    }

    public function testABadQuantityAlertIsRefused(): void
    {
        $this->given(['sales_agent_quantity_alert' => '20']);

        foreach (['0', '', '2.5', '10001', 'veinte'] as $value) {
            $result = $this->save(['sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => $value]);

            $this->assertFalse($result['success'], "«{$value}» must be refused.");
            $this->assertSame(lang('Config.sales_agent_quantity_alert_invalid'), $result['message']);
        }

        $this->seeInDatabase('app_config', ['key' => 'sales_agent_quantity_alert', 'value' => '20']);
    }

    public function testTheLimitsAtTheEdgesAreAccepted(): void
    {
        $this->assertTrue($this->save(['sales_agent_daily_limit' => '1', 'sales_agent_quantity_alert' => '1'])['success']);
        $this->assertTrue($this->save(['sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '10000'])['success']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_daily_limit', 'value' => '300']);
    }

    /**
     * The ceiling is the platform's (SALES_AGENT_MAX_DAILY): raised, a business can save up to it and no
     * further.
     */
    public function testTheCeilingFollowsThePlatform(): void
    {
        $this->setEnv('SALES_AGENT_MAX_DAILY', '500');

        $this->assertTrue($this->save(['sales_agent_daily_limit' => '500', 'sales_agent_quantity_alert' => '20'])['success']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_daily_limit', 'value' => '500']);

        $refused = $this->save(['sales_agent_daily_limit' => '501', 'sales_agent_quantity_alert' => '20']);
        $this->assertFalse($refused['success']);
        $this->assertSame(lang('Config.sales_agent_daily_limit_invalid', ['500']), $refused['message']);
    }

    /**
     * Same permission as every other tab: the `config` module. A cashier holding the register but not
     * the configuration cannot switch the agent on by posting the form by hand.
     */
    public function testAnEmployeeWithoutTheConfigurationCannotSave(): void
    {
        $this->given(['sales_agent_enable' => '0']);
        $this->clerk = $this->createEmployee();
        $this->db->table('grants')->insert(['permission_id' => 'sales', 'person_id' => $this->clerk, 'menu_group' => 'home']);

        $_SESSION = ['person_id' => $this->clerk, 'menu_group' => 'home'];
        $this->withSession($_SESSION);

        $response = $this->post('/config/saveSalesAgent', ['sales_agent_enable' => 'sales_agent_enable', 'sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20']);

        $this->assertDenied($response);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_enable', 'value' => '0']);
    }

    // ---------------------------------------------------------------------------------------------
    // The tab
    // ---------------------------------------------------------------------------------------------

    /**
     * A tenant whose settings cache predates the migration has none of the keys: the tab still renders,
     * off, with the seeded defaults.
     */
    public function testTheTabRendersWithNoSettingsAtAll(): void
    {
        $html = view('configs/sales_agent_config', ['config' => [], 'sales_agent_has_ai' => true]);

        $this->assertStringContainsString('id="sales_agent_config_form"', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="sales_agent_enable"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_daily_limit"[^>]*value="300"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_quantity_alert"[^>]*value="20"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_retention_days"[^>]*value="90"/', $html);
        $this->assertStringContainsString('config/saveSalesAgent', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // Retention (Ley 1581)
    // ---------------------------------------------------------------------------------------------

    public function testTheRetentionIsSaved(): void
    {
        $this->given(['sales_agent_retention_days' => '90']);

        $result = $this->save(['sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20', 'sales_agent_retention_days' => '30']);

        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_retention_days', 'value' => '30']);

        $this->assertTrue($this->save(['sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20', 'sales_agent_retention_days' => '1'])['success'], 'One day is the minimum.');
        $this->assertTrue($this->save(['sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20', 'sales_agent_retention_days' => '3650'])['success']);
    }

    public function testABadRetentionIsRefusedAndNothingIsSaved(): void
    {
        $this->given(['sales_agent_enable' => '0', 'sales_agent_retention_days' => '90']);

        foreach (['0', '', '-1', '1,5', 'siempre', '3651'] as $value) {
            $result = $this->save(['sales_agent_enable' => 'sales_agent_enable', 'sales_agent_daily_limit' => '300', 'sales_agent_quantity_alert' => '20', 'sales_agent_retention_days' => $value]);

            $this->assertFalse($result['success'], "«{$value}» must be refused.");
            $this->assertSame(lang('Config.sales_agent_retention_days_invalid'), $result['message']);
        }

        $this->seeInDatabase('app_config', ['key' => 'sales_agent_retention_days', 'value' => '90']);
        $this->seeInDatabase('app_config', ['key' => 'sales_agent_enable', 'value' => '0']);
    }

    public function testTheTabShowsTheSavedRetention(): void
    {
        $html = view('configs/sales_agent_config', ['config' => ['sales_agent_retention_days' => '45'], 'sales_agent_has_ai' => true]);

        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_retention_days"[^>]*value="45"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_retention_days"[^>]*min="1"/', $html);
    }

    public function testTheTabShowsWhatIsSaved(): void
    {
        $html = view('configs/sales_agent_config', [
            'config'             => ['sales_agent_enable' => '1', 'sales_agent_daily_limit' => '120', 'sales_agent_quantity_alert' => '8'],
            'sales_agent_has_ai' => true,
        ]);

        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_enable"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_daily_limit"[^>]*value="120"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_quantity_alert"[^>]*value="8"/', $html);
    }

    /**
     * Without a model key on the server the switch alone does nothing: the tab says so.
     */
    public function testTheTabWarnsWhenTheServerHasNoModel(): void
    {
        $without = view('configs/sales_agent_config', ['config' => [], 'sales_agent_has_ai' => false]);
        $with    = view('configs/sales_agent_config', ['config' => [], 'sales_agent_has_ai' => true]);

        $this->assertStringContainsString(esc(lang('Config.sales_agent_no_ai')), $without);
        $this->assertStringNotContainsString(esc(lang('Config.sales_agent_no_ai')), $with);
    }

    /**
     * A business the platform has not enabled is told so: its own switch alone does nothing.
     */
    public function testTheTabWarnsWhenThePlatformHasNotEnabledTheBusiness(): void
    {
        $without = view('configs/sales_agent_config', ['config' => [], 'sales_agent_has_ai' => true, 'sales_agent_tenant_allowed' => false]);
        $with    = view('configs/sales_agent_config', ['config' => [], 'sales_agent_has_ai' => true, 'sales_agent_tenant_allowed' => true]);

        $this->assertStringContainsString(esc(lang('Config.sales_agent_not_allowed')), $without);
        $this->assertStringNotContainsString(esc(lang('Config.sales_agent_not_allowed')), $with);
    }

    /**
     * The input stops at the platform's ceiling, and a value saved above it (before the ceiling was
     * lowered) is shown as the ceiling: that is what applies.
     */
    public function testTheDailyLimitInputIsCappedAtTheCeiling(): void
    {
        $html = view('configs/sales_agent_config', [
            'config'                     => ['sales_agent_daily_limit' => '450'],
            'sales_agent_has_ai'         => true,
            'sales_agent_tenant_allowed' => true,
            'sales_agent_max_daily'      => 300,
        ]);

        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_daily_limit"[^>]*max="300"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="sales_agent_daily_limit"[^>]*value="300"/', $html);
        $this->assertStringContainsString(esc(lang('Config.sales_agent_daily_limit_ceiling', ['300'])), $html);
    }

    public function testTheTabIsOnTheConfigurationScreenNextToPresales(): void
    {
        $manage = (string) file_get_contents(APPPATH . 'Views/configs/manage.php');

        $this->assertStringContainsString('href="#sales_agent_tab"', $manage);
        $this->assertStringContainsString('id="sales_agent_tab"', $manage);
        $this->assertStringContainsString("view('configs/sales_agent_config')", $manage);
        $this->assertGreaterThan(strpos($manage, 'href="#presales_tab"'), strpos($manage, 'href="#sales_agent_tab"'));
        $this->assertLessThan(strpos($manage, 'href="#system_tab"'), strpos($manage, 'href="#sales_agent_tab"'));
    }

    public function testTheTextsExistInTheLanguageTheApplicationRunsIn(): void
    {
        foreach (['en', 'es-MX', 'es-ES'] as $locale) {
            $texts = require APPPATH . "Language/{$locale}/Config.php";

            foreach (['sales_agent', 'sales_agent_configuration', 'sales_agent_enable', 'sales_agent_enable_help', 'sales_agent_daily_limit', 'sales_agent_daily_limit_help', 'sales_agent_daily_limit_invalid', 'sales_agent_quantity_alert', 'sales_agent_quantity_alert_help', 'sales_agent_quantity_alert_invalid', 'sales_agent_no_ai', 'sales_agent_not_allowed', 'sales_agent_daily_limit_ceiling', 'sales_agent_retention_days', 'sales_agent_retention_days_help', 'sales_agent_retention_days_invalid'] as $key) {
                $this->assertNotSame('', (string) ($texts[$key] ?? ''), "{$locale}/Config.php lacks {$key}");
            }
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------

    protected function resetSession(): void
    {
        $session = Services::session();
        $session->destroy();
        $session->set('person_id', 1);
        $session->set('menu_group', 'office');

        // FeatureTestTrait::call() overwrites $_SESSION with its own property: without this the request
        // runs anonymous and Secure_Controller ends the process (see ConfigTest::resetSession()).
        $this->withSession(['person_id' => 1, 'menu_group' => 'office']);
    }

    /**
     * @param array<string, string> $settings
     */
    private function given(array $settings): void
    {
        foreach ($settings as $key => $value) {
            $this->db->table('app_config')->replace(['key' => $key, 'value' => $value]);
        }

        config(OSPOS::class)->update_settings();
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }

        putenv("{$name}={$value}");
        $_ENV[$name]    = $value;
        $_SERVER[$name] = $value;
    }

    /**
     * @return array{success:bool, message:string}
     */
    private function save(array $post): array
    {
        $this->resetSession();

        // The form always sends the retention; a test that is not about it gets the default.
        $post += ['sales_agent_retention_days' => '90'];

        $response = $this->post('/config/saveSalesAgent', $post);
        $response->assertStatus(200);

        return json_decode($response->getJSON(), true);
    }

    private function assertDenied(TestResponse $response): void
    {
        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    private function createEmployee(): int
    {
        $this->db->table('people')->insert([
            'first_name'   => 'Cajero',
            'last_name'    => 'Sin configuración',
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

        $person_id = (int) $this->db->insertID();

        $this->db->table('employees')->insert([
            'username'      => 'agente_config_' . $person_id,
            'password'      => password_hash('no-se-usa', PASSWORD_DEFAULT),
            'person_id'     => $person_id,
            'deleted'       => 0,
            'hash_version'  => 2,
            'language'      => null,
            'language_code' => null,
        ]);

        return $person_id;
    }
}
