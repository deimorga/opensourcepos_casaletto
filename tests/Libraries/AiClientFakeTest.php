<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Ai_client_fake;
use App\Libraries\Sales_agent_interpreter;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The simulated model, fed exactly what the interpreter writes (its menu block and its user message),
 * so the two agree on the delimiters. No database: the menu is a fixed list.
 *
 * @internal
 */
final class AiClientFakeTest extends CIUnitTestCase
{
    private const DELAY_ENV = 'SALES_AGENT_FAKE_DELAY_MS';
    private const CATALOG   = [
        ['item_id' => 10, 'name' => 'Hamburguesa clásica', 'category' => 'Comidas', 'unit_price' => '18000.00', 'unit_of_measure' => null, 'item_number' => 'H1'],
        ['item_id' => 11, 'name' => 'Hamburguesa doble', 'category' => 'Comidas', 'unit_price' => '24000.00', 'unit_of_measure' => null, 'item_number' => 'H2'],
        ['item_id' => 12, 'name' => 'Limonada natural', 'category' => 'Bebidas', 'unit_price' => '6000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 13, 'name' => 'Papas', 'category' => 'Acompañantes', 'unit_price' => '5000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 14, 'name' => 'Papas criollas', 'category' => 'Acompañantes', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 15, 'name' => 'Queso campesino', 'category' => 'Quesos', 'unit_price' => '20000.00', 'unit_of_measure' => 'kg', 'item_number' => null],
        ['item_id' => 16, 'name' => 'Jugo de piña', 'category' => 'Bebidas', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 17, 'name' => 'Jugo de mora', 'category' => 'Bebidas', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 18, 'name' => 'Jugo de lulo', 'category' => 'Bebidas', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 19, 'name' => 'Jugo de mango', 'category' => 'Bebidas', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 20, 'name' => 'Jugo de guanábana', 'category' => 'Bebidas', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
        ['item_id' => 21, 'name' => 'Jugo de maracuyá', 'category' => 'Bebidas', 'unit_price' => '7000.00', 'unit_of_measure' => null, 'item_number' => null],
    ];

    /**
     * @var array{putenv: false|string, env: ?string, server: ?string}
     */
    private array $delayBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->delayBefore = [
            'putenv' => getenv(self::DELAY_ENV),
            'env'    => $_ENV[self::DELAY_ENV] ?? null,
            'server' => $_SERVER[self::DELAY_ENV] ?? null,
        ];
        $this->setDelay(null);
    }

    protected function tearDown(): void
    {
        $before = $this->delayBefore;
        putenv($before['putenv'] === false ? self::DELAY_ENV : self::DELAY_ENV . '=' . $before['putenv']);

        if ($before['env'] === null) {
            unset($_ENV[self::DELAY_ENV]);
        } else {
            $_ENV[self::DELAY_ENV] = $before['env'];
        }

        if ($before['server'] === null) {
            unset($_SERVER[self::DELAY_ENV]);
        } else {
            $_SERVER[self::DELAY_ENV] = $before['server'];
        }

        parent::tearDown();
    }

    public function testItAnswersInTheShapeOfARealCall(): void
    {
        $result = $this->ask('una limonada');

        $this->assertSame('end_turn', $result['stop_reason']);
        $this->assertSame('fake', $result['model']);
        $this->assertSame(0, $result['input_tokens']);
        $this->assertSame(0, $result['cached_tokens']);
        $this->assertSame(0, $result['output_tokens']);
        $this->assertIsInt($result['ms']);
        $this->assertSame(['operations', 'message'], array_keys($result['data']));
    }

    public function testOneClearMatchIsAdded(): void
    {
        $this->assertSame(
            [['op' => 'add', 'item_id' => 10, 'quantity' => '2', 'heard' => 'dos clásicas']],
            $this->ask('dos clásicas')['data']['operations'],
        );
    }

    public function testSeveralRequestsInOnePhraseWithDigitsAndWords(): void
    {
        $operations = $this->ask("Dos hamburguesas clásicas y una limonada, 3 jugos de mora\n1,5 queso")['data']['operations'];

        $this->assertSame([
            ['op' => 'add', 'item_id' => 10, 'quantity' => '2', 'heard' => 'Dos hamburguesas clásicas'],
            ['op' => 'add', 'item_id' => 12, 'quantity' => '1', 'heard' => 'una limonada'],
            ['op' => 'add', 'item_id' => 17, 'quantity' => '3', 'heard' => '3 jugos de mora'],
            ['op' => 'add', 'item_id' => 15, 'quantity' => '1.5', 'heard' => '1.5 queso'],
        ], $operations);
    }

