<?php

namespace App\Controllers;

use App\Libraries\Presale_register;
use App\Libraries\Sale_lib;
use App\Libraries\Sales_agent_gate;
use App\Libraries\Sales_agent_interpreter;
use App\Libraries\Sales_agent_orders;
use App\Libraries\Sales_agent_voice;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Sales_agent_message;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use Throwable;

/**
 * The sales agent's requests from the register panel (app/Views/sales/agent_panel.php). Every action
 * answers JSON, never HTML, and never lets an exception reach the screen: the till goes on whatever
 * happens here.
 *
 *  - postMessage: what the seller typed or said. The only action that calls out (speech to text, the
 *    model), so it reads the session, CLOSES it and only then waits on the network: with sessions in
 *    the database the session stays locked for the whole request, and the same cashier's product
 *    search would queue behind it. Nothing is written to the session after the close -- it would be
 *    lost without a word --, which is why the session token is created before it.
 *  - postAnswer, postEdit, postCancel: deterministic, no model, fast. They keep the session open and
 *    write nothing of their own into it.
 *
 * Loading the order into the account is not here: it is Sales::postAgentApply(), a classic form, because
 * it needs the register's private autosave and redraw.
 *
 * Every request is a POST with its data in the body: the proxy's access log keeps the full address with
 * its query string, and nothing the seller says may land there.
 *
 * CSRF and the real release of the session lock cannot be exercised in PHPUnit (CSRF is off in testing
 * and Session::close() is a no-op there): both are certified in staging.
 *
 * See docs/Tecnico/agente-de-ventas.md sections 8, 9 and 12, and docs/Tecnico/agente-de-ventas-contratos.md
 * sections 4 (lane E) and 6.
 */
class Sales_agent extends Secure_Controller
{
    /**
     * Longest typed message. Far above any order said at a counter, and short enough that a pasted
     * document never reaches the model.
     */
    public const MAX_TEXT_CHARS = 500;

    /**
     * Messages per employee per minute. A seller dictating at full speed sends a few a minute; this only
     * stops a stuck key or a script. Counted in sales_agent_messages, never in a cache: CodeIgniter's
     * Throttler read and then wrote a cache that can fall back to `dummy` without a word, and then the
     * limit let everything through.
     */
    public const MAX_PER_MINUTE = 20;

    public const MINUTE_SECONDS = 60;

    /**
     * Spanish of Latin America, for the speech to text provider (agente-de-ventas.md 6.2).
     */
    public const STT_LANGUAGE = 'es-419';

    /**
     * Earlier messages of the same order handed to the model as context.
     */
    public const RECENT_MESSAGES = 6;

    public function __construct()
    {
        parent::__construct('sales');
    }

    /**
     * Text or a recording. Opens the order when there is none.
     *
     * The order of the steps is the design (agente-de-ventas-contratos.md, lane E):
     *
     *  1. gates and mode, and everything read from the session (the token created if missing);
     *  2. session closed;
     *  3. this employee's lock in this business: one message in flight at a time, or `throttled`;
     *  4. limits: the business's daily cap and the employee's per-minute one, both counted in the
     *     message log (no cache, so neither can fail open);
     *  5. the input: the text, or the recording validated;
     *  6. the log row, BEFORE any provider is called: the limits count it while it is in flight, and a
     *     call that dies half way is still counted;
     *  7. speech to text (the recording is deleted as soon as it is transcribed), the transcript checked
     *     like a typed text, and a spoken approve/cancel answered without the model;
     *  8. the model, the order (opened only now), the row completed, the answer;
     *  9. the lock released, whatever happened.
     *
     * Step 3 is what makes 4 and 6 one step: with the session closed, nothing else stops the same
     * seller's parallel requests from all passing the limits before any of them is counted.
     *
     * @noinspection PhpUnused
     */
    public function postMessage(): ResponseInterface
    {
        $admitted = $this->admit(true);

        if ($admitted instanceof ResponseInterface) {
            return $admitted;
        }

        // From here on NOTHING is written to the session: it would be lost without a word.
        session()->close();

        $lock = $this->acquire_lock($admitted['employee_id']);

        if ($lock instanceof ResponseInterface) {
            return $lock;
        }

        try {
            return $this->handle_message($admitted);
        } finally {
            $this->release_lock($lock);
        }
    }

