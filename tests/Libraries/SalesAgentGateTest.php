<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Ai_client_exception;
use App\Libraries\Ai_client_interface;
use App\Libraries\Sales_agent_gate;
use App\Libraries\Speech_to_text_interface;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockSession;
use Config\OSPOS;
use Config\Services;
use RuntimeException;

/**
 * Every reason the sales agent may not be offered, and that asking never throws.
 *
 * Three things the test database forces:
 *  - app_config is shared between files, so it is saved whole and put back whole;
 *  - the tables are never dropped: a double answers "no tables" instead;
 *  - employee 1 holds `sales` but NOT `sales_agent`, so the grants of employee 1 for both permissions
 *    are saved, removed, and restored exactly as they were.
 *
 * @internal
 */
final class SalesAgentGateTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const ENV_NAMES = ['ANTHROPIC_API_KEY', 'SALES_AGENT_AI_DRIVER', 'SALES_AGENT_STT_DRIVER', 'SALES_AGENT_TENANTS', 'SALES_AGENT_MAX_DAILY'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    /**
     * @var array<string, string>
     */
    private array $configBefore = [];

    /**
     * @var list<array>
     */
    private array $grantsBefore = [];

    /**
     * @var array<string, array{putenv: false|string, env: ?string, server: ?string}>
     */
    private array $envBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->resetDataCache();

        foreach ($this->db->table('app_config')->get()->getResultArray() as $row) {
            $this->configBefore[$row['key']] = (string) $row['value'];
        }

        $this->grantsBefore = $this->db->table('grants')
            ->where('person_id', 1)
            ->whereIn('permission_id', ['sales', 'sales_agent'])
            ->get()->getResultArray();
        $this->db->table('grants')->where('person_id', 1)->whereIn('permission_id', ['sales', 'sales_agent'])->delete();

        foreach (self::ENV_NAMES as $name) {
            $this->envBefore[$name] = [
                'putenv' => getenv($name),
                'env'    => $_ENV[$name] ?? null,
                'server' => $_SERVER[$name] ?? null,
            ];
            $this->setEnv($name, null);
        }

        // Every business allowed by the platform, unless a test says otherwise.
        $this->setEnv('SALES_AGENT_TENANTS', '*');

        // has_voice() asks the shared service: none left over from another file.
        Services::resetSingle('sales_agent_speech_to_text');

        // CodeIgniter's MockSession over an ArrayHandler: nothing touches PHP's real session.
        $sessionConfig = config('Session');
        $session       = new MockSession(new ArrayHandler($sessionConfig, '0.0.0.0'), $sessionConfig);
        $session->setLogger(service('logger'));
        $session->start();
        Services::injectMock('session', $session);
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $before = $this->envBefore[$name];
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

        $this->db->table('grants')->where('person_id', 1)->whereIn('permission_id', ['sales', 'sales_agent'])->delete();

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
        Services::resetSingle('session');
        Services::resetSingle('sales_agent_ai_client');
        Services::resetSingle('sales_agent_speech_to_text');

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // The switch
    // ---------------------------------------------------------------------------------------------

    public function testItIsOffByDefaultAndWhenTheKeyIsMissing(): void
    {
        $this->db->table('app_config')->where('key', 'sales_agent_enable')->delete();
        config(OSPOS::class)->update_settings();

        $this->assertFalse((new Sales_agent_gate())->is_enabled());
    }

    public function testItFollowsTheBusinessSwitch(): void
    {
        $this->switchTo('1');
        $this->assertTrue((new Sales_agent_gate())->is_enabled());

        $this->switchTo('0');
        $this->assertFalse((new Sales_agent_gate())->is_enabled());
    }

    // ---------------------------------------------------------------------------------------------
    // The platform's allow-list and ceiling
    // ---------------------------------------------------------------------------------------------

    /**
     * The model key is the platform's: unset or empty is NOBODY, whatever the business's own switch.
     */
    public function testWithoutTheAllowListNoBusinessIsAllowed(): void
    {
        foreach ([null, '', '   ', ' , '] as $value) {
            $this->setEnv('SALES_AGENT_TENANTS', $value);
            $gate = $this->readyGateWithGrants();

            $this->assertFalse($gate->is_tenant_allowed(), var_export($value, true));
            $this->assertSame('disabled', $gate->status(1), var_export($value, true));
        }
    }

    public function testTheStarAllowsEveryBusiness(): void
    {
        $this->setEnv('SALES_AGENT_TENANTS', '*');

        $this->assertTrue((new Sales_agent_gate())->is_tenant_allowed());
        $this->assertSame('ready', $this->readyGateWithGrants()->status(1));
    }

    public function testAListAllowsOnlyTheSchemasItNames(): void
    {
        $schema = (string) db_connect()->getDatabase();

        $this->setEnv('SALES_AGENT_TENANTS', "otro_negocio, {$schema} ,tercero");
        $this->assertTrue((new Sales_agent_gate())->is_tenant_allowed());
        $this->assertSame('ready', $this->readyGateWithGrants()->status(1));

        $this->setEnv('SALES_AGENT_TENANTS', 'otro_negocio,tercero');
        $this->assertFalse((new Sales_agent_gate())->is_tenant_allowed());
        $this->assertSame('disabled', $this->readyGateWithGrants()->status(1));

        // A prefix, or the name in another case, is not the schema.
        $this->setEnv('SALES_AGENT_TENANTS', substr($schema, 0, -1) . ',' . strtoupper($schema));
        $this->assertFalse((new Sales_agent_gate())->is_tenant_allowed());
    }

    /**
     * The platform's "no" comes first: an allowed business that switched it off is "disabled" too, and
     * a business left out is "disabled" even with everything else in place.
     */
    public function testNotAllowedIsDisabledBeforeAnythingElse(): void
    {
        $this->setEnv('SALES_AGENT_TENANTS', 'otro_negocio');

        $this->assertSame('disabled', $this->gate(enabled: true, ai: false, tables: false)->status(1));
    }

    public function testTheCeilingDefaultsTo300AndReadsTheEnvironment(): void
    {
        $this->assertSame(300, (new Sales_agent_gate())->daily_ceiling());

        $this->setEnv('SALES_AGENT_MAX_DAILY', '50');
        $this->assertSame(50, (new Sales_agent_gate())->daily_ceiling());

        foreach (['0', '-5', 'mucho', '1.5', ''] as $value) {
            $this->setEnv('SALES_AGENT_MAX_DAILY', $value);
            $this->assertSame(Sales_agent_gate::DEFAULT_MAX_DAILY, (new Sales_agent_gate())->daily_ceiling(), "«{$value}»");
        }
    }

    public function testTheDailyLimitIsTheConfiguredOneNeverAboveTheCeiling(): void
    {
        $this->setConfig('sales_agent_daily_limit', '100000');
        $this->assertSame(300, (new Sales_agent_gate())->daily_limit(), 'A business cannot go above the platform.');

        $this->setConfig('sales_agent_daily_limit', '40');
        $this->assertSame(40, (new Sales_agent_gate())->daily_limit());

        $this->setEnv('SALES_AGENT_MAX_DAILY', '25');
        $this->assertSame(25, (new Sales_agent_gate())->daily_limit());

        $this->db->table('app_config')->where('key', 'sales_agent_daily_limit')->delete();
        config(OSPOS::class)->update_settings();
        $this->setEnv('SALES_AGENT_MAX_DAILY', null);
        $this->assertSame(300, (new Sales_agent_gate())->daily_limit(), 'A missing key is the seeded 300.');
    }

    // ---------------------------------------------------------------------------------------------
    // The model and the voice
    // ---------------------------------------------------------------------------------------------

    public function testThereIsNoAiWithoutAKeyOrTheFakeDriver(): void
    {
        $this->assertFalse((new Sales_agent_gate())->has_ai());

        $this->setEnv('ANTHROPIC_API_KEY', '   ');
        $this->assertFalse((new Sales_agent_gate())->has_ai(), 'A blank key is no key.');

        $this->setEnv('SALES_AGENT_AI_DRIVER', 'claude');
        $this->assertFalse((new Sales_agent_gate())->has_ai(), 'Choosing the real driver does not provide a key.');
    }

    public function testThereIsAiWithAKeyOrWithTheFakeDriver(): void
    {
        $this->setEnv('ANTHROPIC_API_KEY', 'not-a-real-key');
        $this->assertTrue((new Sales_agent_gate())->has_ai());

        $this->setEnv('ANTHROPIC_API_KEY', null);
        $this->setEnv('SALES_AGENT_AI_DRIVER', 'fake');
        $this->assertTrue((new Sales_agent_gate())->has_ai());
    }

    public function testVoiceNeedsADriver(): void
    {
        $this->assertFalse((new Sales_agent_gate())->has_voice());

        $this->setEnv('SALES_AGENT_STT_DRIVER', 'fake');
        Services::resetSingle('sales_agent_speech_to_text');
        $this->assertSame(class_exists('App\Libraries\Speech_to_text_fake'), (new Sales_agent_gate())->has_voice());
    }

    /**
     * A driver name this install does not know gives no service: no microphone, rather than one that
     * only ever answers "unavailable".
     */
    public function testVoiceIsOffForADriverTheServiceDoesNotKnow(): void
    {
        $this->setEnv('SALES_AGENT_STT_DRIVER', 'some-provider-nobody-wrote');
        Services::resetSingle('sales_agent_speech_to_text');

        $this->assertFalse((new Sales_agent_gate())->has_voice());
    }

    /**
     * Whatever the service gives is what counts: an injected provider means voice, whatever the
     * environment says.
     */
    public function testVoiceFollowsTheServiceTheControllerUses(): void
    {
        Services::injectMock('sales_agent_speech_to_text', new class () implements Speech_to_text_interface {
            public function transcribe(string $audio_path, string $mime, string $language, array $hints): array
            {
                return ['text' => '', 'provider' => 'doble', 'ms' => 0];
            }
        });

        $this->assertTrue((new Sales_agent_gate())->has_voice());
    }

    // ---------------------------------------------------------------------------------------------
    // Permission: BOTH grants
    // ---------------------------------------------------------------------------------------------

    public function testTheAgentNeedsBothGrants(): void
    {
        $gate = $this->readyGate();

        $this->assertFalse($gate->can_use(1), 'No grant at all.');
        $this->assertSame('no_permission', $gate->status(1));

        $this->grant('sales_agent');
        $this->assertFalse($gate->can_use(1), 'Only sales_agent: not enough.');
        $this->assertSame('no_permission', $gate->status(1));

        $this->revoke('sales_agent');
        $this->grant('sales');
        $this->assertFalse($gate->can_use(1), 'Only sales: not enough.');
        $this->assertSame('no_permission', $gate->status(1));

        $this->grant('sales_agent');
        $this->assertTrue($gate->can_use(1));
        $this->assertSame('ready', $gate->status(1));
    }

    public function testNobodyIsAllowedWithoutAPerson(): void
    {
        $this->assertFalse($this->readyGate()->can_use(0));
    }

    // ---------------------------------------------------------------------------------------------
    // Status, in the order the seller is told
    // ---------------------------------------------------------------------------------------------

    public function testStatusDisabledWinsOverEverythingElse(): void
    {
        $gate = $this->gate(enabled: false, ai: false, tables: false);

        $this->assertSame('disabled', $gate->status(1));
    }

    public function testStatusNoPermissionComesBeforeNoAi(): void
    {
        $this->assertSame('no_permission', $this->gate(enabled: true, ai: false, tables: false)->status(1));
    }

    public function testStatusNoAiComesBeforeNoTables(): void
    {
        $this->grant('sales');
        $this->grant('sales_agent');

        $this->assertSame('no_ai', $this->gate(enabled: true, ai: false, tables: false)->status(1));
    }

    /**
     * The double answers false from tables_present(): the real tables stay where they are, because the
     * database is shared between files.
     */
    public function testStatusNoTablesWhenTheSchemaIsBehind(): void
    {
        $this->grant('sales');
        $this->grant('sales_agent');

        $gate = $this->gate(enabled: true, ai: true, tables: false);

        $this->assertSame('no_tables', $gate->status(1));
        $this->assertFalse($gate->can_use(1));
    }

    public function testStatusReadyNeedsEverything(): void
    {
        $this->grant('sales');
        $this->grant('sales_agent');

        $this->assertSame('ready', $this->gate(enabled: true, ai: true, tables: true)->status(1));
    }

    public function testTheRealTablesAreSeenAsPresent(): void
    {
        $gate = new class () extends Sales_agent_gate {
            public function present(): bool
            {
                return $this->tables_present();
            }
        };

        $this->assertTrue($gate->present());
    }

    /**
     * Asking the gate must never be what breaks the register.
     */
    public function testAThrowingCollaboratorBecomesAPlainNo(): void
    {
        $gate = new class () extends Sales_agent_gate {
            public function is_enabled(): bool
            {
                throw new RuntimeException('boom');
            }
        };

        $this->assertSame('disabled', $gate->status(1));
        $this->assertFalse($gate->can_use(1));
    }

    // ---------------------------------------------------------------------------------------------
    // The session token
    // ---------------------------------------------------------------------------------------------

    public function testTheTokenIsCreatedOnceAndKept(): void
    {
        $gate  = new Sales_agent_gate();
        $token = $gate->session_token();

        $this->assertSame(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame($token, $gate->session_token());
        $this->assertSame($token, session()->get(Sales_agent_gate::SESSION_TOKEN_KEY));
        $this->assertSame($token, (new Sales_agent_gate())->session_token(), 'Another gate in the same session sees the same token.');
    }

    public function testTheHashIsTheSha256OfTheToken(): void
    {
        $gate = new Sales_agent_gate();

        $this->assertSame(hash('sha256', $gate->session_token()), $gate->session_token_hash());
        $this->assertNotSame($gate->session_token(), $gate->session_token_hash(), 'The token itself is never what is stored.');
    }

    public function testASessionWithoutATokenGetsANewOneAfterItIsRemoved(): void
    {
        $gate  = new Sales_agent_gate();
        $first = $gate->session_token();

        session()->remove(Sales_agent_gate::SESSION_TOKEN_KEY);

        $this->assertNotSame($first, $gate->session_token());
    }

    // ---------------------------------------------------------------------------------------------
    // The services
    // ---------------------------------------------------------------------------------------------

    public function testTheFakeAiDriverResolvesToItsClassOrFailsWithTheAgentsException(): void
    {
        $this->setEnv('SALES_AGENT_AI_DRIVER', 'fake');
        $this->assertAiClient('App\Libraries\Ai_client_fake');
    }

    public function testAnEmptyAiDriverResolvesToTheRealClient(): void
    {
        $this->assertAiClient('App\Libraries\Ai_client_claude');
    }

    public function testAnExplicitClaudeDriverResolvesToTheRealClient(): void
    {
        $this->setEnv('SALES_AGENT_AI_DRIVER', 'claude');
        $this->assertAiClient('App\Libraries\Ai_client_claude');
    }

    public function testVoiceIsOffWhenNoDriverIsConfigured(): void
    {
        $this->assertNull(Services::sales_agent_speech_to_text(false));
    }

    public function testVoiceIsOffForAnUnknownDriver(): void
    {
        $this->setEnv('SALES_AGENT_STT_DRIVER', 'some-provider-nobody-wrote');

        $this->assertNull(Services::sales_agent_speech_to_text(false));
    }

    public function testTheFakeVoiceDriverResolvesToItsClassOrIsOff(): void
    {
        $this->setEnv('SALES_AGENT_STT_DRIVER', 'fake');

        $stt = Services::sales_agent_speech_to_text(false);

        if (class_exists('App\Libraries\Speech_to_text_fake')) {
            $this->assertInstanceOf('App\Libraries\Speech_to_text_fake', $stt);
            $this->assertInstanceOf(Speech_to_text_interface::class, $stt);
        } else {
            $this->assertNull($stt);
        }
    }

    public function testAMockInjectedIntoTheServiceIsWhatCallersGet(): void
    {
        $double = new class () implements Ai_client_interface {
            public function complete(array $system, string $user, array $schema): array
            {
                return ['data' => null, 'stop_reason' => 'x', 'model' => 'm', 'input_tokens' => 0, 'cached_tokens' => 0, 'output_tokens' => 0, 'ms' => 0];
            }
        };

        Services::injectMock('sales_agent_ai_client', $double);

        $this->assertSame($double, Services::sales_agent_ai_client());
    }

    private function assertAiClient(string $class): void
    {
        if (class_exists($class)) {
            $this->assertInstanceOf($class, Services::sales_agent_ai_client(false));
            $this->assertInstanceOf(Ai_client_interface::class, Services::sales_agent_ai_client(false));

            return;
        }

        $this->expectException(Ai_client_exception::class);
        Services::sales_agent_ai_client(false);
    }

    private function gate(bool $enabled, bool $ai, bool $tables): Sales_agent_gate
    {
        return new class ($enabled, $ai, $tables) extends Sales_agent_gate {
            public function __construct(private bool $enabled, private bool $ai, private bool $tables)
            {
            }

            public function is_enabled(): bool
            {
                return $this->enabled;
            }

            public function has_ai(): bool
            {
                return $this->ai;
            }

            protected function tables_present(): bool
            {
                return $this->tables;
            }
        };
    }

    private function readyGate(): Sales_agent_gate
    {
        return $this->gate(enabled: true, ai: true, tables: true);
    }

    /**
     * Everything in place but the platform's allow-list, which is the environment's.
     */
    private function readyGateWithGrants(): Sales_agent_gate
    {
        $this->grant('sales');
        $this->grant('sales_agent');

        return $this->readyGate();
    }

    private function switchTo(string $value): void
    {
        $this->setConfig('sales_agent_enable', $value);
    }

    private function setConfig(string $key, string $value): void
    {
        $this->db->table('app_config')->replace(['key' => $key, 'value' => $value]);
        config(OSPOS::class)->update_settings();
    }

    private function grant(string $permission_id): void
    {
        $this->db->table('grants')->replace(['permission_id' => $permission_id, 'person_id' => 1, 'menu_group' => '--']);
    }

    private function revoke(string $permission_id): void
    {
        $this->db->table('grants')->where('person_id', 1)->where('permission_id', $permission_id)->delete();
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
}
