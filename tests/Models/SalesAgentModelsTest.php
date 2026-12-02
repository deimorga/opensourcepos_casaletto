<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Sales_agent_message;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;

/**
 * The three tables behind the sales agent: the proposed order, its lines and the log of messages.
 *
 * The rows these tests create are told apart from anybody else's by the session token hash they use,
 * and are deleted afterwards: the test database is shared between files, and `count_today()` counts
 * the whole table, so it is asserted as a difference and never as an absolute number.
 *
 * @internal
 */
final class SalesAgentModelsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const TOKEN       = 'test-sales-agent-models-token-0000000000000000000000000000000000';
    private const OTHER_TOKEN = 'test-sales-agent-models-other-0000000000000000000000000000000000';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Sales_agent_order $orders;
    private Sales_agent_order_line $lines;
    private Sales_agent_message $messages;

    /**
     * @var list<int>
     */
    private array $createdOrders = [];

    /**
     * Rows logged outside any of this file's orders (order 0), deleted by id.
     *
     * @var list<int>
     */
    private array $createdMessages = [];

    /**
     * @var array<string, string>
     */
    private array $configBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->resetDataCache();

        $this->orders   = model(Sales_agent_order::class, false);
        $this->lines    = model(Sales_agent_order_line::class, false);
        $this->messages = model(Sales_agent_message::class, false);

        // The retention tests write app_config, shared between files: saved whole, put back whole.
        $this->configBefore = [];

        foreach ($this->db->table('app_config')->get()->getResultArray() as $row) {
            $this->configBefore[$row['key']] = (string) $row['value'];
        }

        $this->deleteFixtures();
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();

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

    private function setRetention(string $days): void
    {
        $this->db->table('app_config')->replace(['key' => 'sales_agent_retention_days', 'value' => $days]);
        config(OSPOS::class)->update_settings();
    }

    private function age(int $message_id, int $seconds): void
    {
        $this->db->table('sales_agent_messages')
            ->where('sales_agent_message_id', $message_id)
            ->update(['created_at' => date('Y-m-d H:i:s', time() - $seconds)]);
    }

    private function row(int $message_id): ?array
    {
        return $this->db->table('sales_agent_messages')->where('sales_agent_message_id', $message_id)->get()->getRowArray();
    }

    private function deleteFixtures(): void
    {
        $ids = array_column(
            $this->db->table('sales_agent_orders')->select('sales_agent_order_id')->whereIn('session_token_hash', [self::TOKEN, self::OTHER_TOKEN])->get()->getResultArray(),
            'sales_agent_order_id',
        );
        $ids = array_unique(array_merge($ids, $this->createdOrders));

        if ($ids !== []) {
            $this->db->table('sales_agent_messages')->whereIn('sales_agent_order_id', $ids)->delete();
            $this->db->table('sales_agent_order_lines')->whereIn('sales_agent_order_id', $ids)->delete();
            $this->db->table('sales_agent_orders')->whereIn('sales_agent_order_id', $ids)->delete();
        }

        if ($this->createdMessages !== []) {
            $this->db->table('sales_agent_messages')->whereIn('sales_agent_message_id', $this->createdMessages)->delete();
        }

        $this->createdOrders   = [];
        $this->createdMessages = [];
    }

    private function open(string $token = self::TOKEN, ?int $table = null): int
    {
        $id                    = $this->orders->create_open(1, $token, $table);
        $this->createdOrders[] = $id;

        return $id;
    }

    private function ageOrder(int $order_id, int $minutes): void
    {
        $this->db->table('sales_agent_orders')
            ->where('sales_agent_order_id', $order_id)
            ->update(['updated_at' => date('Y-m-d H:i:s', time() - $minutes * 60)]);
    }

    // ---------------------------------------------------------------------------------------------
    // Sales_agent_order
    // ---------------------------------------------------------------------------------------------

    public function testAnOrderIsCreatedOpenWithItsDefaults(): void
    {
        $id    = $this->open(self::TOKEN, 5);
        $order = $this->orders->get_order($id);

        $this->assertNotNull($order);
        $this->assertSame(Sales_agent_order::STATUS_OPEN, $order['status']);
        $this->assertSame(1, (int) $order['employee_id']);
        $this->assertSame(5, (int) $order['dinner_table_id']);
        $this->assertNull($order['sale_id']);
        $this->assertSame(1, (int) $order['next_question_id']);
        $this->assertSame([], $order['pending_questions']);
        $this->assertNull($order['applied_at']);
        $this->assertNotEmpty($order['created_at']);
    }

    public function testAnOrderForNoAccountKeepsTheTableNull(): void
    {
        $order = $this->orders->get_order($this->open());

        $this->assertNull($order['dinner_table_id']);
    }

    public function testAnUnknownOrderIsNull(): void
    {
        $this->assertNull($this->orders->get_order(2147483000));
    }

    public function testGetOpenFindsTheOrderOfThatTokenOnly(): void
    {
        $id = $this->open(self::TOKEN);
        $this->open(self::OTHER_TOKEN);

        $found = $this->orders->get_open(self::TOKEN);

        $this->assertNotNull($found);
        $this->assertSame($id, (int) $found['sales_agent_order_id']);
        $this->assertNull($this->orders->get_open('a-token-nobody-ever-used'));
    }

    public function testGetOpenIgnoresOrdersThatAreNoLongerOpen(): void
    {
        $id = $this->open();
        $this->orders->set_status($id, Sales_agent_order::STATUS_CANCELLED);

        $this->assertNull($this->orders->get_open(self::TOKEN));
    }

    public function testAnOrderIsStillOpenJustInsideTheExpiryWindow(): void
    {
        $id = $this->open();
        $this->ageOrder($id, Sales_agent_order::EXPIRY_MINUTES - 1);

        $this->assertNotNull($this->orders->get_open(self::TOKEN));
    }

    /**
     * The expiry is lazy: there is no job. Asking for the open order is what marks it.
     */
    public function testAnOrderOlderThanTheWindowExpiresWhenAskedFor(): void
    {
        $id = $this->open();
        $this->ageOrder($id, Sales_agent_order::EXPIRY_MINUTES + 1);

        $this->assertNull($this->orders->get_open(self::TOKEN));
        $this->assertSame(Sales_agent_order::STATUS_EXPIRED, $this->orders->get_order($id)['status']);
        $this->assertNull($this->orders->get_open(self::TOKEN), 'And it stays gone.');
    }

    public function testTouchKeepsAnOrderFromExpiring(): void
    {
        $id = $this->open();
        $this->ageOrder($id, Sales_agent_order::EXPIRY_MINUTES + 5);

        $this->orders->touch($id);

        $this->assertNotNull($this->orders->get_open(self::TOKEN));
    }

    public function testQuestionsAreStoredAndComeBackDecoded(): void
    {
        $id        = $this->open();
        $questions = [
            ['question_id' => 2, 'kind' => 'choice', 'heard' => 'papas', 'quantity' => '1', 'candidate_item_ids' => [41, 42]],
            ['question_id' => 3, 'kind' => 'not_found', 'heard' => 'piña colada', 'quantity' => '1'],
        ];

        $this->orders->save_questions($id, $questions, 4);

        $order = $this->orders->get_order($id);

        $this->assertSame($questions, $order['pending_questions']);
        $this->assertSame(4, (int) $order['next_question_id']);
    }

    public function testSavingNoQuestionsClearsThem(): void
    {
        $id = $this->open();
        $this->orders->save_questions($id, [['question_id' => 1, 'kind' => 'not_found', 'heard' => 'x', 'quantity' => '1']], 2);

        $this->orders->save_questions($id, [], 2);

        $this->assertSame([], $this->orders->get_order($id)['pending_questions']);
    }

    public function testSetStatusWritesOnlyTheAllowedExtras(): void
    {
        $id = $this->open();

        $this->orders->set_status($id, Sales_agent_order::STATUS_APPLIED, [
            'approved_via' => 'voice',
            'applied_at'   => '2026-12-02 10:00:00',
            'sale_id'      => 77,
            'employee_id'  => 999,
        ]);

        $order = $this->orders->get_order($id);

        $this->assertSame(Sales_agent_order::STATUS_APPLIED, $order['status']);
        $this->assertSame('voice', $order['approved_via']);
        $this->assertSame('2026-12-02 10:00:00', $order['applied_at']);
        $this->assertSame(77, (int) $order['sale_id']);
        $this->assertSame(1, (int) $order['employee_id'], 'Who owns the order is not an extra.');
    }

    // ---------------------------------------------------------------------------------------------
    // Sales_agent_order_line
    // ---------------------------------------------------------------------------------------------

    public function testLinesComeBackInTheOrderTheyWereAdded(): void
    {
        $id = $this->open();
        $a  = $this->lines->add_line($id, 10, '2', '18000.00', 'dos clásicas');
        $b  = $this->lines->add_line($id, 11, '0.350', '52000.00', 'queso');

        $lines = $this->lines->get_lines($id);

        $this->assertCount(2, $lines);
        $this->assertSame([$a, $b], array_map(static fn (array $l): int => (int) $l['sales_agent_order_line_id'], $lines));
        $this->assertSame('2.000', $lines[0]['quantity']);
        $this->assertSame('0.350', $lines[1]['quantity']);
        $this->assertSame('52000.00', $lines[1]['unit_price_shown']);
        $this->assertSame('dos clásicas', $lines[0]['heard']);
    }

    public function testLinesOfOtherOrdersAreNotMixedIn(): void
    {
        $mine  = $this->open(self::TOKEN);
        $other = $this->open(self::OTHER_TOKEN);
        $this->lines->add_line($mine, 10, '1', '1.00', 'a');
        $this->lines->add_line($other, 11, '1', '1.00', 'b');

        $this->assertCount(1, $this->lines->get_lines($mine));
        $this->assertSame([], $this->lines->get_lines(2147483000));
    }

    public function testWhatWasHeardIsCutToTheColumn(): void
    {
        $id = $this->open();
        $this->lines->add_line($id, 10, '1', '1.00', str_repeat('ñ', 300));

        $this->assertSame(255, mb_strlen($this->lines->get_lines($id)[0]['heard']));
    }

    public function testQuantityAndPriceCanBeChanged(): void
    {
        $id   = $this->open();
        $line = $this->lines->add_line($id, 10, '1', '10.00', 'x');

        $this->assertTrue($this->lines->set_quantity($id, $line, '3'));
        $this->assertTrue($this->lines->set_price_shown($id, $line, '12.50'));

        $row = $this->lines->get_lines($id)[0];
        $this->assertSame('3.000', $row['quantity']);
        $this->assertSame('12.50', $row['unit_price_shown']);
    }

    public function testWritingTheSameValueAgainIsStillSuccess(): void
    {
        $id   = $this->open();
        $line = $this->lines->add_line($id, 10, '1', '10.00', 'x');

        $this->assertTrue($this->lines->set_quantity($id, $line, '1'));
    }

    /**
     * The line id comes from a form. An order id from the session is what keeps one seller out of
     * another's lines.
     */
    public function testALineCannotBeEditedThroughAnotherOrder(): void
    {
        $mine  = $this->open(self::TOKEN);
        $other = $this->open(self::OTHER_TOKEN);
        $line  = $this->lines->add_line($other, 10, '1', '10.00', 'x');

        $this->assertFalse($this->lines->set_quantity($mine, $line, '9'));
        $this->assertFalse($this->lines->set_price_shown($mine, $line, '9.00'));
        $this->assertFalse($this->lines->remove_line($mine, $line));
        $this->assertSame('1.000', $this->lines->get_lines($other)[0]['quantity']);
    }

    public function testALineCanBeRemoved(): void
    {
        $id   = $this->open();
        $keep = $this->lines->add_line($id, 10, '1', '10.00', 'a');
        $gone = $this->lines->add_line($id, 11, '1', '10.00', 'b');

        $this->assertTrue($this->lines->remove_line($id, $gone));
        $this->assertFalse($this->lines->remove_line($id, $gone), 'Already gone.');

        $remaining = $this->lines->get_lines($id);
        $this->assertCount(1, $remaining);
        $this->assertSame($keep, (int) $remaining[0]['sales_agent_order_line_id']);
    }

    // ---------------------------------------------------------------------------------------------
    // Sales_agent_message
    // ---------------------------------------------------------------------------------------------

    public function testMessagesAreNumberedWithinTheirOrder(): void
    {
        $mine  = $this->open(self::TOKEN);
        $other = $this->open(self::OTHER_TOKEN);

        $this->messages->log_message(['sales_agent_order_id' => $mine, 'channel' => 'text', 'utterance' => 'uno']);
        $this->messages->log_message(['sales_agent_order_id' => $mine, 'channel' => 'voice', 'utterance' => 'dos']);
        $this->messages->log_message(['sales_agent_order_id' => $other, 'channel' => 'text', 'utterance' => 'otro']);

        $rows = $this->messages->recent($mine);

        $this->assertSame([1, 2], array_map(static fn (array $r): int => (int) $r['seq'], $rows));
        $this->assertSame(1, (int) $this->messages->recent($other)[0]['seq']);
    }

    public function testASeqOrCreatedAtFromTheCallerIsIgnored(): void
    {
        $id = $this->open();
        $this->messages->log_message([
            'sales_agent_order_id' => $id,
            'channel'              => 'text',
            'utterance'            => 'hola',
            'seq'                  => 99,
            'created_at'           => '2000-01-01 00:00:00',
        ]);

        $row = $this->messages->recent($id)[0];

        $this->assertSame(1, (int) $row['seq']);
        $this->assertStringStartsWith(date('Y-m-d'), $row['created_at']);
    }

    public function testAMessageKeepsEverythingTheCallerLogged(): void
    {
        $id = $this->open();
        $this->messages->log_message([
            'sales_agent_order_id' => $id,
            'channel'              => 'voice',
            'utterance'            => 'dos clásicas',
            'model_output'         => '{"operations":[]}',
            'rejected_ops'         => '[]',
            'stt_provider'         => 'fake',
            'stt_ms'               => 120,
            'model_ms'             => 800,
            'model'                => 'claude-haiku-5-5',
            'input_tokens'         => 1500,
            'cached_tokens'        => 1200,
            'output_tokens'        => 60,
            'error'                => str_repeat('e', 400),
        ]);

        $row = $this->messages->recent($id)[0];

        $this->assertSame('voice', $row['channel']);
        $this->assertSame('claude-haiku-5-5', $row['model']);
        $this->assertSame(1500, (int) $row['input_tokens']);
        $this->assertSame(1200, (int) $row['cached_tokens']);
        $this->assertSame(255, strlen($row['error']), 'The error is cut to its column.');
    }

    public function testRecentReturnsTheLastOnesOldestFirst(): void
    {
        $id = $this->open();

        foreach (range(1, 8) as $n) {
            $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => "m{$n}"]);
        }

        $rows = $this->messages->recent($id, 3);

        $this->assertSame(['m6', 'm7', 'm8'], array_column($rows, 'utterance'));
        $this->assertCount(6, $this->messages->recent($id), 'Six by default.');
    }

    /**
     * The controller logs first and calls the providers after: the row is completed in place, and its
     * seq and date stay its own.
     */
    public function testARowIsCompletedInPlace(): void
    {
        $id  = $this->open();
        $row = $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'voice', 'utterance' => '']);

        $this->assertTrue($this->messages->update_message($row, [
            'utterance'    => 'dos clásicas',
            'stt_provider' => 'fake',
            'model'        => 'claude-haiku-5-5',
            'error'        => str_repeat('e', 400),
            'seq'          => 99,
            'created_at'   => '2000-01-01 00:00:00',
        ]));

        $stored = $this->messages->recent($id)[0];
        $this->assertSame('dos clásicas', $stored['utterance']);
        $this->assertSame('fake', $stored['stt_provider']);
        $this->assertSame('claude-haiku-5-5', $stored['model']);
        $this->assertSame(255, strlen($stored['error']));
        $this->assertSame(1, (int) $stored['seq']);
        $this->assertStringStartsWith(date('Y-m-d'), $stored['created_at']);
    }

    /**
     * A row logged before there was an order (0) and moved to the order that was opened takes the next
     * seq THERE, so the order's conversation still reads in order.
     */
    public function testMovingARowToAnOrderGivesItTheNextSeqThere(): void
    {
        $id = $this->open();
        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'primero']);

        $row                   = $this->messages->log_message(['sales_agent_order_id' => 0, 'channel' => 'text', 'utterance' => 'segundo']);
        $this->createdMessages = [$row];

        $this->assertTrue($this->messages->update_message($row, ['sales_agent_order_id' => $id]));

        $rows = $this->messages->recent($id);
        $this->assertSame(['primero', 'segundo'], array_column($rows, 'utterance'));
        $this->assertSame([1, 2], array_map(static fn (array $r): int => (int) $r['seq'], $rows));

        $this->assertTrue($this->messages->update_message($row, ['sales_agent_order_id' => $id]), 'The same order again changes nothing.');
        $this->assertSame(2, (int) $this->messages->recent($id)[1]['seq']);
        $this->assertFalse($this->messages->update_message(2147483000, ['sales_agent_order_id' => $id]), 'No such row.');
    }

    /**
     * The message being answered is already logged when the model is called; it is the utterance, not
     * its own history. Rows without an utterance say nothing to the model.
     */
    public function testRecentCanLeaveOutTheMessageBeingAnsweredAndEmptyOnes(): void
    {
        $id = $this->open();
        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'antes']);
        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'voice', 'utterance' => '']);
        $now = $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'ahora']);

        $this->assertSame(['antes', 'ahora'], array_column($this->messages->recent($id), 'utterance'));
        $this->assertSame(['antes'], array_column($this->messages->recent($id, 6, $now), 'utterance'));
    }

    /**
     * The per-minute limit: this employee's rows in the last $seconds, nobody else's, nothing older.
     */
    public function testCountRecentCountsOnlyThisEmployeesLastSeconds(): void
    {
        $id       = $this->open();
        $employee = 2_000_000_001;

        $this->assertSame(0, $this->messages->count_recent_for_employee($employee));

        $this->messages->log_message(['sales_agent_order_id' => $id, 'employee_id' => $employee, 'channel' => 'text', 'utterance' => 'a']);
        $this->messages->log_message(['sales_agent_order_id' => $id, 'employee_id' => $employee, 'channel' => 'voice', 'utterance' => '']);
        $this->messages->log_message(['sales_agent_order_id' => $id, 'employee_id' => $employee + 1, 'channel' => 'text', 'utterance' => 'otro']);
        $old = $this->messages->log_message(['sales_agent_order_id' => $id, 'employee_id' => $employee, 'channel' => 'text', 'utterance' => 'viejo']);
        $this->db->table('sales_agent_messages')->where('sales_agent_message_id', $old)->update(['created_at' => date('Y-m-d H:i:s', time() - 61)]);

        $this->assertSame(2, $this->messages->count_recent_for_employee($employee, 60));
        $this->assertSame(3, $this->messages->count_recent_for_employee($employee, 3600));
    }

    public function testTheEmployeeOfARowIsNeverChangedAfterwards(): void
    {
        $id  = $this->open();
        $row = $this->messages->log_message(['sales_agent_order_id' => $id, 'employee_id' => 5, 'channel' => 'text', 'utterance' => 'a']);

        $this->messages->update_message($row, ['employee_id' => 6, 'model' => 'm']);

        $this->assertSame(5, (int) $this->messages->recent($id)[0]['employee_id']);
    }

    // ---------------------------------------------------------------------------------------------
    // Retention (Ley 1581): the log is not kept for ever
    // ---------------------------------------------------------------------------------------------

    public function testExpiredRowsAreDeletedWhenAMessageIsLogged(): void
    {
        $this->setRetention('90');
        $id = $this->open();

        $expired = $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'domicilio para Carlos, cel 300']);
        $kept    = $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'reciente']);
        $this->age($expired, 91 * 86400);
        $this->age($kept, 89 * 86400);

        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'nuevo']);

        $this->assertNull($this->row($expired), 'Older than the retention: gone.');
        $this->assertNotNull($this->row($kept), 'Inside the retention: kept.');
    }

    public function testTheRetentionIsTheBusinessSetting(): void
    {
        $this->setRetention('5');
        $id = $this->open();

        $expired = $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'a']);
        $kept    = $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'b']);
        $this->age($expired, 6 * 86400);
        $this->age($kept, 4 * 86400);

        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'c']);

        $this->assertNull($this->row($expired));
        $this->assertNotNull($this->row($kept));
    }

    public function testAnUnreadableRetentionIsTheDefault(): void
    {
        foreach (['0', '-3', 'siempre', ''] as $value) {
            $this->setRetention($value);
            $this->assertSame(Sales_agent_message::DEFAULT_RETENTION_DAYS, $this->messages->retention_days(), "«{$value}»");
        }

        $this->setRetention('30');
        $this->assertSame(30, $this->messages->retention_days());
    }

    /**
     * One request never deletes more than PURGE_BATCH rows: a backlog is worked off over the next
     * inserts, oldest first.
     */
    public function testThePurgeIsBounded(): void
    {
        $this->setRetention('90');
        $id   = $this->open();
        $rows = [];

        for ($i = 0; $i < Sales_agent_message::PURGE_BATCH + 3; $i++) {
            $rows[] = [
                'sales_agent_order_id' => $id,
                'seq'                  => $i + 1,
                'channel'              => 'text',
                'utterance'            => 'viejo',
                'created_at'           => date('Y-m-d H:i:s', time() - 100 * 86400 - $i),
            ];
        }

        $this->db->table('sales_agent_messages')->insertBatch($rows);

        $this->assertSame(Sales_agent_message::PURGE_BATCH, $this->messages->purge_expired());
        $this->assertSame(3, $this->db->table('sales_agent_messages')->where('sales_agent_order_id', $id)->countAllResults());

        // The three left are the newest of the old ones: oldest went first.
        $this->assertSame([1, 2, 3], array_map('intval', array_column($this->db->table('sales_agent_messages')->where('sales_agent_order_id', $id)->orderBy('seq')->get()->getResultArray(), 'seq')));

        $this->assertSame(3, $this->messages->purge_expired());
        $this->assertSame(0, $this->messages->purge_expired());
    }

    public function testCountTodayCountsOnlyTodaysMessages(): void
    {
        $id     = $this->open();
        $before = $this->messages->count_today();

        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'a']);
        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'b']);

        $this->assertSame($before + 2, $this->messages->count_today());

        // One from yesterday does not count.
        $this->messages->log_message(['sales_agent_order_id' => $id, 'channel' => 'text', 'utterance' => 'old']);
        $this->db->table('sales_agent_messages')
            ->where('sales_agent_order_id', $id)
            ->where('utterance', 'old')
            ->update(['created_at' => date('Y-m-d 23:59:59', strtotime('-1 day'))]);

        $this->assertSame($before + 2, $this->messages->count_today());
    }
}
