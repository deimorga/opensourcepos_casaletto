<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Controllers\Sales_agent;
use App\Libraries\Ai_client_exception;
use App\Libraries\Ai_client_interface;
use App\Libraries\Sales_agent_gate;
use App\Libraries\Sales_agent_orders;
use App\Libraries\Sales_agent_voice;
use App\Libraries\Speech_to_text_exception;
use App\Libraries\Speech_to_text_fake;
use App\Libraries\Speech_to_text_interface;
use App\Models\Sales_agent_message;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use ArrayObject;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use Throwable;

/**
 * The sales agent's controller, as the register panel calls it: sales_agent/message, answer, edit and
 * cancel, always answering JSON.
 *
 * Doubles, never the network: the model client is injected with Services::injectMock(), speech to text
 * too, and the voice library through Factories (is_uploaded_file() is false for any file a test writes,
 * so the double trusts the upload and everything else -- size, real type from the content -- runs for
 * real).
 *
 * WHAT CANNOT BE TESTED HERE, and is certified in staging:
 *  - CSRF: the filter is off in the testing environment (app/Config/Filters.php).
 *  - The release of the session lock: Session::close() does nothing in testing (Session.php), so that
 *    the product search does not wait behind a slow message is only visible on a real server.
 *
 * SHARED STATE: the test database is shared between files. app_config is saved whole and put back
 * whole; employee 1's `sales` and `sales_agent` grants are saved, set, and restored exactly as they
 * were (employee 1 does not hold `sales_agent`); every order, line and message row created here is
 * deleted (by id above what existed at setUp: the suite runs one test at a time); the presale row, the
 * items and the temporary files too.
 *
 * @internal
 */
