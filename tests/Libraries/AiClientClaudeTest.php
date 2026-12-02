<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Ai_client_claude;
use App\Libraries\Ai_client_exception;
use App\Libraries\Sales_agent_interpreter;
use CodeIgniter\Test\CIUnitTestCase;
use GuzzleHttp\Client as Guzzle_client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The real client without the network: the official SDK runs for real, but over a PSR-18 double that
 * records the request and answers with a canned response. That checks what goes on the wire (model,
 * effort, schema, cache flag, nothing forbidden), how the answer is read, that nothing is retried, and
 * that a key never leaves in an error.
 *
 * @internal
 */
final class AiClientClaudeTest extends CIUnitTestCase
{
    private const KEY    = 'sk-ant-api03-TESTKEYTESTKEYTESTKEY-0123456789';
    private const SYSTEM = [
        ['text' => 'instrucciones', 'cache' => false],
        ['text' => "Carta del negocio.\n10|Hamburguesa clásica|Comidas|18000.00||H1", 'cache' => true],
    ];

    public function testTheRequestCarriesWhatTheDesignSaysAndNothingElse(): void
    {
        $transport = new Recording_transport([$this->message('end_turn', [$this->text('{"operations":[],"message":""}')])]);
        $client    = new Ai_client_claude($transport, self::KEY, '');

        $client->complete(self::SYSTEM, 'lo que dijo el vendedor', Sales_agent_interpreter::schema());

        $this->assertCount(1, $transport->requests);
        $request = $transport->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/v1/messages', (string) $request->getUri());

        $body = json_decode((string) $request->getBody(), true);

        $this->assertSame(Ai_client_claude::DEFAULT_MODEL, $body['model'], 'An empty model falls back to the default.');
        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertSame(4000, $body['max_tokens']);
        $this->assertSame([['role' => 'user', 'content' => 'lo que dijo el vendedor']], $body['messages']);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        // The schema travels as written: the SDK does not rename additionalProperties or anything inside it.
        $this->assertSame(
            json_decode((string) json_encode(Sales_agent_interpreter::schema()), true),
            $body['output_config']['format']['schema'],
        );

        $this->assertSame([
            ['type' => 'text', 'text' => 'instrucciones'],
            ['type' => 'text', 'text' => self::SYSTEM[1]['text'], 'cache_control' => ['type' => 'ephemeral']],
        ], $body['system']);

        foreach (['temperature', 'top_p', 'top_k', 'thinking', 'tools', 'tool_choice'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $body, "{$forbidden} must not be sent.");
        }
    }

