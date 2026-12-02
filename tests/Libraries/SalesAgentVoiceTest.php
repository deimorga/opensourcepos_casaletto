<?php

namespace Tests\Libraries;

use App\Libraries\Sales_agent_voice;
use App\Libraries\Speech_to_text_fake;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Voice on the server: the upload checks, the spoken commands and the simulated transcriber.
 *
 * `UploadedFile::isValid()` calls `is_uploaded_file()`, which is false for any file a test writes, so
 * the voice library keeps that one check in a protected seam and the double below answers true. The
 * rest (error code, size on disk, real MIME type from the content) runs for real on small fixtures.
 *
 * @internal
 */
final class SalesAgentVoiceTest extends CIUnitTestCase
{
    // A 0.1 s mono sine, ~1.8 KB each, made with ffmpeg (libopus). Real container headers, so finfo
    // reports what a browser's recording would report.
    private const WEBM_OPUS = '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';
    private const OGG_OPUS  = 'T2dnUwACAAAAAAAAAACd9YHAAAAAAHswct4BE09wdXNIZWFkAQE4AYA+AAAAAABPZ2dTAAAAAAAAAAAAAJ31gcABAAAAzk9e0QE9T3B1c1RhZ3MMAAAATGF2ZjYxLjcuMTAwAQAAAB0AAABlbmNvZGVyPUxhdmM2MS4xOS4xMDEgbGlib3B1c09nZ1MABPgTAAAAAAAAnfWBwAIAAAB3/y/mB/6aoqCg/zi4tK/h2RVArz1draAq3sdhi6kJKgxndwptsuG2bfzgvLSbuBTMgEObAoTM37eMw2m1rb47wseXgdNBAyCMREIkYYYEGiiOAS3AeRLFjb1ogKu/iwaPZORe3DG/7lgE4EVaDkuXSo3ujZJGo59jV4EQeqokc6uE+N+cSPkoD2pxGq1bIf2lLgV1OqMMm3lbNNHgPufa5vK8TL5buQgvCFjv2JSXsGfo2912vCkDXPIi6wcguQLpSPj0WPratcP7rhUNBFa4qsgFBJpl7ba2vqlWg6KK9ZOQmvd0MZSdO5SqY/0/xSogIri67JP2313nHxl0iZ18ZINssV+fZOZRrbixcppqM2yiN2RLm1Q5YmaAR366Z+ynMlrIt+dq8oSTiYzMl8jr9FMlid29JB0SnQ9CUnu+l6XQusaGKPDpBiosrvjh6Wyb3UpwYxf++a8JtWhztsp0jFYqN/p6SNl00rM4XHzL7006uYUj2LlWlzPw29/XSn07f279pYLONV8e5smgTO7yY40ICLXRrN8xPwg1KzJOZhqQK624sGbxH88sJRHUnD5U7hXtC0XOd5Gh3RTnUD7XIvSpLewe5C1Bgr7+vLCZnMDbX+h0VtlXhTFzzfv53ic7Naq8QN5yVvdcWV5wtoAHjqSN2XUIQ60IVJ0MscTV0wIZBmBb1+NSMCU1RkEuO9ynfOA+SNa8BKyDNF7ou8+gTs/l4qcmVt9BcKiR3CwVKyzNmDg6PjMOTovvzIpln9usDp4Vq624rKe1n1k167F3eSxvl2ef/rOzeOEWNWUTILzmlGyJlkJHThqcAbddTZmVu+Iw0Wwe/jWvr5xWcHZpP/FrfnW5NWixztjw+z+4UVdBxb+zIw3Cso4Cmbt1PW4XlNqhw25/txfDvak6c9qaFGTvd98RIdsoHeBo/+1lrmqI5Azz+fzq7/cTRexebllbtvpDapoTwUxPaT3Yvzzk4FClPFmtuLBOfvPGVYEN7qL27jMnaSYy98N3U5friBHi4R/UM/+Cuj7qbBuFXe1GYgH/WdQERNP58EcSKHcwA+uN9+m1xjZgIq3myS010f9irkuzUWcX9mX4SBXKLJWuqphXSKDDY/lOAhrn/CTxxkeekFVxOBrsYriD2tpGYAMq8+gkLdmyO2CMc7Bgwk347zOUgld5ZlPquRBTnlkOTQU85gGfrbi06ebU/Xte96yqoxPwdXyZHNJgvSheW75FcFR79glHqSlwpIcKZd0KBuKVXfDODNwXkH+29vnLOrJkhMR2oyUyAPzV6tdDn+BzIukrEJq47N3UFNM8eQl4sm3E0xnkP/9tfBkBMjEiw/3Ev9ZWYjd/hB0YNbk873WyohGs+1y62lTN9eioyFLmg1k6GxVPduZReUTLExgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAJP/zjKKHKBIEN/sGnsF1oHgJsoSPWn+2Jp6jm8QBIQLNxmCq7bQ6qgzXt8zGeQyiyC4XV8t';
    private const ENV_KEYS  = ['SALES_AGENT_FAKE_DELAY_MS', 'SALES_AGENT_FAKE_TRANSCRIPT'];

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    /**
     * @var array<string, array{0:false|string, 1:mixed, 2:mixed}>
     */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $this->clearEnv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];

        foreach ($this->savedEnv as $key => [$proc, $env, $server]) {
            $this->clearEnv($key);
            if ($proc !== false) {
                putenv("{$key}={$proc}");
            }
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }

        parent::tearDown();
    }

    private function clearEnv(string $key): void
    {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    private function setEnv(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
    }

    private function voice(): Sales_agent_voice
    {
        return new class () extends Sales_agent_voice {
            protected function is_genuine_upload(UploadedFile $file): bool
            {
                return $file->getError() === UPLOAD_ERR_OK;
            }
        };
    }

    private function make_upload(string $bytes, string $clientName = 'voz.webm', string $clientMime = 'audio/webm', int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'voicetest');
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $clientName, $clientMime, strlen($bytes), $error);
    }

    // ---- accept_upload ----

    public function testAcceptsRealWebmOpus(): void
    {
        $voice  = $this->voice();
        $result = $voice->accept_upload($this->make_upload(base64_decode(self::WEBM_OPUS, true)));

        $this->assertNotNull($result);
        $this->assertContains($result['mime'], ['audio/webm', 'video/webm', 'video/x-matroska', 'audio/x-matroska']);
        $this->assertFileExists($result['path']);
        $this->assertNull($voice->last_error());
    }

    public function testAcceptsRealOggOpus(): void
    {
        $result = $this->voice()->accept_upload($this->make_upload(base64_decode(self::OGG_OPUS, true), 'voz.ogg', 'audio/ogg'));

        $this->assertNotNull($result);
        $this->assertContains($result['mime'], ['audio/ogg', 'application/ogg', 'video/ogg']);
    }

    public function testTheClientsDeclaredTypeAndNameAreIgnored(): void
    {
        // Real ogg content declared as a pdf: the content decides.
        $result = $this->voice()->accept_upload($this->make_upload(base64_decode(self::OGG_OPUS, true), 'factura.pdf', 'application/pdf'));

        $this->assertNotNull($result);
    }

    public function testRejectsTextDisguisedAsWebm(): void
    {
        $voice = $this->voice();

        $this->assertNull($voice->accept_upload($this->make_upload('esto es texto, no audio', 'voz.webm', 'audio/webm')));
        $this->assertSame('bad_audio', $voice->last_error());
    }

    public function testRejectsOversizeAsTooLong(): void
    {
        $voice = $this->voice();
        $bytes = base64_decode(self::OGG_OPUS, true) . str_repeat("\0", Sales_agent_voice::MAX_BYTES);

        $this->assertNull($voice->accept_upload($this->make_upload($bytes, 'voz.ogg', 'audio/ogg')));
        $this->assertSame('too_long', $voice->last_error());
    }

    public function testRejectsEmptyFile(): void
    {
        $voice = $this->voice();

        $this->assertNull($voice->accept_upload($this->make_upload('')));
        $this->assertSame('bad_audio', $voice->last_error());
    }

    public function testRejectsNull(): void
    {
        $voice = $this->voice();

        $this->assertNull($voice->accept_upload(null));
        $this->assertSame('bad_audio', $voice->last_error());
    }

    public function testUploadErrorsMapToTheirReason(): void
    {
        $voice = $this->voice();

        $this->assertNull($voice->accept_upload($this->make_upload('x', 'v.webm', 'audio/webm', UPLOAD_ERR_PARTIAL)));
        $this->assertSame('bad_audio', $voice->last_error());

        $this->assertNull($voice->accept_upload($this->make_upload('x', 'v.webm', 'audio/webm', UPLOAD_ERR_INI_SIZE)));
        $this->assertSame('too_long', $voice->last_error());
    }

    public function testAFileThatIsNotAGenuineUploadIsRejected(): void
    {
        // The real class: is_uploaded_file() is false for a file the test wrote.
        $voice = new Sales_agent_voice();

        $this->assertNull($voice->accept_upload($this->make_upload(base64_decode(self::OGG_OPUS, true), 'voz.ogg', 'audio/ogg')));
        $this->assertSame('bad_audio', $voice->last_error());
    }

    public function testLastErrorIsClearedByASuccessfulCall(): void
    {
        $voice = $this->voice();
        $voice->accept_upload(null);
        $this->assertSame('bad_audio', $voice->last_error());

        $voice->accept_upload($this->make_upload(base64_decode(self::OGG_OPUS, true), 'voz.ogg', 'audio/ogg'));
        $this->assertNull($voice->last_error());
    }

    #[DataProvider('provideCommand')]
    public function testCommand(string $transcript, ?string $expected): void
    {
        $this->assertSame($expected, (new Sales_agent_voice())->command($transcript));
    }

    // ---- command ----

    /**
     * @return iterable<string, array{0:string, 1:?string}>
     */
    public static function provideCommand(): iterable
    {
        foreach (['aprobar', 'aprobado', 'confirmar', 'confirmado'] as $word) {
            yield "{$word}" => [$word, 'approve'];

            yield "{$word} upper" => [mb_strtoupper($word), 'approve'];

            yield "{$word} spaces" => ["  {$word}  ", 'approve'];

            yield "{$word} punctuation" => ['¡' . ucfirst($word) . '!', 'approve'];

            yield "{$word} period" => [ucfirst($word) . '.', 'approve'];
        }

        yield 'cancelar' => ['cancelar', 'cancel'];

        yield 'Cancelar.' => ['Cancelar.', 'cancel'];

        yield '¡CANCELAR!' => ['¡CANCELAR!', 'cancel'];

        yield 'accents on the word' => ['Aprobár', 'approve'];

        yield 'newline' => ["aprobar\n", 'approve'];

        yield 'approve plus order' => ['aprobar y agrega un agua', null];

        yield 'order plus approve' => ['agrega un agua y aprobar', null];

        yield 'cancel with extra' => ['cancelar la cuenta', null];

        yield 'negation' => ['no aprobar', null];

        yield 'comma split' => ['aprobar, y agrega un agua', null];

        yield 'similar word' => ['aprobamos', null];

        yield 'empty' => ['', null];

        yield 'only punctuation' => ['¡!?', null];

        yield 'only spaces' => ['   ', null];

        yield 'plain order' => ['dos cafés y una arepa', null];
    }

    // ---- Speech_to_text_fake ----

    public function testFakeBuildsAPhraseFromTheFirstTwoHints(): void
    {
        $result = (new Speech_to_text_fake())->transcribe('/nope', 'audio/webm', 'es-MX', ['Café', 'Arepa', 'Agua']);

        $this->assertSame('dos Café y una Arepa', $result['text']);
        $this->assertSame('fake', $result['provider']);
        $this->assertIsInt($result['ms']);
    }

    public function testFakeWithOneHintAndWithNone(): void
    {
        $fake = new Speech_to_text_fake();

        $this->assertSame('dos Café', $fake->transcribe('/nope', 'audio/webm', 'es-MX', ['Café'])['text']);
        $this->assertSame('', $fake->transcribe('/nope', 'audio/webm', 'es-MX', [])['text']);
        $this->assertSame('', $fake->transcribe('/nope', 'audio/webm', 'es-MX', ['', '  '])['text']);
    }

    public function testFakeTranscriptFromEnvWins(): void
    {
        $this->setEnv('SALES_AGENT_FAKE_TRANSCRIPT', 'Aprobar');

        $fake = new Speech_to_text_fake();

        $this->assertSame('Aprobar', $fake->transcribe('/nope', 'audio/webm', 'es-MX', ['Café'])['text']);
        $this->assertSame('Aprobar', $fake->transcribe('/nope', 'audio/webm', 'es-MX', [])['text']);
    }

    public function testFakeHonoursTheDelay(): void
    {
        $this->setEnv('SALES_AGENT_FAKE_DELAY_MS', '60');

        $start  = microtime(true);
        $result = (new Speech_to_text_fake())->transcribe('/nope', 'audio/webm', 'es-MX', ['Café']);

        $this->assertGreaterThanOrEqual(0.055, microtime(true) - $start);
        $this->assertGreaterThanOrEqual(55, $result['ms']);
    }

    public function testFakeWithoutDelayIsFast(): void
    {
        $result = (new Speech_to_text_fake())->transcribe('/nope', 'audio/webm', 'es-MX', ['Café']);

        $this->assertLessThan(50, $result['ms']);
    }
}
