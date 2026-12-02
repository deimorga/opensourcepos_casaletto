<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Controllers\Sales_agent;
use App\Libraries\Ai_client_interface;
use App\Libraries\Sales_agent_gate;
use App\Libraries\Sales_agent_voice;
use App\Libraries\Speech_to_text_exception;
use App\Libraries\Speech_to_text_interface;
use App\Models\Sales_agent_message;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Throttle\Throttler;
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
    private const ENV_NAMES = ['ANTHROPIC_API_KEY', 'SALES_AGENT_AI_DRIVER', 'SALES_AGENT_STT_DRIVER', 'SALES_AGENT_FAKE_TRANSCRIPT', 'SALES_AGENT_FAKE_DELAY_MS'];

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
        // A bucket on this test's own in-memory cache (CIUnitTestCase mocks the cache in setUp).
        Services::injectMock('throttler', new Throttler(Services::cache()));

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
        Services::resetSingle('throttler');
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

    public function testTheMinuteLimitStopsTheMessageBeforeTheModel(): void
    {
        $throttler = Services::throttler();

        for ($i = 0; $i < Sales_agent::THROTTLE_CAPACITY; $i++) {
            $throttler->check(Sales_agent::throttle_key(1), Sales_agent::THROTTLE_CAPACITY, Sales_agent::THROTTLE_SECONDS);
        }

        $json = $this->send('message', ['text' => 'dos hamburguesas']);

        $this->assertRefused($json, 'throttled', lang('Sales_agent.controller_throttled'));
        $this->assertSame(0, $this->ai->calls);
    }

    /**
     * The cache has an empty prefix and is shared by every business on the server, where employee ids
     * repeat: the bucket must be this employee's in THIS business.
     */
    public function testTheThrottleKeyCarriesTheBusinessAndTheEmployee(): void
    {
        $key = Sales_agent::throttle_key(7);

        $this->assertStringContainsString(substr(hash('sha256', (string) db_connect()->getDatabase()), 0, 16), $key);
        $this->assertStringEndsWith('_7', $key);
        $this->assertNotSame($key, Sales_agent::throttle_key(8));
        $this->assertDoesNotMatchRegularExpression('/[{}()\/\\\\@:]/', $key, 'The cache refuses these characters in a key.');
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
}
