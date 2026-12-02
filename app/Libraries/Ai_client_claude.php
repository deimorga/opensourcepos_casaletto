<?php

namespace App\Libraries;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\Message;
use Anthropic\RequestOptions;
use GuzzleHttp\Client as Guzzle_client;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * The real model, through the official SDK (anthropic-ai/sdk) over Guzzle.
 *
 * What it sends, and why (docs/Tecnico/agente-de-ventas.md section 5.5):
 *  - model from SALES_AGENT_MODEL, claude-haiku-5-5 by default; key from ANTHROPIC_API_KEY;
 *  - effort low and thinking left at the model's default (adaptive): thinking counts against
 *    max_tokens, so max_tokens is a roomy 4000 and the answer is read from the text block found by
 *    type, never by position;
 *  - no temperature, top_p or top_k: current models reject them;
 *  - the system blocks as given, with cache_control ephemeral on the ones marked `cache`;
 *  - the answer as structured output (output_config.format json_schema).
 *
 * The time limit is the HTTP client's, not PHP's: on Linux max_execution_time does not count time
 * blocked on the network, so the only real wall-clock limit is Guzzle's `timeout`, which is the TOTAL
 * time of the transfer (CURLOPT_TIMEOUT_MS with curl; a deadline over the whole transfer in Guzzle's
 * stream handler), connection included. The SDK's own `timeout` option is advisory only (its source
 * says so: "enforced by the caller-supplied transport"), so it is set to the same value but the
 * Guzzle option is the one that counts.
 *
 * No retries (maxRetries 0): the SDK retries twice by default, which would turn 15 s into 45 s. A
 * failure is "agent unavailable" and the seller goes on through the till.
 *
 * Every SDK or transport error leaves as Ai_client_exception with anything that looks like a key
 * redacted. The key is never logged.
 */
class Ai_client_claude implements Ai_client_interface
{
    public const DEFAULT_MODEL           = 'claude-haiku-5-5';
    public const MAX_TOKENS              = 4000;
    public const EFFORT                  = 'low';
    public const TIMEOUT_SECONDS         = 15.0;
    public const CONNECT_TIMEOUT_SECONDS = 5.0;
    public const MAX_RETRIES             = 0;
    private const MAX_ERROR_LENGTH       = 200;

    private ?ClientInterface $transporter;
    private string $api_key;
    private string $model;
    private ?Client $client = null;

    /**
     * Services builds it with no arguments. Tests pass a PSR-18 double as $transporter (no network)
     * and their own key and model.
     */
    public function __construct(?ClientInterface $transporter = null, ?string $api_key = null, ?string $model = null)
    {
        $this->transporter = $transporter;
        $this->api_key     = trim($api_key ?? (string) env('ANTHROPIC_API_KEY', ''));
        $model             = trim($model ?? (string) env('SALES_AGENT_MODEL', ''));
        $this->model       = $model === '' ? self::DEFAULT_MODEL : $model;
    }

    public function complete(array $system, string $user, array $schema): array
    {
        $started = hrtime(true);

        try {
            $message = $this->client()->messages->create(
                maxTokens: self::MAX_TOKENS,
                messages: [['role' => 'user', 'content' => $user]],
                model: $this->model,
                outputConfig: self::output_config($schema),
                system: self::system_blocks($system),
            );
        } catch (Ai_client_exception $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new Ai_client_exception($this->redact(self::describe($e)));
        }

        return $this->map_response($message, (int) ((hrtime(true) - $started) / 1_000_000));
    }

    /**
     * The options of the HTTP client: the TOTAL time limit of the call and a shorter limit to connect.
     */
    public static function http_options(): array
    {
        return [
            'timeout'         => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
        ];
    }