final class SalesAgentControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    private const TOKEN     = 'carril-e-testigo-de-la-sesion-de-prueba';
    private const PRESALE   = 941_500;
    private const ENV_NAMES = ['ANTHROPIC_API_KEY', 'SALES_AGENT_AI_DRIVER', 'SALES_AGENT_STT_DRIVER', 'SALES_AGENT_FAKE_TRANSCRIPT', 'SALES_AGENT_FAKE_DELAY_MS', 'SALES_AGENT_TENANTS', 'SALES_AGENT_MAX_DAILY'];

    /**
     * An Ogg page carrying an Opus header: what finfo needs to call it audio/ogg. The voice library's
     * own test runs on real recordings; here only the type has to be right.
     */
    private const OGG_HEADER = "OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01\x13OpusHead\x01\x01\x38\x01\x80\x3e\x00\x00\x00\x00\x00";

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
     * @var array<string, array{putenv: false|string, env: mixed, server: mixed}>
     */
    private array $envBefore = [];

    private int $maxMessageId = 0;
    private int $maxOrderId   = 0;

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    /**
     * @var list<int>
     */
    private array $items = [];

    /**
     * The model double: counts the calls, keeps what it was sent, answers from a queue.
     */
    private object $ai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->resetDataCache();

        foreach ($this->db->table('app_config')->get()->getResultArray() as $row) {
            $this->configBefore[$row['key']] = (string) $row['value'];
        }

        $this->given(['sales_agent_enable' => '1', 'sales_agent_daily_limit' => '100000', 'sales_agent_quantity_alert' => '20']);

        $this->grantsBefore = $this->db->table('grants')
            ->where('person_id', 1)
            ->whereIn('permission_id', ['sales', 'sales_agent'])
            ->get()->getResultArray();
        $this->db->table('grants')->where('person_id', 1)->whereIn('permission_id', ['sales', 'sales_agent'])->delete();
        $this->db->table('grants')->insertBatch([
            ['permission_id' => 'sales', 'person_id' => 1, 'menu_group' => 'home'],
            ['permission_id' => 'sales_agent', 'person_id' => 1, 'menu_group' => '--'],
        ]);

        foreach (self::ENV_NAMES as $name) {
            $this->envBefore[$name] = ['putenv' => getenv($name), 'env' => $_ENV[$name] ?? null, 'server' => $_SERVER[$name] ?? null];
            $this->setEnv($name, null);
        }

        // The simulated driver makes the gate's has_ai() true; the client itself is the double below.
        $this->setEnv('SALES_AGENT_AI_DRIVER', 'fake');
        // Every business allowed by the platform, unless a test says otherwise.
        $this->setEnv('SALES_AGENT_TENANTS', '*');

        $this->ai = new class () implements Ai_client_interface {
            public int $calls = 0;

            /**
             * @var list<string>
             */
            public array $users = [];

            /**
             * @var list<array|Throwable>
             */
            public array $queue = [];

            public function complete(array $system, string $user, array $schema): array
            {
                $this->calls++;
                $this->users[] = $user;
                $next          = array_shift($this->queue) ?? ['operations' => [], 'message' => ''];

                if ($next instanceof Throwable) {
                    throw $next;
                }

                return ['data' => $next, 'stop_reason' => 'end_turn', 'model' => 'doble-de-prueba', 'input_tokens' => 11, 'cached_tokens' => 7, 'output_tokens' => 5, 'ms' => 3];
            }
        };
        Services::injectMock('sales_agent_ai_client', $this->ai);
        Services::resetSingle('sales_agent_speech_to_text');

        $this->maxMessageId = (int) ($this->db->table('sales_agent_messages')->selectMax('sales_agent_message_id')->get()->getRow()->sales_agent_message_id ?? 0);
        $this->maxOrderId   = (int) ($this->db->table('sales_agent_orders')->selectMax('sales_agent_order_id')->get()->getRow()->sales_agent_order_id ?? 0);

        service('superglobals')->setFilesArray([]);
    }

    protected function tearDown(): void
    {
        service('superglobals')->setFilesArray([]);

        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        $orders = array_column($this->db->table('sales_agent_orders')->select('sales_agent_order_id')->where('sales_agent_order_id >', $this->maxOrderId)->get()->getResultArray(), 'sales_agent_order_id');

        if ($orders !== []) {
            $this->db->table('sales_agent_order_lines')->whereIn('sales_agent_order_id', $orders)->delete();
        }

        $this->db->table('sales_agent_orders')->where('sales_agent_order_id >', $this->maxOrderId)->delete();
        $this->db->table('sales_agent_messages')->where('sales_agent_message_id >', $this->maxMessageId)->delete();
        $this->db->table('presales')->where('presale_id', self::PRESALE)->delete();

        if ($this->items !== []) {
            $this->db->table('item_quantities')->whereIn('item_id', $this->items)->delete();
            $this->db->table('items')->whereIn('item_id', $this->items)->delete();
            $this->items = [];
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

        $this->db->resetDataCache();
        config(OSPOS::class)->update_settings();
        Services::resetSingle('sales_agent_ai_client');
        Services::resetSingle('sales_agent_speech_to_text');
        Factories::reset('libraries');

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // Gates
    // ---------------------------------------------------------------------------------------------

    public function testTheBusinessSwitchOffAnswersDisabled(): void
    {
        $this->given(['sales_agent_enable' => '0']);

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'disabled', lang('Sales_agent.controller_disabled'));
        $this->assertSame(0, $this->ai->calls);
    }

    /**
     * The model key is the platform's: a business the platform did not name is "disabled", whatever its
     * own switch says, and nothing is spent.
     */
    public function testABusinessThePlatformHasNotEnabledAnswersDisabled(): void
    {
        foreach (['otro_negocio,tercero', '', null] as $tenants) {
            $this->setEnv('SALES_AGENT_TENANTS', $tenants);

            $this->assertRefused($this->send('message', ['text' => 'dos hamburguesas']), 'disabled', lang('Sales_agent.controller_disabled'));
        }

        $this->assertSame(0, $this->ai->calls);
        $this->assertSame(0, $this->db->table('sales_agent_messages')->where('sales_agent_message_id >', $this->maxMessageId)->countAllResults());

        $this->setEnv('SALES_AGENT_TENANTS', 'otro_negocio,' . db_connect()->getDatabase());
        $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok'], 'Named, it works.');
    }

    public function testWithoutTheAgentPermissionAnswersNoPermission(): void
    {
        $this->db->table('grants')->where(['person_id' => 1, 'permission_id' => 'sales_agent'])->delete();

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'no_permission', lang('Sales_agent.controller_no_permission'));
        $this->assertSame(0, $this->ai->calls);
    }

    public function testWithoutAModelOnTheServerAnswersUnavailable(): void
    {
        $this->setEnv('SALES_AGENT_AI_DRIVER', null);
        $this->setEnv('ANTHROPIC_API_KEY', null);

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'unavailable', lang('Sales_agent.gate_no_ai'));
        $this->assertSame(0, $this->ai->calls);
    }

    public function testWithoutTheTablesAnswersUnavailable(): void
    {
        Factories::injectMock('libraries', Sales_agent_gate::class, new class () extends Sales_agent_gate {
            protected function tables_present(): bool
            {
                return false;
            }
        });

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'unavailable', lang('Sales_agent.gate_no_tables'));
    }

    /**
     * The deterministic actions go through the same gate: switching the agent off stops them too.
     */
    public function testEveryActionChecksTheGate(): void
    {
        $this->given(['sales_agent_enable' => '0']);

        $this->assertRefused($this->send('answer', ['question_id' => '1', 'item_id' => '', 'quantity' => '']), 'disabled');
        $this->assertRefused($this->send('edit', ['line_id' => '1', 'quantity' => '2']), 'disabled');
        $this->assertRefused($this->send('cancel'), 'disabled');
    }

    // ---------------------------------------------------------------------------------------------
    // Register mode
    // ---------------------------------------------------------------------------------------------

    public function testOnlyAPlainSaleIsTheRightMode(): void
    {
        foreach (['return', 'sale_quote', 'sale_work_order', 'sale_invoice'] as $mode) {
            $json = $this->send('message', ['text' => 'dos hamburguesas'], ['sales_mode' => $mode]);

            $this->assertRefused($json, 'wrong_mode', lang('Sales_agent.controller_wrong_mode'));
        }

        $this->assertRefused($this->send('cancel', [], ['sales_mode' => 'return']), 'wrong_mode');
        $this->assertSame(0, $this->ai->calls);
    }

    /**
     * The cart of a presale delivery is what was agreed: the register refuses every change to it, and
     * so does the agent.
     */
    public function testAPresaleDeliveryIsTheWrongMode(): void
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
            'status'           => 'open',
            'total'            => '120000.00',
        ]);

        $json = $this->send('message', ['text' => 'dos hamburguesas'], ['sales_presale_id' => self::PRESALE]);

        $this->assertRefused($json, 'wrong_mode');
        $this->assertSame(0, $this->ai->calls);
    }

    // ---------------------------------------------------------------------------------------------
    // Text
    // ---------------------------------------------------------------------------------------------

    public function testAnEmptyTextIsRefusedWithoutCallingTheModel(): void
    {
        foreach (['', '   ', "\n\t"] as $text) {
            $this->assertRefused($this->send('message', ['text' => $text]), 'empty', lang('Sales_agent.controller_empty'));
        }

        $this->assertRefused($this->send('message'), 'empty');
        $this->assertSame(0, $this->ai->calls);
    }

    public function testATextLongerThanTheLimitIsRefused(): void
    {
        $json = $this->send('message', ['text' => str_repeat('á', Sales_agent::MAX_TEXT_CHARS + 1)]);

        $this->assertRefused($json, 'too_long', lang('Sales_agent.controller_too_long'));
        $this->assertSame(0, $this->ai->calls);
    }

    // ---------------------------------------------------------------------------------------------
    // Limits
    // ---------------------------------------------------------------------------------------------

    public function testTheDailyLimitStopsTheMessageBeforeTheModel(): void
    {
        $this->given(['sales_agent_daily_limit' => (string) model(Sales_agent_message::class)->count_today()]);

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'limit_reached', lang('Sales_agent.controller_limit_reached'));
        $this->assertSame(0, $this->ai->calls);
    }

    /**
     * A business that configured a huge cap still stops at the platform's ceiling.
     */
    public function testThePlatformCeilingCapsTheBusinessDailyLimit(): void
    {
        model(Sales_agent_message::class, false)->log_message(['sales_agent_order_id' => 0, 'channel' => 'text', 'utterance' => 'uno de hoy']);
        $this->given(['sales_agent_daily_limit' => '100000']);
        $this->setEnv('SALES_AGENT_MAX_DAILY', (string) model(Sales_agent_message::class, false)->count_today());

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'limit_reached', lang('Sales_agent.controller_limit_reached'));
        $this->assertSame(0, $this->ai->calls);
    }

    /**
     * The per-minute limit is a count of this employee's rows in the last 60 seconds: no cache that
     * could fall back to `dummy` and let everything through.
     */
    public function testTheMinuteLimitStopsTheMessageBeforeTheModel(): void
    {
        $this->logRows(1, Sales_agent::MAX_PER_MINUTE, 0);

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'throttled', lang('Sales_agent.controller_throttled'));
        $this->assertSame(0, $this->ai->calls);
        $this->assertSame(Sales_agent::MAX_PER_MINUTE, $this->newMessages(), 'A refused message is not logged.');
    }

    public function testOneUnderTheMinuteLimitStillGoesThrough(): void
    {
        $this->logRows(1, Sales_agent::MAX_PER_MINUTE - 1, 0);

        $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok']);
        $this->assertSame(1, $this->ai->calls);
    }

    /**
     * Older than a minute, or another employee's: neither counts against this seller's minute.
     */
    public function testTheMinuteLimitIsThisEmployeesLastMinute(): void
    {
        $this->logRows(1, Sales_agent::MAX_PER_MINUTE, Sales_agent::MINUTE_SECONDS + 5);
        $this->logRows(2, Sales_agent::MAX_PER_MINUTE, 0);

        $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok']);
        $this->assertSame(1, (int) $this->lastMessage()['employee_id'], 'The row says who sent it.');
    }

    /**
     * Ley 1581: a message logged trims what is older than the business's retention, with no cron.
     */
    public function testAMessageTrimsTheLogPastItsRetention(): void
    {
        $this->given(['sales_agent_retention_days' => '90']);
        $this->logRows(3, 2, 91 * 86400);
        $this->logRows(3, 1, 89 * 86400);

        $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok']);

        $left = $this->db->table('sales_agent_messages')
            ->where('sales_agent_message_id >', $this->maxMessageId)
            ->where('employee_id', 3)
            ->countAllResults();
        $this->assertSame(1, $left, 'The two rows past 90 days are gone; the one inside is kept.');
    }

    /**
     * Every message, typed or said, is counted for the employee who sent it.
     */
    public function testTheMinuteLimitCountsVoiceToo(): void
    {
        $this->logRows(1, Sales_agent::MAX_PER_MINUTE - 1, 0);
        $this->trustUploads();
        $this->upload(self::OGG_HEADER);
        $this->stt('   ');
        $this->send('message');

        $this->assertRefused($this->send('message', ['text' => 'dos hamburguesas']), 'throttled');
        $this->assertSame(0, $this->ai->calls);
    }

    // ---------------------------------------------------------------------------------------------
    // Voice, up to the transcript
    // ---------------------------------------------------------------------------------------------

    public function testARecordingThatIsNotAudioIsRefused(): void
    {
        $this->trustUploads();
        $this->upload('esto no es una grabación, es texto');

        $json = $this->send('message');

        $this->assertRefused($json, 'bad_audio', lang('Sales_agent.voice_bad_audio'));
        $this->assertSame(0, $this->ai->calls);
    }

    public function testAnUploadThatDidNotComeThroughPhpIsRefused(): void
    {
        // The real voice library: is_uploaded_file() is false for a file the test wrote.
        $this->upload(self::OGG_HEADER);

        $this->assertRefused($this->send('message'), 'bad_audio');
    }

    public function testARecordingOverTheSizeLimitIsTooLong(): void
    {
        $this->trustUploads(Sales_agent_voice::MAX_BYTES + 1);
        $this->upload(self::OGG_HEADER);

        $this->assertRefused($this->send('message'), 'too_long', lang('Sales_agent.voice_too_long'));
    }

    public function testWithoutSpeechToTextARecordingIsUnavailableAndDeleted(): void
    {
        $this->trustUploads();
        $path = $this->upload(self::OGG_HEADER);

        $this->assertRefused($this->send('message'), 'unavailable', lang('Sales_agent.controller_unavailable'));
        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, $this->ai->calls);
        $this->assertSame(0, $this->newMessages(), 'Nothing was called, so nothing is logged.');
    }

    public function testAnEmptyTranscriptAnswersEmptyAndTheRecordingIsGone(): void
    {
        $this->trustUploads();
        $path = $this->upload(self::OGG_HEADER);
        $stt  = $this->stt('   ');

        $json = $this->send('message');

        $this->assertRefused($json, 'empty', lang('Sales_agent.voice_empty'));
        $this->assertCount(1, $stt->calls);
        $this->assertTrue($stt->calls[0]['exists'], 'The recording was there while it was transcribed.');
        $this->assertSame(Sales_agent::STT_LANGUAGE, $stt->calls[0]['language']);
        $this->assertSame('es-419', $stt->calls[0]['language']);
        $this->assertContains($stt->calls[0]['mime'], ['audio/ogg', 'application/ogg', 'video/ogg']);
        $this->assertIsArray($stt->calls[0]['hints']);
        $this->assertFileDoesNotExist($path, 'The audio is never kept.');
        $this->assertSame(0, $this->ai->calls);

        // The provider was paid for an empty transcript: it is logged, and counts against the limits.
        $row = $this->lastMessage();
        $this->assertSame('voice', $row['channel']);
        $this->assertSame('', $row['utterance']);
        $this->assertSame('doble', $row['stt_provider']);
        $this->assertNull($row['model_output']);
    }

    /**
     * A transcript is held to the same length as a typed text: a long dictation never reaches the model.
     */
    public function testATranscriptLongerThanTheLimitIsRefusedButLogged(): void
    {
        $this->trustUploads();
        $this->upload(self::OGG_HEADER);
        $this->stt(str_repeat('á', Sales_agent::MAX_TEXT_CHARS + 1));

        $json = $this->send('message');

        $this->assertRefused($json, 'too_long', lang('Sales_agent.controller_too_long'));
        $this->assertSame(0, $this->ai->calls);

        $row = $this->lastMessage();
        $this->assertSame('voice', $row['channel']);
        $this->assertSame('too_long', $row['error']);
        $this->assertSame(Sales_agent::MAX_TEXT_CHARS + 1, mb_strlen((string) $row['utterance']));
    }

    public function testATranscriptOfExactlyTheLimitGoesToTheModel(): void
    {
        $this->trustUploads();
        $this->upload(self::OGG_HEADER);
        $this->stt(str_repeat('á', Sales_agent::MAX_TEXT_CHARS));

        $this->assertTrue($this->send('message')['ok']);
        $this->assertSame(1, $this->ai->calls);
    }

    /**
     * The row is written BEFORE the transcription is asked for: a call that dies half way is still
     * counted, and the daily cap counts it while it is in flight.
     */
    public function testTheRowIsWrittenBeforeSpeechToTextIsCalled(): void
    {
        $this->trustUploads();
        $this->upload(self::OGG_HEADER);
        $seen   = new ArrayObject();
        $before = model(Sales_agent_message::class, false)->count_today();

        Services::injectMock('sales_agent_speech_to_text', new class ($seen) implements Speech_to_text_interface {
            public function __construct(private readonly ArrayObject $seen)
            {
            }

            public function transcribe(string $audio_path, string $mime, string $language, array $hints): array
            {
                $this->seen['count_today'] = model(Sales_agent_message::class, false)->count_today();

                return ['text' => '', 'provider' => 'doble', 'ms' => 1];
            }
        });

        $this->send('message');

        $this->assertSame($before + 1, $seen['count_today'] ?? null);
    }

    /**
     * A failed transcription costs a call: it is logged, with the error redacted, and the seller only
     * sees the translated "unavailable".
     */
    public function testASpeechToTextFailureIsLoggedRedactedAndAnswersUnavailable(): void
    {
        $this->setEnv('ANTHROPIC_API_KEY', 'clave-secreta-de-prueba-123456');
        $this->trustUploads();
        $path = $this->upload(self::OGG_HEADER);
        $this->stt(new Speech_to_text_exception('Proveedor caído (sk-ant-api03-SECRETOSECRETO, clave-secreta-de-prueba-123456)'));

        $json = $this->send('message');

        $this->assertRefused($json, 'unavailable', lang('Sales_agent.controller_unavailable'));
        $this->assertStringNotContainsString('SECRETO', (string) json_encode($json));
        $this->assertFileDoesNotExist($path);

        $row = $this->db->table('sales_agent_messages')->where('sales_agent_message_id >', $this->maxMessageId)->get()->getRowArray();
        $this->assertNotNull($row, 'The failed exchange is logged.');
        $this->assertSame('voice', $row['channel']);
        $this->assertStringContainsString('Proveedor caído', (string) $row['error']);
        $this->assertStringNotContainsString('SECRETO', (string) $row['error']);
        $this->assertStringNotContainsString('clave-secreta-de-prueba', (string) $row['error']);
        $this->assertStringContainsString('[redacted]', (string) $row['error']);
        $this->assertSame(0, $this->ai->calls);
    }

    // ---------------------------------------------------------------------------------------------
    // With the order (lane A)
    // ---------------------------------------------------------------------------------------------

    public function testATextMessageOpensTheOrderWithTheLinesTheModelProposed(): void
    {
        $burger            = $this->item('Hamburguesa carril E', '18000.00');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $burger, 'quantity' => '2', 'heard' => 'dos hamburguesas']], 'message' => ''];

        $json = $this->send('message', ['text' => '  dos hamburguesas  ']);

        $this->assertTrue($json['ok'], (string) ($json['message'] ?? ''));
        $this->assertSame('dos hamburguesas', $json['heard']);
        $this->assertNull($json['command']);
        $this->assertSame(1, $this->ai->calls);
        $this->assertStringContainsString('dos hamburguesas', $this->ai->users[0]);

        $state = $json['state'];

        foreach (['order_id', 'status', 'dinner_table_id', 'lines', 'questions', 'total', 'total_display', 'can_apply'] as $key) {
            $this->assertArrayHasKey($key, $state);
        }
        $this->assertSame('open', $state['status']);
        $this->assertCount(1, $state['lines']);
        $this->assertSame($burger, (int) $state['lines'][0]['item_id']);

        $order = $this->db->table('sales_agent_orders')->where('sales_agent_order_id', (int) $state['order_id'])->get()->getRowArray();
        $this->assertSame(hash('sha256', self::TOKEN), $order['session_token_hash']);
        $this->assertSame(1, (int) $order['employee_id']);
        $this->assertEqualsWithDelta(2.0, (float) $this->db->table('sales_agent_order_lines')->where('sales_agent_order_id', (int) $state['order_id'])->get()->getRow()->quantity, 0.0001);

        $row = $this->lastMessage();
        $this->assertSame('text', $row['channel']);
        $this->assertSame('dos hamburguesas', $row['utterance']);
        $this->assertSame((int) $state['order_id'], (int) $row['sales_agent_order_id']);
        $this->assertSame('doble-de-prueba', $row['model']);
        $this->assertSame(11, (int) $row['input_tokens']);
        $this->assertSame(7, (int) $row['cached_tokens']);
        $this->assertSame(5, (int) $row['output_tokens']);
        $this->assertNotEmpty($row['model_output']);
        $this->assertNull($row['error']);
        $this->assertNull($row['rejected_ops']);
    }

    public function testATextOfExactlyTheLimitIsAccepted(): void
    {
        $json = $this->send('message', ['text' => str_repeat('á', Sales_agent::MAX_TEXT_CHARS)]);

        $this->assertTrue($json['ok']);
        $this->assertSame(1, $this->ai->calls);
    }

    public function testTheSecondMessageGoesToTheSameOrderWithItsHistory(): void
    {
        $burger            = $this->item('Hamburguesa carril E', '18000.00');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $burger, 'quantity' => '1', 'heard' => 'una hamburguesa']], 'message' => ''];
        $first             = $this->send('message', ['text' => 'una hamburguesa']);
        $this->ai->queue[] = ['operations' => [], 'message' => ''];
        $second            = $this->send('message', ['text' => 'y nada más']);

        $this->assertSame($first['state']['order_id'], $second['state']['order_id']);
        $this->assertStringContainsString('una hamburguesa', $this->ai->users[1], 'The earlier message goes as context.');
    }

    public function testWhatTheServerThrowsAwayIsLoggedAndTold(): void
    {
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => 999_999_999, 'quantity' => '1', 'heard' => 'pizza de marte']], 'message' => ''];

        $json = $this->send('message', ['text' => 'una pizza de marte']);

        $this->assertTrue($json['ok']);
        $this->assertStringContainsString('pizza de marte', $json['message']);
        $this->assertStringContainsString('pizza de marte', (string) $this->lastMessage()['rejected_ops']);
    }

    /**
     * The model failing leaves the order exactly as it was, logs the exchange with the error redacted,
     * and tells the seller only that the agent is unavailable.
     */
    public function testAModelFailureAnswersUnavailableAndLeavesTheOrderAlone(): void
    {
        $burger            = $this->item('Hamburguesa carril E', '18000.00');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $burger, 'quantity' => '2', 'heard' => 'dos hamburguesas']], 'message' => ''];
        $order_id          = (int) $this->send('message', ['text' => 'dos hamburguesas'])['state']['order_id'];
        $before            = $this->lines($order_id);

        $this->ai->queue[] = new Ai_client_exception('Tiempo agotado con la clave sk-ant-api03-SECRETOSECRETO');

        $json = $this->send('message', ['text' => 'y una limonada']);

        $this->assertRefused($json, 'unavailable', lang('Sales_agent.controller_unavailable'));
        $this->assertStringNotContainsString('SECRETO', (string) json_encode($json));
        $this->assertSame($before, $this->lines($order_id));
        $this->assertSame('open', $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order_id)->get()->getRow()->status);

        $row = $this->lastMessage();
        $this->assertSame($order_id, (int) $row['sales_agent_order_id']);
        $this->assertSame('y una limonada', $row['utterance']);
        $this->assertStringContainsString('Tiempo agotado', (string) $row['error']);
        $this->assertStringNotContainsString('SECRETO', (string) $row['error']);
    }

    public function testAModelFailureOnTheFirstMessageLeavesNoEmptyOrder(): void
    {
        $this->ai->queue[] = new Ai_client_exception('sin red');

        $this->assertRefused($this->send('message', ['text' => 'dos hamburguesas']), 'unavailable');
        $this->assertSame(0, $this->db->table('sales_agent_orders')->where('sales_agent_order_id >', $this->maxOrderId)->countAllResults());
        $this->assertSame(0, (int) $this->lastMessage()['sales_agent_order_id']);
    }

    /**
     * The row is written BEFORE the model is called, so the limits count a call in flight; once the
     * model answered, the same row is filed under the order it opened and completed.
     */
    public function testTheRowIsWrittenBeforeTheModelIsCalledAndCompletedAfter(): void
    {
        $seen   = new ArrayObject();
        $before = model(Sales_agent_message::class, false)->count_today();

        Services::injectMock('sales_agent_ai_client', new class ($seen) implements Ai_client_interface {
            public function __construct(private readonly ArrayObject $seen)
            {
            }

            public function complete(array $system, string $user, array $schema): array
            {
                $this->seen['count_today'] = model(Sales_agent_message::class, false)->count_today();

                return ['data' => ['operations' => [], 'message' => ''], 'stop_reason' => 'end_turn', 'model' => 'doble', 'input_tokens' => 1, 'cached_tokens' => 0, 'output_tokens' => 1, 'ms' => 1];
            }
        });

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertTrue($json['ok']);
        $this->assertSame($before + 1, $seen['count_today'] ?? null, 'The message counted while the model was answering.');
        $this->assertSame(1, $this->newMessages(), 'One row, completed: not a second one.');

        $row = $this->lastMessage();
        $this->assertSame((int) $json['state']['order_id'], (int) $row['sales_agent_order_id'], 'Filed under the order it opened.');
        $this->assertSame(1, (int) $row['seq'], 'First of its order.');
        $this->assertSame('doble', $row['model']);
    }

    /**
     * The message being answered is already in the table when the model is called: it goes as the
     * utterance, never also as its own history.
     */
    public function testTheMessageBeingAnsweredIsNotItsOwnHistory(): void
    {
        $this->openOrderWithABurger();

        $this->send('message', ['text' => 'y nada más carril E']);

        $this->assertSame(1, substr_count($this->ai->users[1], 'y nada más carril E'));
        $this->assertStringContainsString('una hamburguesa', $this->ai->users[1]);
    }

    /**
     * A spoken command reached the speech to text provider: it is logged, under the order it acts on,
     * and under none when there is no order.
     */
    public function testAVoiceCommandIsLoggedWithOrWithoutAnOrder(): void
    {
        $this->speak('cancelar');
        $json = $this->send('message');

        $this->assertTrue($json['ok']);
        $this->assertSame('cancel', $json['command']);
        $row = $this->lastMessage();
        $this->assertSame('cancelar', $row['utterance']);
        $this->assertSame(0, (int) $row['sales_agent_order_id']);

        // The next message is typed: the recording is no longer in the request.
        service('superglobals')->setFilesArray([]);
        $order_id = $this->openOrderWithABurger();
        $this->speak('¡Aprobar!');
        $this->send('message');

        $row = $this->lastMessage();
        $this->assertSame('voice', $row['channel']);
        $this->assertSame($order_id, (int) $row['sales_agent_order_id']);
        $this->assertSame(1, $this->ai->calls, 'Only the message that built the order reached the model.');
    }

    // ---------------------------------------------------------------------------------------------
    // One message in flight per seller
    // ---------------------------------------------------------------------------------------------

    /**
     * With the session closed, nothing else stops one seller's parallel requests from all passing the
     * limits before any of them is counted: while one message is in flight, the next is `throttled`.
     * The other request is played by a second database connection holding the same lock.
     */
    public function testASecondMessageWhileOneIsInFlightIsThrottled(): void
    {
        $other = $this->holdLock(1);

        try {
            $json = $this->send('message', ['text' => 'dos hamburguesas']);
        } finally {
            $this->releaseLock($other, 1);
        }

        $this->assertRefused($json, 'throttled', lang('Sales_agent.controller_throttled'));
        $this->assertSame(0, $this->ai->calls);
        $this->assertSame(0, $this->newMessages());

        $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok'], 'Released, it goes through.');
    }

    /**
     * The lock is one seller's in one business: another employee, or the same id in another business,
     * is not held up.
     */
    public function testTheLockIsThisEmployeesInThisBusiness(): void
    {
        $name = Sales_agent::lock_name(7);

        $this->assertStringContainsString(substr(hash('sha256', (string) db_connect()->getDatabase()), 0, 16), $name);
        $this->assertStringEndsWith('_7', $name);
        $this->assertNotSame($name, Sales_agent::lock_name(8));
        $this->assertLessThanOrEqual(64, strlen(Sales_agent::lock_name(2_147_483_647)), 'MySQL refuses longer lock names.');

        $other = $this->holdLock(2);

        try {
            $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok'], 'Employee 2 does not hold up employee 1.');
        } finally {
            $this->releaseLock($other, 2);
        }
    }

    public function testTheLockIsReleasedAfterASuccessAndAfterAFailure(): void
    {
        $this->assertTrue($this->send('message', ['text' => 'dos hamburguesas'])['ok']);
        $this->assertLockIsFree(1);

        $this->ai->queue[] = new Ai_client_exception('sin red');
        $this->assertRefused($this->send('message', ['text' => 'dos hamburguesas']), 'unavailable');
        $this->assertLockIsFree(1);

        $this->assertRefused($this->send('message', ['text' => '']), 'empty');
        $this->assertLockIsFree(1);
    }

    public function testARecordingIsTranscribedAndInterpreted(): void
    {
        $burger = $this->item('Hamburguesa carril E', '18000.00');
        $this->trustUploads();
        $path              = $this->upload(self::OGG_HEADER);
        $stt               = $this->stt('dos hamburguesas carril E');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $burger, 'quantity' => '2', 'heard' => 'dos hamburguesas']], 'message' => ''];

        $json = $this->send('message');

        $this->assertTrue($json['ok']);
        $this->assertSame('dos hamburguesas carril E', $json['heard']);
        $this->assertContains('Hamburguesa carril E', $stt->calls[0]['hints'], 'The menu names go as vocabulary.');
        $this->assertFileDoesNotExist($path);
        $this->assertSame(1, $this->ai->calls);

        $row = $this->lastMessage();
        $this->assertSame('voice', $row['channel']);
        $this->assertSame('doble', $row['stt_provider']);
        $this->assertSame(4, (int) $row['stt_ms']);
    }

    public function testTheSimulatedSpeechToTextWorksEndToEnd(): void
    {
        $this->item('Hamburguesa carril E', '18000.00');
        $this->trustUploads();
        $this->upload(self::OGG_HEADER);
        Services::injectMock('sales_agent_speech_to_text', new Speech_to_text_fake());

        $json = $this->send('message');

        $this->assertTrue($json['ok']);
        $this->assertStringStartsWith('dos ', $json['heard']);
        $this->assertSame(1, $this->ai->calls);
    }

    public function testSayingApproveDoesNotCallTheModelAndReturnsTheOrder(): void
    {
        $order_id = $this->openOrderWithABurger();
        $this->speak('¡Aprobar!');

        $json = $this->send('message');

        $this->assertTrue($json['ok']);
        $this->assertSame('approve', $json['command']);
        $this->assertSame($order_id, (int) $json['state']['order_id']);
        $this->assertSame(1, $this->ai->calls, 'Only the first message, which built the order, reached the model.');
        $this->assertSame('open', $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order_id)->get()->getRow()->status, 'Approving is the panel\'s form, not this request.');
    }

    public function testSayingCancelCancelsWithoutTheModel(): void
    {
        $order_id = $this->openOrderWithABurger();
        $this->speak('cancelar');

        $json = $this->send('message');

        $this->assertTrue($json['ok']);
        $this->assertSame('cancel', $json['command']);
        $this->assertNull($json['state']);
        $this->assertSame(1, $this->ai->calls);
        $this->assertSame('cancelled', $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order_id)->get()->getRow()->status);
    }

    public function testApproveInsideASentenceGoesToTheModel(): void
    {
        $this->openOrderWithABurger();
        $this->speak('aprobar y agrega un agua');

        $json = $this->send('message');

        $this->assertNull($json['command']);
        $this->assertSame(2, $this->ai->calls);
    }

    public function testChoosingACandidateSendsAnEmptyQuantity(): void
    {
        $small             = $this->item('Papas pequeñas carril E', '6000.00');
        $large             = $this->item('Papas grandes carril E', '9000.00');
        $this->ai->queue[] = ['operations' => [['op' => 'ask_choice', 'heard' => 'papas', 'quantity' => '1', 'candidate_item_ids' => [$small, $large]]], 'message' => ''];
        $state             = $this->send('message', ['text' => 'unas papas'])['state'];
        $this->assertCount(1, $state['questions']);
        $this->assertFalse($state['can_apply']);

        $json = $this->send('answer', ['question_id' => (string) $state['questions'][0]['question_id'], 'item_id' => (string) $large, 'quantity' => '']);

        $this->assertTrue($json['ok'], (string) $json['message']);
        $this->assertSame([], $json['state']['questions']);
        $this->assertSame($large, (int) $json['state']['lines'][0]['item_id']);
        $this->assertSame(1, $this->ai->calls, 'Answering never calls the model.');
    }

    public function testSkippingAQuestionSendsBothEmpty(): void
    {
        $this->ai->queue[] = ['operations' => [['op' => 'not_found', 'heard' => 'pizza hawaiana']], 'message' => ''];
        $state             = $this->send('message', ['text' => 'una pizza hawaiana'])['state'];

        $json = $this->send('answer', ['question_id' => (string) $state['questions'][0]['question_id'], 'item_id' => '', 'quantity' => '']);

        $this->assertTrue($json['ok']);
        $this->assertSame([], $json['state']['questions']);
    }

    public function testAWeightAnswerIsReadLikeTheRegisterReadsIt(): void
    {
        $cheese            = $this->item('Queso carril E', '20000.00', 'kg');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $cheese, 'quantity' => null, 'heard' => 'queso']], 'message' => ''];
        $state             = $this->send('message', ['text' => 'queso'])['state'];
        $this->assertSame('weight', $state['questions'][0]['kind']);

        $bad = $this->send('answer', ['question_id' => (string) $state['questions'][0]['question_id'], 'item_id' => '', 'quantity' => 'medio']);
        $this->assertRefused($bad, 'bad_quantity');
        $this->assertNotNull($bad['state'], 'The order comes back so the panel can redraw it.');

        $json = $this->send('answer', ['question_id' => (string) $state['questions'][0]['question_id'], 'item_id' => '', 'quantity' => '0,735']);

        $this->assertTrue($json['ok']);
        $this->assertEqualsWithDelta(0.735, (float) $this->lines((int) $state['order_id'])[0]['quantity'], 0.0001);
    }

    /**
     * «0,735» typed by the seller is 0.735, never 735: the register's reading, not parse_decimals().
     */
    public function testEditingAWeightLineWithACommaIsReadAsADecimal(): void
    {
        $cheese            = $this->item('Queso carril E', '20000.00', 'kg');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $cheese, 'quantity' => '0.5', 'heard' => 'medio de queso']], 'message' => ''];
        $state             = $this->send('message', ['text' => 'medio de queso'])['state'];
        $line_id           = (int) $state['lines'][0]['line_id'];

        $json = $this->send('edit', ['line_id' => (string) $line_id, 'quantity' => '0,735']);

        $this->assertTrue($json['ok'], (string) $json['message']);
        $this->assertEqualsWithDelta(0.735, (float) $this->lines((int) $state['order_id'])[0]['quantity'], 0.0001);

        $this->send('edit', ['line_id' => (string) $line_id, 'quantity' => '0.8']);
        $this->assertEqualsWithDelta(0.8, (float) $this->lines((int) $state['order_id'])[0]['quantity'], 0.0001);
    }

    public function testEditingToZeroRemovesTheLine(): void
    {
        $order_id = $this->openOrderWithABurger();
        $line_id  = (int) $this->lines($order_id)[0]['sales_agent_order_line_id'];

        $json = $this->send('edit', ['line_id' => (string) $line_id, 'quantity' => '0']);

        $this->assertTrue($json['ok']);
        $this->assertSame([], $this->lines($order_id));
    }

    public function testAnUnreadableQuantityIsRefusedAndNothingChanges(): void
    {
        $order_id = $this->openOrderWithABurger();
        $before   = $this->lines($order_id);

        foreach (['dos', '-1', '1.2.3', '', '7702001002344'] as $quantity) {
            $this->assertRefused($this->send('edit', ['line_id' => (string) $before[0]['sales_agent_order_line_id'], 'quantity' => $quantity]), 'bad_quantity');
        }

        $this->assertSame($before, $this->lines($order_id));
    }

    /**
     * A product sold by the unit cannot take a fraction: the order refuses it with `bad_quantity`, and
     * the seller is told the quantity is not valid, not just "rejected".
     */
    public function testAFractionOfAProductSoldByTheUnitIsABadQuantity(): void
    {
        $order_id = $this->openOrderWithABurger();
        $before   = $this->lines($order_id);

        $json = $this->send('edit', ['line_id' => (string) $before[0]['sales_agent_order_line_id'], 'quantity' => '1,5']);

        $this->assertRefused($json, 'bad_quantity', lang('Sales_agent.controller_bad_quantity'));
        $this->assertNotNull($json['state'], 'The order comes back so the panel can redraw it.');
        $this->assertSame($before, $this->lines($order_id));
    }

    /**
     * The seller approved between the panel's read and this edit: the order is being loaded
     * (`applying`) and the edit is refused as `not_open`, with its own words.
     */
    public function testAnEditWhileTheOrderIsBeingLoadedIsNotOpen(): void
    {
        $order_id = $this->openOrderWithABurger();
        $before   = $this->lines($order_id);
        $this->approveJustBeforeWriting();

        $json = $this->send('edit', ['line_id' => (string) $before[0]['sales_agent_order_line_id'], 'quantity' => '3']);

        $this->assertRefused($json, 'not_open', lang('Sales_agent.controller_not_open'));
        $this->assertSame($before, $this->lines($order_id));
        $this->assertSame(Sales_agent_order::STATUS_APPLYING, $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order_id)->get()->getRow()->status);
    }

    /**
     * Same race for a dictated message: the model's lines are all thrown away (`not_open`), and the
     * message says so in the same words, not the model's.
     */
    public function testAMessageWhileTheOrderIsBeingLoadedSaysSo(): void
    {
        $order_id = $this->openOrderWithABurger();
        $before   = $this->lines($order_id);
        $burger   = (int) $before[0]['item_id'];
        $this->approveJustBeforeWriting();
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $burger, 'quantity' => '2', 'heard' => 'dos más']], 'message' => 'Listo, agregué dos.'];

        $json = $this->send('message', ['text' => 'dos hamburguesas más']);

        $this->assertSame(lang('Sales_agent.controller_not_open'), $json['message']);
        $this->assertSame($before, $this->lines($order_id));
        $this->assertStringContainsString('not_open', (string) $this->lastMessage()['rejected_ops']);
    }

    public function testCancelClosesTheOrder(): void
    {
        $order_id = $this->openOrderWithABurger();

        $json = $this->send('cancel');

        $this->assertTrue($json['ok']);
        $this->assertNull($json['state']);
        $this->assertSame('cancelled', $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $order_id)->get()->getRow()->status);
        $this->assertTrue($this->send('cancel')['ok'], 'Cancelling again is harmless.');
    }

    /**
     * An order is reached only through the token of the session that opened it: a line of somebody
     * else's order cannot be changed, with or without an order of one's own.
     */
    public function testAnOrderOfAnotherSessionIsRefused(): void
    {
        $burger  = $this->item('Hamburguesa carril E', '18000.00');
        $foreign = model(Sales_agent_order::class)->create_open(1, hash('sha256', 'otra-sesion'), null);
        $line_id = model(Sales_agent_order_line::class)->add_line($foreign, $burger, '1', '18000.00', 'una');

        $this->assertRefused($this->send('edit', ['line_id' => (string) $line_id, 'quantity' => '5']), 'not_found');

        $this->openOrderWithABurger();
        $this->assertRefused($this->send('edit', ['line_id' => (string) $line_id, 'quantity' => '5']), 'rejected');
        $this->send('cancel');

        $this->assertEqualsWithDelta(1.0, (float) $this->lines($foreign)[0]['quantity'], 0.0001);
        $this->assertSame('open', $this->db->table('sales_agent_orders')->where('sales_agent_order_id', $foreign)->get()->getRow()->status);
    }

    public function testWithoutASessionTokenThereIsNoOrder(): void
    {
        $json = $this->send('edit', ['line_id' => '1', 'quantity' => '2'], [Sales_agent_gate::SESSION_TOKEN_KEY => null]);

        $this->assertRefused($json, 'not_found');
    }

    public function testRedactionCutsTheUsualKeyShapes(): void
    {
        $this->assertSame('x [redacted] y', Sales_agent::redact('x sk-ant-api03-AbC_dEf-123 y'));
        $this->assertSame('Authorization: [redacted]', Sales_agent::redact('Authorization: Bearer abcdefghijkl'));
        $this->assertSame('nada que ocultar', Sales_agent::redact('nada que ocultar'));
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------

    /**
     * A POST from the register as employee 1, in a plain sale, with a known session token. The session
     * is re-armed on every call: FeatureTestTrait overwrites $_SESSION on each request, and an anonymous
     * one ends the process with a real exit().
     *
     * @param array<string, string> $post
     * @param array<string, mixed>  $session
     *
     * @return array<string, mixed>
     */
    private function send(string $action, array $post = [], array $session = []): array
    {
        $_SESSION = array_merge([
            'person_id'                         => 1,
            'menu_group'                        => 'home',
            'sales_mode'                        => 'sale',
            'sales_location'                    => 1,
            Sales_agent_gate::SESSION_TOKEN_KEY => self::TOKEN,
        ], $session);
        $this->withSession($_SESSION);

        $response = $this->post('sales_agent/' . $action, $post);
        $response->assertStatus(200);

        $json = json_decode((string) $response->getJSON(), true);
        $this->assertIsArray($json, 'The controller always answers JSON.');
        $this->assertIsBool($json['ok'] ?? null);

        return $json;
    }

    /**
     * @param array<string, mixed> $json
     */
    private function assertRefused(array $json, string $error, ?string $message = null): void
    {
        $this->assertFalse($json['ok']);
        $this->assertSame($error, $json['error']);
        $this->assertNotSame('', (string) $json['message']);
        $this->assertArrayHasKey('state', $json);

        if ($message !== null) {
            $this->assertSame($message, $json['message']);
        }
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
     * Puts a file where PHP puts an upload, under the field the panel uses.
     */
    private function upload(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'agente_e');
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;

        // Through the Superglobals service: FileCollection reads uploads from there, not from $_FILES.
        service('superglobals')->setFilesArray(['audio' => ['name' => 'order.ogg', 'type' => 'audio/ogg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)]]);

        return $path;
    }

    /**
     * The voice library with its one untestable check (is_uploaded_file) answered yes; optionally a size
     * on disk, to reach the limit without writing a megabyte.
     */
    private function trustUploads(?int $size = null): void
    {
        Factories::injectMock('libraries', Sales_agent_voice::class, new class ($size) extends Sales_agent_voice {
            public function __construct(private readonly ?int $forced_size)
            {
            }

            protected function is_genuine_upload(UploadedFile $file): bool
            {
                return $file->getError() === UPLOAD_ERR_OK;
            }

            protected function size_of(string $path): int
            {
                return $this->forced_size ?? parent::size_of($path);
            }
        });
    }

    /**
     * A speech to text double that answers $answer (or throws it) and keeps what it was asked.
     */
    private function stt(string|Throwable $answer): object
    {
        $double = new class ($answer) implements Speech_to_text_interface {
            /**
             * @var list<array{exists:bool, mime:string, language:string, hints:array}>
             */
            public array $calls = [];

            public function __construct(private readonly string|Throwable $answer)
            {
            }

            public function transcribe(string $audio_path, string $mime, string $language, array $hints): array
            {
                $this->calls[] = ['exists' => is_file($audio_path), 'mime' => $mime, 'language' => $language, 'hints' => $hints];

                if ($this->answer instanceof Throwable) {
                    throw $this->answer;
                }

                return ['text' => $this->answer, 'provider' => 'doble', 'ms' => 4];
            }
        };

        Services::injectMock('sales_agent_speech_to_text', $double);

        return $double;
    }

    /**
     * A sellable item without stock control (no stock warnings in the way), deleted in tearDown.
     */
    private function item(string $name, string $price, string $unit = 'unit'): int
    {
        $this->db->table('items')->insert([
            'name'                  => $name,
            'category'              => 'Test',
            'item_number'           => null,
            'description'           => 'SalesAgentControllerTest',
            'cost_price'            => '1.00',
            'unit_price'            => $price,
            'reorder_level'         => '0',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'item_type'             => ITEM,
            'stock_type'            => HAS_NO_STOCK,
            'deleted'               => 0,
            'unit_of_measure'       => $unit,
        ]);

        $id            = (int) $this->db->insertID();
        $this->items[] = $id;

        return $id;
    }

    /**
     * An open order of this session with one burger, built through the controller. Returns its id.
     */
    private function openOrderWithABurger(): int
    {
        $burger            = $this->item('Hamburguesa carril E', '18000.00');
        $this->ai->queue[] = ['operations' => [['op' => 'add', 'item_id' => $burger, 'quantity' => '1', 'heard' => 'una hamburguesa']], 'message' => ''];
        $json              = $this->send('message', ['text' => 'una hamburguesa']);
        $this->assertTrue($json['ok'], (string) ($json['message'] ?? ''));

        return (int) $json['state']['order_id'];
    }

    /**
     * The next message is a recording that the simulated speech to text hears as $transcript.
     */
    private function speak(string $transcript): void
    {
        $this->setEnv('SALES_AGENT_FAKE_TRANSCRIPT', $transcript);
        $this->trustUploads();
        $this->upload(self::OGG_HEADER);
        Services::injectMock('sales_agent_speech_to_text', new Speech_to_text_fake());
    }

    /**
     * @return list<array>
     */
    private function lines(int $order_id): array
    {
        return $this->db->table('sales_agent_order_lines')->where('sales_agent_order_id', $order_id)->orderBy('sales_agent_order_line_id')->get()->getResultArray();
    }

    /**
     * $count rows of $employee_id, $seconds_ago old, outside any order. Deleted in tearDown (id above
     * what existed at setUp).
     */
    private function logRows(int $employee_id, int $count, int $seconds_ago): void
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'sales_agent_order_id' => 0,
                'employee_id'          => $employee_id,
                'seq'                  => 1,
                'channel'              => 'text',
                'utterance'            => 'fila de prueba',
                'created_at'           => date('Y-m-d H:i:s', time() - $seconds_ago),
            ];
        }

        $this->db->table('sales_agent_messages')->insertBatch($rows);
    }

    /**
     * The approval wins the race: the order turns `applying` right after the controller found it open,
     * just before the change is written. The real Sales_agent_orders does the rest.
     */
    private function approveJustBeforeWriting(): void
    {
        Factories::injectMock('libraries', Sales_agent_orders::class, new class () extends Sales_agent_orders {
            public function set_line_quantity(int $order_id, int $line_id, string $quantity): bool
            {
                $this->to_applying($order_id);

                return parent::set_line_quantity($order_id, $line_id, $quantity);
            }

            public function apply_operations(int $order_id, array $operations): array
            {
                $this->to_applying($order_id);

                return parent::apply_operations($order_id, $operations);
            }

            private function to_applying(int $order_id): void
            {
                db_connect()->table('sales_agent_orders')
                    ->where('sales_agent_order_id', $order_id)
                    ->update(['status' => Sales_agent_order::STATUS_APPLYING]);
            }
        });
    }

    private function newMessages(): int
    {
        return $this->db->table('sales_agent_messages')->where('sales_agent_message_id >', $this->maxMessageId)->countAllResults();
    }

    /**
     * Another request of the same seller, played by a second connection that takes the lock.
     */
    private function holdLock(int $employee_id): BaseConnection
    {
        $other = Database::connect(null, false);
        $row   = $other->query('SELECT GET_LOCK(?, 0) AS acquired', [Sales_agent::lock_name($employee_id)])->getRow();
        $this->assertSame(1, (int) $row->acquired);

        return $other;
    }

    private function releaseLock(BaseConnection $other, int $employee_id): void
    {
        $other->query('SELECT RELEASE_LOCK(?)', [Sales_agent::lock_name($employee_id)]);
        $other->close();
    }

    private function assertLockIsFree(int $employee_id): void
    {
        $other = Database::connect(null, false);

        try {
            $free = (int) $other->query('SELECT IS_FREE_LOCK(?) AS free', [Sales_agent::lock_name($employee_id)])->getRow()->free;
            $this->assertSame(1, $free, 'The lock was released.');
        } finally {
            $other->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function lastMessage(): array
    {
        $row = $this->db->table('sales_agent_messages')
            ->where('sales_agent_message_id >', $this->maxMessageId)
            ->orderBy('sales_agent_message_id', 'DESC')
            ->get(1)->getRowArray();
        $this->assertNotNull($row, 'A message row was logged.');

        return $row;
    }
}