    public function testNoQuantitySaidIsNull(): void
    {
        $this->assertNull($this->ask('limonada')['data']['operations'][0]['quantity']);
    }

    public function testAccentsAndCaseDoNotMatter(): void
    {
        $this->assertSame(10, $this->ask('HAMBURGUESA CLASICA')['data']['operations'][0]['item_id']);
        $this->assertSame(20, $this->ask('un jugo de guanabana')['data']['operations'][0]['item_id']);
        $this->assertSame(21, $this->ask('jugo maracuyá')['data']['operations'][0]['item_id']);
    }

    public function testSeveralMatchesAskWithAtMostFiveCandidates(): void
    {
        $operation = $this->ask('tres hamburguesas')['data']['operations'][0];

        $this->assertSame(['op' => 'ask_choice', 'heard' => 'tres hamburguesas', 'quantity' => '3', 'candidate_item_ids' => [10, 11]], $operation);

        // A tie is a tie, even when one name was said whole.
        $this->assertSame([13, 14], $this->ask('papas')['data']['operations'][0]['candidate_item_ids']);

        $juices = $this->ask('un jugo')['data']['operations'][0];
        $this->assertSame('ask_choice', $juices['op']);
        $this->assertSame([16, 17, 18, 19, 20], $juices['candidate_item_ids']);
    }

    public function testNothingMatchingIsNotFound(): void
    {
        $this->assertSame(
            [['op' => 'not_found', 'heard' => 'pizza hawaiana']],
            $this->ask('pizza hawaiana')['data']['operations'],
        );
    }

    public function testRemoveTakesOutTheMatchingLine(): void
    {
        $state = ['lines' => [
            ['line_id' => 7, 'item_id' => 12, 'name' => 'Limonada natural', 'quantity' => '2.000'],
            ['line_id' => 8, 'item_id' => 13, 'name' => 'Papas', 'quantity' => '1'],
        ], 'questions' => []];

        $this->assertSame([['op' => 'remove', 'line_id' => 7]], $this->ask('quita la limonada', $state)['data']['operations']);
        $this->assertSame([['op' => 'remove', 'line_id' => 8]], $this->ask('sin papas', $state)['data']['operations']);

        $missing = $this->ask('quita el queso', $state)['data'];
        $this->assertSame([], $missing['operations']);
        $this->assertStringContainsString('quita el queso', $missing['message']);
    }

    public function testABareNumberAnswersTheOpenChoiceByPosition(): void
    {
        $state = ['lines' => [], 'questions' => [
            ['question_id' => 4, 'kind' => 'choice', 'heard' => 'hamburguesa', 'quantity' => '1', 'candidates' => [['item_id' => 10], ['item_id' => 11]]],
        ]];

        $expected = [['op' => 'answer', 'question_id' => 4, 'item_id' => 11, 'quantity' => null]];

        $this->assertSame($expected, $this->ask('2', $state)['data']['operations']);
        $this->assertSame($expected, $this->ask('la segunda', $state)['data']['operations']);
    }

    public function testOnlyTheNewUtteranceIsRead(): void
    {
        $result = $this->ask('una limonada', null, [['channel' => 'voice', 'utterance' => 'dos clásicas']]);

        $this->assertSame([12], array_column($result['data']['operations'], 'item_id'));
    }

    public function testTheDelayIsHonoured(): void
    {
        $this->setDelay('30');

        $started = hrtime(true);
        $result  = $this->ask('una limonada');
        $elapsed = (hrtime(true) - $started) / 1_000_000;

        $this->assertGreaterThanOrEqual(30, $elapsed);
        $this->assertGreaterThanOrEqual(30, $result['ms']);
    }

    public function testANonsenseDelayIsNoDelay(): void
    {
        $this->setDelay('-500');

        $this->assertLessThan(1000, $this->ask('una limonada')['ms']);
    }

    private function ask(string $utterance, ?array $state = null, array $recent = []): array
    {
        $system = [
            ['text' => Sales_agent_interpreter::instructions(), 'cache' => false],
            ['text' => Sales_agent_interpreter::menu_block(self::CATALOG), 'cache' => true],
        ];

        $user = Sales_agent_interpreter::user_message($state ?? ['lines' => [], 'questions' => []], $recent, $utterance);

        return (new Ai_client_fake())->complete($system, $user, Sales_agent_interpreter::schema());
    }

    private function setDelay(?string $value): void
    {
        if ($value === null) {
            putenv(self::DELAY_ENV);
            unset($_ENV[self::DELAY_ENV], $_SERVER[self::DELAY_ENV]);

            return;
        }

        putenv(self::DELAY_ENV . '=' . $value);
        $_ENV[self::DELAY_ENV]    = $value;
        $_SERVER[self::DELAY_ENV] = $value;
    }
}