    /**
     * The SDK client, built once. Public so a test can check its options without the network.
     *
     * @throws Ai_client_exception when there is no key
     */
    public function client(): Client
    {
        if ($this->client instanceof Client) {
            return $this->client;
        }

        if ($this->api_key === '') {
            throw new Ai_client_exception('The model has no API key configured.');
        }

        $factory = new HttpFactory();

        try {
            $this->client = new Client(
                apiKey: $this->api_key,
                requestOptions: RequestOptions::with(
                    timeout: self::TIMEOUT_SECONDS,
                    maxRetries: self::MAX_RETRIES,
                    transporter: $this->transporter ?? new Guzzle_client(self::http_options()),
                    uriFactory: $factory,
                    streamFactory: $factory,
                    requestFactory: $factory,
                ),
                // No OpenTelemetry spans: nothing here collects them, and they could carry content.
                openTelemetry: false,
            );
        } catch (Throwable $e) {
            throw new Ai_client_exception($this->redact(self::describe($e)));
        }

        return $this->client;
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @param list<array{text:string, cache:bool}> $system
     */
    public static function system_blocks(array $system): array
    {
        $blocks = [];

        foreach ($system as $block) {
            $param = ['type' => 'text', 'text' => (string) ($block['text'] ?? '')];

            if (! empty($block['cache'])) {
                $param['cacheControl'] = ['type' => 'ephemeral'];
            }

            $blocks[] = $param;
        }

        return $blocks;
    }

    public static function output_config(array $schema): array
    {
        return [
            'effort' => self::EFFORT,
            'format' => ['type' => 'json_schema', 'schema' => $schema],
        ];
    }

    /**
     * The interface's answer from the SDK's message. stop_reason is checked before the content: only a
     * finished turn (end_turn) is read; refusal, max_tokens and the rest come back with data null.
     *
     * Tokens: input_tokens is what was billed as fresh input (uncached input plus what was written to
     * the cache), cached_tokens what was read from the cache, output_tokens the output (thinking
     * included).
     *
     * @throws Ai_client_exception a finished turn whose text is not a JSON object
     */
    public function map_response(Message $message, int $ms): array
    {
        $stop_reason = (string) ($message->stopReason ?? '');
        $usage       = $message->usage;
        $data        = null;

        if ($stop_reason === 'end_turn') {
            $text = null;

            foreach ($message->content as $block) {
                if (($block->type ?? null) === 'text') {
                    $text = (string) $block->text;
                    break;
                }
            }

            $decoded = $text === null ? null : json_decode($text, true);

            if (! is_array($decoded)) {
                throw new Ai_client_exception('The model answer is not the expected JSON.');
            }

            $data = $decoded;
        }

        return [
            'data'          => $data,
            'stop_reason'   => $stop_reason,
            'model'         => (string) $message->model,
            'input_tokens'  => (int) $usage->inputTokens + (int) ($usage->cacheCreationInputTokens ?? 0),
            'cached_tokens' => (int) ($usage->cacheReadInputTokens ?? 0),
            'output_tokens' => (int) $usage->outputTokens,
            'ms'            => $ms,
        ];
    }

    /**
     * Anything that looks like a key, and the configured key itself, replaced; cut to fit the log.
     */
    public function redact(string $text): string
    {
        if ($this->api_key !== '') {
            $text = str_replace($this->api_key, '[redacted]', $text);
        }

        $text = (string) preg_replace('/sk-ant-[A-Za-z0-9_\-]*/', 'sk-ant-[redacted]', $text);
        $text = (string) preg_replace('/(x-api-key|authorization)(["\']?\s*[:=]\s*["\']?)(bearer\s+)?[^\s"\',}]+/i', '$1$2[redacted]', $text);
        // A key that is not of the sk-ant- form still never leaves whole.
        $text = (string) preg_replace('/\b[A-Za-z0-9_\-]{40,}\b/', '[redacted]', $text);

        $text = (string) preg_replace('/\s+/', ' ', $text);

        return mb_substr(trim($text), 0, self::MAX_ERROR_LENGTH);
    }

    /**
     * A short, loggable description: the HTTP status and error type when the API answered, the
     * transport's message when it did not. Never the request.
     */
    private static function describe(Throwable $e): string
    {
        $class = substr((string) strrchr('\\' . $e::class, '\\'), 1);

        if ($e instanceof APIStatusException) {
            return trim(sprintf('Model API %d %s %s', (int) $e->status, $e->getType() ?? $class, $e->getAPIMessage() ?? ''));
        }

        // The SDK wraps the transport's error (a timeout, a refused connection) in its own, whose
        // message is generic: the cause is in the previous one.
        $cause = $e->getPrevious() instanceof Throwable ? ' (' . $e->getPrevious()->getMessage() . ')' : '';

        return trim($class . ': ' . $e->getMessage() . $cause);
    }
}