    /**
     * The seller picked a candidate (item_id), gave a weight (quantity), or skipped the question
     * (neither). An empty field is null: that is how the panel says "not this one".
     *
     * @noinspection PhpUnused
     */
    public function postAnswer(): ResponseInterface
    {
        $admitted = $this->admit(false);

        if ($admitted instanceof ResponseInterface) {
            return $admitted;
        }

        $question_id = self::positive_int($this->request->getPost('question_id'));
        $raw_item    = self::post_string($this->request->getPost('item_id'));
        $raw_qty     = self::post_string($this->request->getPost('quantity'));

        return $this->on_open_order($admitted, function (Sales_agent_orders $orders, int $order_id) use ($question_id, $raw_item, $raw_qty, $admitted): ResponseInterface {
            $item_id = $raw_item === '' ? null : self::positive_int($raw_item);

            if ($question_id === null || ($raw_item !== '' && $item_id === null)) {
                return $this->fail('rejected', $orders->state($order_id, $admitted['context']));
            }

            $quantity = null;

            if ($raw_qty !== '') {
                $quantity = self::read_quantity($raw_qty);

                if ($quantity === null || bccomp($quantity, '0', 3) <= 0) {
                    return $this->fail('bad_quantity', $orders->state($order_id, $admitted['context']));
                }
            }

            $applied = $orders->answer_question($order_id, $question_id, $item_id, $quantity);
            $reason  = $orders->last_error();
            $state   = $orders->state($order_id, $admitted['context']);

            return $applied ? $this->ok($state) : $this->refused_change($reason, $state);
        });
    }

    /**
     * A quantity changed in the order's table, typed as the seller types it («0,735» or «0.735»).
     * '0' removes the line.
     *
     * @noinspection PhpUnused
     */
    public function postEdit(): ResponseInterface
    {
        $admitted = $this->admit(false);

        if ($admitted instanceof ResponseInterface) {
            return $admitted;
        }

        $line_id = self::positive_int($this->request->getPost('line_id'));
        $raw_qty = self::post_string($this->request->getPost('quantity'));

        return $this->on_open_order($admitted, function (Sales_agent_orders $orders, int $order_id) use ($line_id, $raw_qty, $admitted): ResponseInterface {
            if ($line_id === null) {
                return $this->fail('rejected', $orders->state($order_id, $admitted['context']));
            }

            $quantity = self::read_quantity($raw_qty);

            if ($quantity === null) {
                return $this->fail('bad_quantity', $orders->state($order_id, $admitted['context']));
            }

            $applied = bccomp($quantity, '0', 3) === 0
                ? $orders->remove_line($order_id, $line_id)
                : $orders->set_line_quantity($order_id, $line_id, $quantity);
            $reason = $orders->last_error();
            $state  = $orders->state($order_id, $admitted['context']);

            return $applied ? $this->ok($state) : $this->refused_change($reason, $state);
        });
    }