    public function testTheModelComesFromTheArgumentWhenGiven(): void
    {
        $transport = new Recording_transport([$this->message('end_turn', [$this->text('{"operations":[],"message":""}')])]);

        (new Ai_client_claude($transport, self::KEY, 'claude-sonnet-5-5'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());

        $this->assertSame('claude-sonnet-5-5', json_decode((string) $transport->requests[0]->getBody(), true)['model']);
    }

    public function testTheAnswerIsReadFromTheTextBlockAfterAThinkingBlock(): void
    {
        $json      = '{"operations":[{"op":"add","item_id":10,"quantity":"2","heard":"dos clásicas"}],"message":""}';
        $transport = new Recording_transport([$this->message('end_turn', [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            $this->text($json),
        ], ['input_tokens' => 120, 'output_tokens' => 80, 'cache_creation_input_tokens' => 50, 'cache_read_input_tokens' => 3000])]);

        $result = (new Ai_client_claude($transport, self::KEY, 'claude-haiku-5-5'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());

        $this->assertSame(json_decode($json, true), $result['data']);
        $this->assertSame('end_turn', $result['stop_reason']);
        $this->assertSame('claude-haiku-5-5', $result['model']);
        $this->assertSame(170, $result['input_tokens'], 'Fresh input: uncached plus what was written to the cache.');
        $this->assertSame(3000, $result['cached_tokens']);
        $this->assertSame(80, $result['output_tokens']);
        $this->assertIsInt($result['ms']);
        $this->assertGreaterThanOrEqual(0, $result['ms']);
    }

    public function testARefusalOrACutAnswerComesBackWithoutData(): void
    {
        foreach (['refusal', 'max_tokens'] as $stop) {
            $transport = new Recording_transport([$this->message($stop, $stop === 'max_tokens' ? [['type' => 'thinking', 'thinking' => '', 'signature' => 's']] : [])]);

            $result = (new Ai_client_claude($transport, self::KEY, 'm'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());

            $this->assertNull($result['data'], $stop);
            $this->assertSame($stop, $result['stop_reason']);
        }
    }

    public function testAFinishedTurnWithoutJsonIsAnError(): void
    {
        $transport = new Recording_transport([$this->message('end_turn', [$this->text('no es json')])]);

        $this->expectException(Ai_client_exception::class);

        (new Ai_client_claude($transport, self::KEY, 'm'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());
    }

    public function testAnApiErrorIsNotRetriedAndLeavesRedacted(): void
    {
        $transport = new Recording_transport([
            new Response(529, ['Content-Type' => 'application/json'], (string) json_encode([
                'type'  => 'error',
                'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded for ' . self::KEY],
            ])),
            $this->message('end_turn', [$this->text('{"operations":[],"message":""}')]),
        ]);

        try {
            (new Ai_client_claude($transport, self::KEY, 'm'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());
            $this->fail('A 529 must throw.');
        } catch (Ai_client_exception $e) {
            $this->assertStringContainsString('529', $e->getMessage());
            $this->assertStringContainsString('overloaded_error', $e->getMessage());
            $this->assertStringNotContainsString('TESTKEY', $e->getMessage());
            $this->assertLessThanOrEqual(200, mb_strlen($e->getMessage()));
        }

        $this->assertCount(1, $transport->requests, 'No retry: the SDK default of 2 would turn 15 s into 45 s.');
    }

    public function testATransportFailureIsNotRetriedAndLeavesRedacted(): void
    {
        $transport = new Recording_transport([
            static fn (RequestInterface $request) => throw new ConnectException('cURL error 28: Operation timed out; x-api-key: ' . self::KEY, $request),
        ]);

        try {
            (new Ai_client_claude($transport, self::KEY, 'm'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());
            $this->fail('A transport failure must throw.');
        } catch (Ai_client_exception $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
            $this->assertStringNotContainsString('TESTKEY', $e->getMessage());
        }

        $this->assertCount(1, $transport->requests);
    }

    public function testWithoutAKeyItThrowsBeforeAnyRequest(): void
    {
        $transport = new Recording_transport([]);

        try {
            (new Ai_client_claude($transport, '', 'm'))->complete(self::SYSTEM, 'x', Sales_agent_interpreter::schema());
            $this->fail('No key must throw.');
        } catch (Ai_client_exception $e) {
            $this->assertStringContainsString('key', $e->getMessage());
        }

        $this->assertCount(0, $transport->requests);
    }

    public function testTheClientIsBuiltWithNoRetriesAndAFifteenSecondTotalTimeout(): void
    {
        $this->assertSame(['timeout' => 15.0, 'connect_timeout' => 5.0], Ai_client_claude::http_options());

        // Without a double, the transport is Guzzle with those options: its `timeout` is the total time.
        $client  = new Ai_client_claude(null, self::KEY, 'm');
        $options = $client->client()->mergedOptions(null);

        $this->assertSame(0, $options->maxRetries);
        $this->assertSame(15.0, $options->timeout);
        $this->assertInstanceOf(Guzzle_client::class, $options->transporter);
        $this->assertSame(15.0, $options->transporter->getConfig('timeout'));
        $this->assertSame(5.0, $options->transporter->getConfig('connect_timeout'));
    }

    public function testRedactionCoversTheKeyInAnyForm(): void
    {
        $client = new Ai_client_claude(new Recording_transport([]), 'my-own-plain-key', 'm');

        $redacted = $client->redact("auth sk-ant-api03-abc_DEF-123 and my-own-plain-key\nAuthorization: Bearer xyz123 and " . str_repeat('a', 48));

        $this->assertStringNotContainsString('abc_DEF', $redacted);
        $this->assertStringNotContainsString('my-own-plain-key', $redacted);
        $this->assertStringNotContainsString('xyz123', $redacted);
        $this->assertStringNotContainsString(str_repeat('a', 48), $redacted);
        $this->assertStringNotContainsString("\n", $redacted);
    }

    private function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text, 'citations' => null];
    }

    private function message(string $stop_reason, array $content, array $usage = ['input_tokens' => 1, 'output_tokens' => 1]): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id'            => 'msg_test',
            'type'          => 'message',
            'role'          => 'assistant',
            'model'         => 'claude-haiku-5-5',
            'stop_reason'   => $stop_reason,
            'stop_sequence' => null,
            'content'       => $content,
            'usage'         => $usage,
        ]));
    }
}

/**
 * A PSR-18 client that records each request and answers from a queue: a response, or a callable that
 * builds or throws one.
 */
final class Recording_transport implements ClientInterface
{
    /**
     * @var list<RequestInterface>
     */
    public array $requests = [];

    /**
     * @param list<callable|ResponseInterface> $answers
     */
    public function __construct(private array $answers)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $answer           = array_shift($this->answers);

        if ($answer === null) {
            return new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"no answer queued"}}');
        }

        return $answer instanceof ResponseInterface ? $answer : $answer($request);
    }
}