    /**
     * The seller cancelled the order. Cancelling what is already gone answers the same: there is no open
     * order either way, which is what the panel needs to know.
     *
     * @noinspection PhpUnused
     */
    public function postCancel(): ResponseInterface
    {
        $admitted = $this->admit(false);

        if ($admitted instanceof ResponseInterface) {
            return $admitted;
        }

        if ($admitted['token_hash'] === null) {
            return $this->ok(null);
        }

        try {
            $orders = $this->orders();
            $order  = $orders->current($admitted['token_hash']);

            if ($order !== null) {
                $orders->cancel(self::order_id($order));
            }

            return $this->ok(null);
        } catch (Throwable $e) {
            $this->log_failure('cancelar', $e);

            return $this->fail('unavailable');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Admission: gates, mode, and everything read from the session
    // ---------------------------------------------------------------------------------------------

    /**
     * The gate, the register mode, and a snapshot of everything the action will need from the session.
     *
     * Read here, all of it, BEFORE postMessage() closes the session: the Sale_lib getters set their
     * defaults into the session when a key is missing, and after the close those writes would be lost.
     *
     * $create_token: postMessage creates the session token when there is none (an order is about to be
     * opened). The other actions only read it: without a token there can be no order of this session,
     * and they must not write the session.
     *
     * @return array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array{item_location:int, cart:array, customer_id:int, discount:string, discount_type:int, dinner_table_id:?int}}|ResponseInterface
     */
    private function admit(bool $create_token): array|ResponseInterface
    {
        try {
            $employee_id = (int) $this->employee->get_logged_in_employee_info()->person_id;
            $gate        = $this->gate();
            $status      = $gate->status($employee_id);

            if ($status !== 'ready') {
                return $this->refuse($status);
            }

            $sale_lib = new Sale_lib();

            // Only a plain sale: not a return, quote, work order or invoice, and not the delivery of a
            // presale (whose cart is what was agreed, and Sales refuses every change to it).
            if ($sale_lib->get_mode() !== 'sale' || (new Presale_register())->presale_for($sale_lib) !== null) {
                return $this->fail('wrong_mode');
            }

            [$discount, $discount_type] = $this->effective_discount($sale_lib);
            $dinner_table_id            = $sale_lib->get_dinner_table();

            $token_hash = null;

            if ($create_token) {
                $token_hash = $gate->session_token_hash();
            } else {
                $token = session()->get(Sales_agent_gate::SESSION_TOKEN_KEY);

                if (is_string($token) && $token !== '') {
                    $token_hash = $gate->session_token_hash();
                }
            }

            return [
                'employee_id'     => $employee_id,
                'token_hash'      => $token_hash,
                'dinner_table_id' => $dinner_table_id,
                'context'         => [
                    'item_location'   => $sale_lib->get_sale_location(),
                    'cart'            => $sale_lib->get_cart(),
                    'customer_id'     => $sale_lib->get_customer(),
                    'discount'        => $discount,
                    'discount_type'   => $discount_type,
                    'dinner_table_id' => $dinner_table_id,
                ],
            ];
        } catch (Throwable $e) {
            $this->log_failure('admitir', $e);

            return $this->fail('unavailable');
        }
    }

    /**
     * The discount a line added now would get: the site default, overridden by the selected customer's
     * own discount when it has one.
     *
     * A copy of Sales::_effective_discount() (app/Controllers/Sales.php), which is private to that
     * controller and reads its own Sale_lib. Keep both in step: the agent prices a line the same way the
     * register would when the cashier types it.
     *
     * @return array{0:string, 1:int} discount and discount type
     */
    private function effective_discount(Sale_lib $sale_lib): array
    {
        $config        = config(OSPOS::class)->settings;
        $discount      = $config['default_sales_discount'] ?? '0';
        $discount_type = $config['default_sales_discount_type'] ?? 0;

        $customer_id = $sale_lib->get_customer();

        if ($customer_id !== NEW_ENTRY) {
            $customer = model(Customer::class)->get_info($customer_id);

            // The original compares with != '', so null (no customer row) also falls back to the default.
            if ((string) ($customer->discount ?? '') !== '') {
                $discount      = $customer->discount;
                $discount_type = $customer->discount_type ?? $discount_type;
            }
        }

        return [(string) $discount, (int) $discount_type];
    }

    /**
     * The business's daily cap and the employee's per-minute one, both counted in sales_agent_messages.
     * Checked after the session is closed (neither touches it) and under the employee's lock, so the
     * count and the row written next are one step for this seller.
     *
     * The daily cap is what the business configured, never above the platform's ceiling
     * (SALES_AGENT_MAX_DAILY): Sales_agent_gate::daily_limit(). A count that cannot be read stops the
     * message ("unavailable"): neither limit ever fails open.
     */
    private function check_limits(int $employee_id): ?ResponseInterface
    {
        try {
            $messages = model(Sales_agent_message::class);

            if ($messages->count_today() >= $this->gate()->daily_limit()) {
                return $this->fail('limit_reached');
            }

            if ($messages->count_recent_for_employee($employee_id, self::MINUTE_SECONDS) >= self::MAX_PER_MINUTE) {
                return $this->fail('throttled');
            }
        } catch (Throwable $e) {
            $this->log_failure('topes', $e);

            return $this->fail('unavailable');
        }

        return null;
    }

    /**
     * The name of this employee's lock in this business. MySQL's named locks are server-wide and
     * employee ids repeat between businesses, so the name carries the schema, hashed to stay inside the
     * 64 characters a lock name may have ("sa_" + 16 + "_" + up to 10 digits).
     */
    public static function lock_name(int $employee_id): string
    {
        return 'sa_' . substr(hash('sha256', (string) db_connect()->getDatabase()), 0, 16) . '_' . $employee_id;
    }

    /**
     * GET_LOCK without waiting: a second message from the same seller while the first is still being
     * answered is `throttled`, not queued. The lock belongs to the database connection, so it is also
     * released if PHP dies half way. A database that cannot answer is "unavailable".
     */
    private function acquire_lock(int $employee_id): ResponseInterface|string
    {
        try {
            $name = self::lock_name($employee_id);
            $row  = db_connect()->query('SELECT GET_LOCK(?, 0) AS acquired', [$name])->getRow();

            if ((int) ($row->acquired ?? 0) !== 1) {
                return $this->fail('throttled');
            }

            return $name;
        } catch (Throwable $e) {
            $this->log_failure('bloqueo', $e);

            return $this->fail('unavailable');
        }
    }

    private function release_lock(string $name): void
    {
        try {
            db_connect()->query('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (Throwable $e) {
            $this->log_failure('liberar bloqueo', $e);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // postMessage, step by step
    // ---------------------------------------------------------------------------------------------

    /**
     * Steps 4 to 8 of postMessage(), under the lock.
     *
     * @param array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array} $admitted
     */
    private function handle_message(array $admitted): ResponseInterface
    {
        if (($limited = $this->check_limits($admitted['employee_id'])) instanceof ResponseInterface) {
            return $limited;
        }

        $audio = $this->request->getFile('audio');

        if ($audio === null) {
            $utterance = $this->read_text();

            if ($utterance === '') {
                return $this->fail('empty');
            }

            if (mb_strlen($utterance) > self::MAX_TEXT_CHARS) {
                return $this->fail('too_long');
            }

            $message_id = $this->reserve($admitted, 'text', $utterance);

            if ($message_id === null) {
                return $this->fail('unavailable');
            }

            return $this->interpret($message_id, $utterance, $admitted);
        }

        $transcript = $this->transcribe($audio, $admitted);

        if ($transcript instanceof ResponseInterface) {
            return $transcript;
        }

        [$message_id, $utterance] = $transcript;

        if ($utterance === '') {
            return $this->fail('empty', null, lang('Sales_agent.voice_empty'));
        }

        // Said is not shorter than typed: the same cap, so a long dictation never reaches the model.
        if (mb_strlen($utterance) > self::MAX_TEXT_CHARS) {
            $this->update_row($message_id, ['error' => 'too_long']);

            return $this->fail('too_long');
        }

        $command = $this->voice()->command($utterance);

        if ($command !== null) {
            return $this->run_command($message_id, $command, $utterance, $admitted);
        }

        return $this->interpret($message_id, $utterance, $admitted);
    }

    /**
     * Step 6: the log row of this message, written BEFORE any provider is called, under the open order
     * of this session (0 when there is none yet; interpret() moves it to the order it opens). The limits
     * count it from now on, and a call that dies half way is still counted.
     *
     * Null when the row cannot be written: then nothing is called, because a call that is not counted is
     * a call the daily cap cannot stop.
     *
     * @param array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array} $admitted
     */
    private function reserve(array $admitted, string $channel, string $utterance): ?int
    {
        try {
            $order_id = 0;

            try {
                $order    = $this->orders()->current((string) $admitted['token_hash']);
                $order_id = $order === null ? 0 : self::order_id($order);
            } catch (Throwable $e) {
                $this->log_failure('pedido abierto', $e);
            }

            $message_id = model(Sales_agent_message::class)->log_message([
                'sales_agent_order_id' => $order_id,
                'employee_id'          => $admitted['employee_id'],
                'channel'              => $channel,
                'utterance'            => $utterance,
            ]);

            return $message_id > 0 ? $message_id : null;
        } catch (Throwable $e) {
            $this->log_failure('registro del mensaje', $e);

            return null;
        }
    }

    /**
     * The typed text, raw (no FILTER_SANITIZE_*: it turns every accented letter into an entity), with
     * control characters as spaces and invalid UTF-8 replaced.
     */
    private function read_text(): string
    {
        $text = self::post_string($this->request->getPost('text'));
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return trim($text);
    }

    /**
     * Validates the recording, logs the call (step 6), transcribes it and deletes it right after, before
     * the slow model call. The row gets the transcript, whatever it is -- an empty one included: the
     * provider was paid for it.
     *
     * Nothing is logged when nothing is called: a recording refused here, or no speech to text service.
     *
     * @param array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array} $admitted
     *
     * @return array{0:int, 1:string}|ResponseInterface message id and transcript
     */
    private function transcribe(UploadedFile $audio, array $admitted): array|ResponseInterface
    {
        $voice    = $this->voice();
        $accepted = $voice->accept_upload($audio);

        if ($accepted === null) {
            $error = $voice->last_error() ?? 'bad_audio';

            return $this->fail($error, null, lang('Sales_agent.voice_' . $error));
        }

        $message_id = null;

        try {
            $speech = Services::sales_agent_speech_to_text();

            if ($speech === null) {
                @unlink($accepted['path']);

                return $this->fail('unavailable');
            }

            $message_id = $this->reserve($admitted, 'voice', '');

            if ($message_id === null) {
                @unlink($accepted['path']);

                return $this->fail('unavailable');
            }

            try {
                $result = $speech->transcribe($accepted['path'], $accepted['mime'], self::STT_LANGUAGE, $this->hints());
            } finally {
                // The audio is never kept (agente-de-ventas.md 12): gone before the model is called.
                @unlink($accepted['path']);
            }

            $utterance = trim((string) ($result['text'] ?? ''));

            $this->update_row($message_id, [
                'utterance'    => $utterance,
                'stt_provider' => mb_substr((string) ($result['provider'] ?? ''), 0, 20),
                'stt_ms'       => (int) ($result['ms'] ?? 0),
            ]);

            return [$message_id, $utterance];
        } catch (Throwable $e) {
            @unlink($accepted['path']);

            return $this->failure('voz a texto', $e, $message_id);
        }
    }

    /**
     * The menu names, as preferred vocabulary for the speech to text provider. Without them voice still
     * works, only less well.
     *
     * @return list<string>
     */
    private function hints(): array
    {
        try {
            $names = array_map(static fn (array $row): string => trim((string) ($row['name'] ?? '')), model(Item::class)->get_orderable_catalog());

            return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
        } catch (Throwable $e) {
            $this->log_failure('vocabulario', $e);

            return [];
        }
    }

    /**
     * A spoken «aprobar» or «cancelar», the whole utterance (agente-de-ventas.md 6.3). Never goes to the
     * model. Approving is the panel's job -- it submits the same form as the button, with the state it
     * gets here --; cancelling is done here.
     *
     * Its row is already written (the transcription was paid for); here it is only filed under the
     * order the command acts on, when there is one.
     *
     * @param array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array} $admitted
     */
    private function run_command(int $message_id, string $command, string $utterance, array $admitted): ResponseInterface
    {
        try {
            $orders = $this->orders();
            $order  = $orders->current((string) $admitted['token_hash']);
            $state  = null;

            if ($order !== null) {
                $order_id = self::order_id($order);
                $this->update_row($message_id, ['sales_agent_order_id' => $order_id]);

                if ($command === 'cancel') {
                    $orders->cancel($order_id);
                } else {
                    $state = $orders->state($order_id, $admitted['context']);
                }
            }

            return $this->ok($state, $utterance, '', $command);
        } catch (Throwable $e) {
            $this->log_failure('orden de voz', $e);

            return $this->fail('unavailable');
        }
    }

    /**
     * The model, then the order. The order is opened only once the model answered: a failure leaves no
     * empty order behind, and an existing one untouched.
     *
     * The message row already exists (step 6); here it is filed under the order -- the one it was
     * reserved under, or the one just opened -- and completed with what the model answered.
     *
     * @param array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array} $admitted
     */
    private function interpret(int $message_id, string $utterance, array $admitted): ResponseInterface
    {
        $hash     = (string) $admitted['token_hash'];
        $order_id = 0;
        $result   = null;

        try {
            $orders = $this->orders();
            $order  = $orders->current($hash);

            $order_state = $order === null ? null : $orders->state(self::order_id($order), $admitted['context']);
            $recent      = [];

            // state() is null when the order stopped being open in between: then it is as if there were
            // none, and a new one is opened below.
            if ($order_state === null) {
                $order_state = ['lines' => [], 'questions' => []];
            } else {
                $order_id = self::order_id($order);
                // This message's own row is already in the table: it is the utterance, not its history.
                $recent = array_map(
                    static fn (array $row): array => ['channel' => (string) $row['channel'], 'utterance' => (string) $row['utterance']],
                    model(Sales_agent_message::class)->recent($order_id, self::RECENT_MESSAGES, $message_id),
                );
            }

            $result = (new Sales_agent_interpreter())->interpret($order_state, $recent, $utterance);

            if ($order_id === 0) {
                $order_id = self::order_id($orders->open($admitted['employee_id'], $hash, $admitted['dinner_table_id']));
            }

            $rejected = $orders->apply_operations($order_id, $result['operations']);
        } catch (Throwable $e) {
            return $this->failure('mensaje', $e, $message_id, $order_id, $result);
        }

        $all_rejected = array_merge($result['malformed'] ?? [], $rejected);

        $this->complete_row($message_id, $order_id, $result, $all_rejected);

        try {
            $state = $orders->state($order_id, $admitted['context']);
        } catch (Throwable $e) {
            $this->log_failure('estado', $e);

            return $this->fail('unavailable');
        }

        // The order was approved between reading it and writing to it (it is being loaded, `applying`):
        // apply_operations() threw everything away. The seller is told that, in the same words as a
        // refused edit, and not the model's message about lines that were never added.
        if (in_array(Sales_agent_orders::REASON_NOT_OPEN, array_column($rejected, 'reason'), true)) {
            return $this->ok($state, $utterance, lang('Sales_agent.controller_not_open'));
        }

        return $this->ok($state, $utterance, $this->compose_message($orders, (string) $result['message'], $all_rejected));
    }

    /**
     * The model's own short message, followed by one sentence for each operation the server threw away
     * (agente-de-ventas.md 5.3), worded by Sales_agent_orders::describe_rejected() -- the interpreter's
     * `malformed` included: their reason starts with "malformed".
     *
     * @param list<array{op:mixed, reason:string}> $rejected
     */
    private function compose_message(Sales_agent_orders $orders, string $message, array $rejected): string
    {
        if ($rejected === []) {
            return $message;
        }

        try {
            $notes = array_values(array_unique($orders->describe_rejected($rejected)));
        } catch (Throwable $e) {
            $this->log_failure('descartes', $e);
            $notes = [];
        }

        return trim($message . ' ' . implode(' ', $notes));
    }

    /**
     * Writes the error into the message's row (the call was paid for, and the row already counts against
     * the limits) and answers "unavailable". The stored and logged error is the exception's message,
     * which the clients already redact, redacted once more here, and cut to the column.
     *
     * $order_id 0 leaves the row under the order it was reserved under (the open one of this session,
     * or none). A null $message_id is a failure before the row was written: only the application log.
     */
    private function failure(string $where, Throwable $e, ?int $message_id, int $order_id = 0, ?array $result = null): ResponseInterface
    {
        $error = $this->log_failure($where, $e);

        if ($message_id !== null) {
            $this->complete_row($message_id, $order_id, $result, [], $error);
        }

        return $this->fail('unavailable');
    }

    /**
     * Completes the message's row with what the model answered (or the error), and files it under the
     * order when $order_id is not 0.
     *
     * @param list<array> $rejected
     */
    private function complete_row(int $message_id, int $order_id, ?array $result, array $rejected = [], ?string $error = null): void
    {
        $usage  = is_array($result['usage'] ?? null) ? $result['usage'] : null;
        $fields = [
            'model_output'  => $result === null ? null : (string) ($result['raw'] ?? ''),
            'rejected_ops'  => $rejected === [] ? null : (string) json_encode($rejected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'model'         => $usage === null ? null : mb_substr((string) $usage['model'], 0, 40),
            'model_ms'      => $usage === null ? null : (int) $usage['ms'],
            'input_tokens'  => $usage === null ? null : (int) $usage['input_tokens'],
            'cached_tokens' => $usage === null ? null : (int) $usage['cached_tokens'],
            'output_tokens' => $usage === null ? null : (int) $usage['output_tokens'],
            'error'         => $error === null ? null : mb_substr($error, 0, 255),
        ];

        if ($order_id !== 0) {
            $fields['sales_agent_order_id'] = $order_id;
        }

        $this->update_row($message_id, $fields);
    }

    /**
     * Changes the message's row. Never throws: a log that cannot be written is reported to the
     * application log and the seller still gets the answer -- the row itself, written before the call,
     * already counts against the limits.
     */
    private function update_row(int $message_id, array $fields): void
    {
        try {
            model(Sales_agent_message::class)->update_message($message_id, $fields);
        } catch (Throwable $e) {
            $this->log_failure('registro del mensaje', $e);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Shared pieces
    // ---------------------------------------------------------------------------------------------

    /**
     * Runs a deterministic change on the open order of this session. Without one -- never opened,
     * cancelled, applied, expired, or opened by another session -- the answer is `not_found`: an order
     * is only ever reached through the token of the session that opened it.
     *
     * @param array{employee_id:int, token_hash:?string, dinner_table_id:?int, context:array} $admitted
     * @param callable(Sales_agent_orders, int): ResponseInterface                            $change
     */
    private function on_open_order(array $admitted, callable $change): ResponseInterface
    {
        if ($admitted['token_hash'] === null) {
            return $this->fail('not_found');
        }

        try {
            $orders = $this->orders();
            $order  = $orders->current($admitted['token_hash']);

            if ($order === null) {
                return $this->fail('not_found');
            }

            return $change($orders, self::order_id($order));
        } catch (Throwable $e) {
            $this->log_failure('cambio en el pedido', $e);

            return $this->fail('unavailable');
        }
    }

    /**
     * A gate status that is not 'ready', as the panel's error. The switch and the permission have their
     * own codes; a missing model key or missing tables are "unavailable", with the gate's own text.
     */
    private function refuse(string $status): ResponseInterface
    {
        return match ($status) {
            'disabled', 'no_permission' => $this->fail($status),
            'no_ai'     => $this->fail('unavailable', null, lang('Sales_agent.gate_no_ai')),
            'no_tables' => $this->fail('unavailable', null, lang('Sales_agent.gate_no_tables')),
            default     => $this->fail('unavailable'),
        };
    }

    /**
     * A change to the order that Sales_agent_orders refused, told by its reason (last_error()): a
     * quantity the product cannot be sold in is `bad_quantity` (a fraction of a product sold by the
     * unit included), an order being loaded or no longer open is `not_open`, anything else `rejected`.
     */
    private function refused_change(string $reason, ?array $state): ResponseInterface
    {
        return match ($reason) {
            Sales_agent_orders::REASON_BAD_QUANTITY => $this->fail('bad_quantity', $state),
            Sales_agent_orders::REASON_NOT_OPEN     => $this->fail('not_open', $state),
            default                                 => $this->fail('rejected', $state),
        };
    }

    private function ok(?array $state, string $heard = '', string $message = '', ?string $command = null): ResponseInterface
    {
        return $this->response->setJSON([
            'ok'      => true,
            'state'   => $state,
            'heard'   => $heard,
            'message' => $message,
            'command' => $command,
        ]);
    }

    private function fail(string $error, ?array $state = null, ?string $message = null): ResponseInterface
    {
        return $this->response->setJSON([
            'ok'      => false,
            'error'   => $error,
            'message' => $message ?? lang('Sales_agent.controller_' . $error),
            'state'   => $state,
        ]);
    }

    /**
     * Writes the failure to the application log and returns the redacted text, for the message row.
     * The seller never sees it: only the translated "unavailable".
     */
    private function log_failure(string $where, Throwable $e): string
    {
        $class = $e::class;
        $short = str_contains($class, '\\') ? substr($class, strrpos($class, '\\') + 1) : $class;
        $text  = self::redact($short . ': ' . $e->getMessage());

        log_message('critical', 'Agente de ventas (' . $where . '): ' . $text);

        return $text;
    }

    /**
     * The clients already redact their messages; this is the second net, for anything else that might
     * have echoed a key (a database error, a library's exception).
     */
    public static function redact(string $text): string
    {
        $key = env('ANTHROPIC_API_KEY', '');

        if (is_string($key) && strlen(trim($key)) >= 8) {
            $text = str_replace(trim($key), '[redacted]', $text);
        }

        return (string) preg_replace('/\b(sk-ant-[A-Za-z0-9_\-]+|sk-[A-Za-z0-9_\-]{16,}|Bearer\s+[A-Za-z0-9._\-]{8,}|Token\s+[A-Za-z0-9._\-]{16,})/i', '[redacted]', $text);
    }

    /**
     * A quantity as the seller typed it, read the way the register reads a typed weight. Never
     * parse_decimals()/parse_quantity(): with number_locale es_CO they take the point as a thousands
     * separator and turn «0.735» into 735.
     */
    private static function read_quantity(string $raw): ?string
    {
        return Sale_lib::normalize_weight_input($raw);
    }

    private static function post_string(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function positive_int(mixed $value): ?int
    {
        $value = is_string($value) || is_int($value) ? trim((string) $value) : '';

        // Up to nine digits: every id here is an INT column, and the value can never overflow.
        if (preg_match('/^[1-9]\d{0,8}$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * The id of an order row as Sales_agent_orders returns it.
     */
    private static function order_id(array $order): int
    {
        return (int) ($order['sales_agent_order_id'] ?? $order['order_id'] ?? 0);
    }

    // Obtained through Factories so a test can put a double in their place (Factories::injectMock).

    private function gate(): Sales_agent_gate
    {
        return Factories::libraries(Sales_agent_gate::class);
    }

    private function voice(): Sales_agent_voice
    {
        return Factories::libraries(Sales_agent_voice::class);
    }

    private function orders(): Sales_agent_orders
    {
        return Factories::libraries(Sales_agent_orders::class);
    }
}
