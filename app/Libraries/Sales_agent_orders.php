<?php

namespace App\Libraries;

use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use Config\OSPOS;
use NumberFormatter;
use Throwable;

/**
 * The order the sales agent proposes: the server's defence against a language model.
 *
 * The model interprets, the server decides. Whatever the model says is a claim to be checked, never a
 * fact: an item id must be a sellable product of THIS business right now, a line or question id must
 * belong to THIS order, and a quantity must be a positive decimal that survives
 * Sale_lib::normalize_weight_input(). What does not pass is dropped and handed back with a reason; the
 * rest is applied. Nothing the model writes reaches the cart: this class only edits the proposed order,
 * which lives outside the cart until the seller approves it.
 *
 * It touches neither the session nor Sale_lib's session cart: state() reads only the $context it is
 * given, so it can run after Session::close().
 *
 * Quantities are read ONLY with Sale_lib::normalize_weight_input(). parse_decimals()/parse_quantity()
 * take the dot as a thousands separator under number_locale es_CO and turn "0.735" into 735.
 *
 * See docs/Tecnico/agente-de-ventas.md sections 5.3 and 7.3 and agente-de-ventas-contratos.md sections
 * 4 and 5.
 */
class Sales_agent_orders
{
    /**
     * Why an operation was discarded. Stable codes, never labels.
     */
    public const REASON_UNKNOWN_ITEM = 'unknown_item';

    public const REASON_NOT_ORDERABLE  = 'not_orderable';
    public const REASON_BAD_LINE       = 'bad_line';
    public const REASON_BAD_QUESTION   = 'bad_question';
    public const REASON_BAD_QUANTITY   = 'bad_quantity';
    public const REASON_TOO_MANY_LINES = 'too_many_lines';
    public const REASON_MALFORMED      = 'malformed';
    public const REASON_NOT_OPEN       = 'not_open';

    /**
     * Operations read from one model answer. A longer list is a model gone wrong, not an order.
     */
    public const MAX_OPERATIONS = 100;

    /**
     * Open questions one order may hold, for the same reason as the lines.
     */
    public const MAX_QUESTIONS = 50;

    /**
     * Candidates read from one ask_choice.
     */
    public const MAX_CANDIDATES = 20;

    /**
     * The most a single line may hold. Far above anything a till sells: it is here so that a quantity
     * like 99999999 (a barcode that went into the field) is refused instead of proposed.
     */
    public const MAX_QUANTITY = '100000';

    /**
     * ospos_sales_agent_order_lines.quantity is DECIMAL(15,3).
     */
    private const COLUMN_SCALE = 3;

    private const UNUSUAL_QUANTITY_DEFAULT = '20';

    private Sales_agent_order $orders;
    private Sales_agent_order_line $lines;

    /**
     * Why the last answer_question(), set_line_quantity() or remove_line() answered false: one of the
     * REASON_* codes, or '' after one that succeeded.
     */
    private string $last_error = '';

    public function __construct()
    {
        $this->orders = model(Sales_agent_order::class, false);
        $this->lines  = model(Sales_agent_order_line::class, false);
    }

    /**
     * The open order of the session, or null.
     */
    public function current(string $session_token_hash): ?array
    {
        return $this->orders->get_open($session_token_hash);
    }

    /**
     * Opens a new order and returns it.
     */
    public function open(int $employee_id, string $session_token_hash, ?int $dinner_table_id): array
    {
        $order_id = $this->orders->create_open($employee_id, $session_token_hash, $dinner_table_id);

        return $this->orders->get_order($order_id) ?? [];
    }

    /**
     * Validates every operation the model proposed and applies the ones that pass, in order. Each one
     * is judged on its own: a bad one never stops the rest.
     *
     * An `add` of a product already in the order adds to that line's quantity instead of creating a
     * second line: the seller dictated "una limonada... otra limonada" and wants two, and two lines of
     * the same product would be two rows to read at the approval.
     *
     * Like every write here, it runs with the order's row locked and only while the order is `open`
     * (Sales_agent_order::write_while_open()): a model answer that arrives after the seller approved
     * is refused whole, with `not_open`, instead of adding lines to an order being loaded.
     *
     * @param array $operations as the interpreter returned them: unvalidated, of any shape
     *
     * @return list<array{op: array, reason: string}> the discarded ones
     */
    public function apply_operations(int $order_id, array $operations): array
    {
        $operations = array_values($operations);

        return $this->orders->write_while_open($order_id, function (?array $order) use ($order_id, $operations): array {
            if ($order === null) {
                return array_map(fn ($op): array => ['op' => $this->describe_op($op), 'reason' => self::REASON_NOT_OPEN], $operations);
            }

            $questions = $order['pending_questions'];
            $next_id   = max(1, (int) $order['next_question_id']);
            $rejected  = [];

            foreach ($operations as $index => $op) {
                if ($index >= self::MAX_OPERATIONS) {
                    $reason = self::REASON_MALFORMED;
                } else {
                    try {
                        $reason = $this->apply_one($order_id, $op, $questions, $next_id);
                    } catch (Throwable $e) {
                        log_message('critical', 'Agente de ventas (operación ' . $index . '): ' . $e->getMessage());
                        $reason = self::REASON_MALFORMED;
                    }
                }

                if ($reason !== null) {
                    $rejected[] = ['op' => $this->describe_op($op), 'reason' => $reason];
                }
            }

            // Always saved, even unchanged: it is what moves updated_at, and the next question id.
            $this->orders->save_questions($order_id, $questions, $next_id);

            return $rejected;
        });
    }

    /**
     * The seller answered an open question: chose a candidate ($item_id), gave a weight ($quantity), or
     * skipped it (both null).
     *
     * False, with nothing changed, when the order is not open, the question is not in it, or the answer
     * does not fit the kind of question: a candidate that is not one of ITS candidates, a weight that is
     * not a positive number, an answer to a `not_found` other than dismissing it. last_error() says why.
     */
    public function answer_question(int $order_id, int $question_id, ?int $item_id, ?string $quantity): bool
    {
        $this->last_error = '';

        try {
            return $this->orders->write_while_open($order_id, function (?array $order) use ($order_id, $question_id, $item_id, $quantity): bool {
                if ($order === null) {
                    return $this->refuse(self::REASON_NOT_OPEN);
                }

                $questions = $order['pending_questions'];
                $next_id   = max(1, (int) $order['next_question_id']);
                $reason    = $this->resolve_question($order_id, $questions, $next_id, $question_id, $item_id, $quantity);

                if ($reason !== null) {
                    return $this->refuse($reason);
                }

                $this->orders->save_questions($order_id, $questions, $next_id);

                return true;
            });
        } catch (Throwable $e) {
            // Rolled back: a half-placed answer never stays.
            log_message('critical', 'Agente de ventas (respuesta a la pregunta ' . $question_id . '): ' . $e->getMessage());

            return $this->refuse(self::REASON_MALFORMED);
        }
    }

    /**
     * The seller edited a line. A quantity of 0 removes it. False when the order is not open, the line
     * is not in it, the quantity is not a positive number, or it is not a whole number and the product
     * is not sold by weight (last_error() says which).
     */
    public function set_line_quantity(int $order_id, int $line_id, string $quantity): bool
    {
        $this->last_error = '';

        return $this->orders->write_while_open($order_id, function (?array $order) use ($order_id, $line_id, $quantity): bool {
            if ($order === null) {
                return $this->refuse(self::REASON_NOT_OPEN);
            }

            $line = $this->lines->get_line($order_id, $line_id);

            if ($line === null) {
                return $this->refuse(self::REASON_BAD_LINE);
            }

            if ($this->is_zero($quantity)) {
                return $this->remove_open_line($order_id, $line_id);
            }

            $normalized = $this->parse_quantity($quantity);

            if ($normalized === null || ! $this->fits_line($line, $normalized)) {
                return $this->refuse(self::REASON_BAD_QUANTITY);
            }

            if (! $this->lines->set_quantity($order_id, $line_id, $normalized)) {
                return $this->refuse(self::REASON_BAD_LINE);
            }

            $this->orders->touch($order_id);

            return true;
        });
    }

    public function remove_line(int $order_id, int $line_id): bool
    {
        $this->last_error = '';

        return $this->orders->write_while_open(
            $order_id,
            fn (?array $order): bool => $order === null ? $this->refuse(self::REASON_NOT_OPEN) : $this->remove_open_line($order_id, $line_id),
        );
    }

    /**
     * Why the last answer_question(), set_line_quantity() or remove_line() answered false, as a
     * REASON_* code: `bad_quantity` for a quantity the product cannot be sold in, `not_open` for an
     * order that is no longer open (being approved, applied, cancelled), and so on. '' after one that
     * succeeded.
     */
    public function last_error(): string
    {
        return $this->last_error;
    }

    /**
     * The seller cancelled the order. Only an open order changes: one being approved right now
     * (`applying`) is not cancelled under the approval's feet.
     */
    public function cancel(int $order_id): void
    {
        $this->orders->write_while_open($order_id, function (?array $order) use ($order_id): void {
            if ($order !== null) {
                $this->orders->set_status($order_id, Sales_agent_order::STATUS_CANCELLED);
            }
        });
    }

    /**
     * The fingerprint of what an order holds, which the panel sends back when the seller approves
     * (`order_version`): Sales_agent_register::apply() loads the order only if, once claimed, it
     * still holds exactly this. A line added, removed or changed by a request that finished after
     * the panel was drawn -- a slow model answer, another tab -- changes it.
     *
     * Recipe: each line as `line_id:item_id:quantity:unit_price_shown` (quantity at 3 decimals, price
     * at 2, as the columns hold them), sorted; then the ids of the open questions, sorted, numerically;
     * the two lists joined as `lines#questions` and hashed with SHA-256. Question ids are never reused
     * inside an order, so the ids alone tell a new question from an old one.
     *
     * @param list<array> $lines     rows of Sales_agent_order_line::get_lines()
     * @param array       $questions the order's stored pending_questions
     */
    public static function version_of(array $lines, array $questions): string
    {
        $parts = [];

        foreach ($lines as $line) {
            $parts[] = (int) $line['sales_agent_order_line_id']
                . ':' . (int) $line['item_id']
                . ':' . self::fixed((string) $line['quantity'], self::COLUMN_SCALE)
                . ':' . self::fixed((string) $line['unit_price_shown'], 2);
        }

        sort($parts, SORT_STRING);

        $ids = [];

        foreach ($questions as $question) {
            if (is_array($question) && isset($question['question_id'])) {
                $ids[] = (int) $question['question_id'];
            }
        }

        sort($ids, SORT_NUMERIC);

        return hash('sha256', implode('|', $parts) . '#' . implode(',', $ids));
    }

    /**
     * What the panel shows (contract section 5), or null when there is no such order or it is not open.
     *
     * Everything that can change between two requests -- names, prices, units, stock -- is read from the
     * database now; the order holds only ids, quantities, the price the seller was shown and what was
     * heard.
     *
     * The total is exact: it comes from Sales_agent_pricing::quote(), which adds the lines to a copy of
     * the account's cart the way the till would. If it cannot be worked out, or the till would refuse a
     * line, the state is still built, with `total` null, an explanation in `total_display` and `can_apply`
     * false: an order whose total nobody can see is not approvable.
     *
     * @param array{item_location: int, cart: array, customer_id: int, discount: string, discount_type: int, dinner_table_id: ?int} $context
     */
    public function state(int $order_id, array $context): ?array
    {
        helper('locale');

        $order = $this->open_order($order_id);

        if ($order === null) {
            return null;
        }

        $location = (int) ($context['item_location'] ?? 1);
        $cart     = is_array($context['cart'] ?? null) ? $context['cart'] : [];

        $order_lines = $this->lines->get_lines($order_id);
        $questions   = $this->well_formed_questions($order['pending_questions']);

        $ids = array_map(static fn (array $line): int => (int) $line['item_id'], $order_lines);

        foreach ($questions as $question) {
            foreach ($question['candidate_item_ids'] ?? [] as $candidate_id) {
                $ids[] = $candidate_id;
            }

            if (isset($question['item_id'])) {
                $ids[] = $question['item_id'];
            }
        }

        $infos = $this->lines->get_items_info($ids);

        $state_lines = [];

        foreach ($order_lines as $line) {
            $item_id = (int) $line['item_id'];
            $info    = $infos[$item_id] ?? null;
            $price   = $info === null ? (string) $line['unit_price_shown'] : (string) $info['unit_price'];
            $weight  = $info !== null && Item::unit_of_measure_is_weight($info['unit_of_measure']);

            $state_lines[] = [
                'line_id'            => (int) $line['sales_agent_order_line_id'],
                'item_id'            => $item_id,
                'name'               => $info === null ? '' : (string) $info['name'],
                'quantity'           => $this->trim_zeros((string) $line['quantity']),
                'quantity_display'   => $this->quantity_display((string) $line['quantity'], $weight),
                'unit_price'         => $price,
                'unit_price_display' => to_currency($price),
                'by_weight'          => $weight,
                'unit'               => $info === null ? '' : Item::unit_of_measure_symbol($info['unit_of_measure']),
                'stock_warning'      => $info === null ? '' : $this->stock_warning($info, $location, $cart, (string) $line['quantity']),
                'unusual_quantity'   => $this->is_unusual((string) $line['quantity']),
                'price_changed'      => $info === null || bccomp((string) $line['unit_price_shown'], $price, 4) !== 0,
                'heard'              => (string) $line['heard'],
            ];
        }

        $state_questions = [];

        foreach ($questions as $question) {
            $built = $this->question_state($question, $infos, $location, $cart);

            if ($built !== null) {
                $state_questions[] = $built;
            }
        }

        [$total, $total_display, $quoted] = $this->total($order_lines, $infos, $context, $location, $cart);

        $table_id        = $order['dinner_table_id'] === null ? null : (int) $order['dinner_table_id'];
        $context_table   = isset($context['dinner_table_id']) ? (int) $context['dinner_table_id'] : null;
        $matches_account = $table_id === $context_table;

        // Counted from what is stored, not from what is drawn: a question whose product was deleted is
        // not shown, but approving past a question the seller never saw is exactly what is refused.
        $blocking = false;

        foreach ($questions as $question) {
            if ($question['kind'] !== 'not_found') {
                $blocking = true;
            }
        }

        return [
            'order_id'          => $order_id,
            'status'            => $order['status'],
            'dinner_table_id'   => $table_id,
            'dinner_table_name' => $this->orders->get_dinner_table_name($table_id),
            'matches_account'   => $matches_account,
            'lines'             => $state_lines,
            'questions'         => $state_questions,
            'total'             => $total,
            'total_display'     => $total_display,
            'can_apply'         => $state_lines !== [] && ! $blocking && $matches_account && $quoted,
            // Of exactly the lines and questions above: what the seller sees is what is approved.
            'version' => self::version_of($order_lines, $order['pending_questions']),
        ];
    }

    /**
     * What to tell the seller about the discarded operations: one short sentence each, in the app's
     * language, naming what was heard when it is known.
     *
     * @param list<array{op: array, reason: string}> $rejected
     *
     * @return list<string>
     */
    public function describe_rejected(array $rejected): array
    {
        $texts = [];

        foreach ($rejected as $entry) {
            $heard = isset($entry['op']['heard']) && is_string($entry['op']['heard']) ? trim($entry['op']['heard']) : '';
            $heard = $heard === '' ? lang('Sales_agent.orders_unnamed') : mb_substr($heard, 0, 60);
            $key   = match ($entry['reason'] ?? '') {
                self::REASON_UNKNOWN_ITEM, self::REASON_NOT_ORDERABLE, self::REASON_BAD_LINE,
                self::REASON_BAD_QUESTION, self::REASON_BAD_QUANTITY, self::REASON_TOO_MANY_LINES,
                self::REASON_NOT_OPEN => 'Sales_agent.orders_rejected_' . $entry['reason'],
                default               => 'Sales_agent.orders_rejected_malformed',
            };

            $texts[] = lang($key, [$heard, Sales_agent_order::MAX_LINES]);
        }

        return $texts;
    }

    /**
     * The pricing library; protected so a test can make it fail.
     */
    protected function pricing(): Sales_agent_pricing
    {
        return new Sales_agent_pricing();
    }

    // ---------------------------------------------------------------------------------------------
    // Applying one operation
    // ---------------------------------------------------------------------------------------------

    /**
     * @return string|null null when applied, else the reason
     */
    private function apply_one(int $order_id, mixed $op, array &$questions, int &$next_id): ?string
    {
        if (! is_array($op) || ! isset($op['op']) || ! is_string($op['op'])) {
            return self::REASON_MALFORMED;
        }

        return match ($op['op']) {
            'add'          => $this->op_add($order_id, $op, $questions, $next_id),
            'ask_choice'   => $this->op_ask_choice($order_id, $op, $questions, $next_id),
            'not_found'    => $this->op_not_found($op, $questions, $next_id),
            'set_quantity' => $this->op_set_quantity($order_id, $op),
            'remove'       => $this->op_remove($order_id, $op),
            'answer'       => $this->op_answer($order_id, $op, $questions, $next_id),
            default        => self::REASON_MALFORMED,
        };
    }

    private function op_add(int $order_id, array $op, array &$questions, int &$next_id): ?string
    {
        if (! $this->present($op['item_id'] ?? null)) {
            return self::REASON_MALFORMED;
        }

        $item = $this->orderable_item($op['item_id'], $reason);

        if ($item === null) {
            return $reason;
        }

        $quantity = $this->optional_quantity($op['quantity'] ?? null, $failed);

        if ($failed) {
            return self::REASON_BAD_QUANTITY;
        }

        return $this->place_item($order_id, $item, $quantity, $this->clean_text($op['heard'] ?? ''), $questions, $next_id);
    }

    private function op_ask_choice(int $order_id, array $op, array &$questions, int &$next_id): ?string
    {
        if (! is_array($op['candidate_item_ids'] ?? null)) {
            return self::REASON_MALFORMED;
        }

        $quantity = $this->optional_quantity($op['quantity'] ?? null, $failed);

        if ($failed) {
            return self::REASON_BAD_QUANTITY;
        }

        $heard      = $this->clean_text($op['heard'] ?? '');
        $candidates = [];
        $orderable  = [];

        foreach (array_slice(array_values($op['candidate_item_ids']), 0, self::MAX_CANDIDATES) as $candidate) {
            $candidate_id = $this->parse_id($candidate);

            if ($candidate_id === null || isset($candidates[$candidate_id])) {
                continue;
            }

            $item = model(Item::class, false)->get_orderable($candidate_id);

            if ($item !== null) {
                $candidates[$candidate_id] = true;
                $orderable[]               = $item;
            }
        }

        // One valid candidate is not a question: it is an add. None is a product that is not there.
        if (count($orderable) === 1) {
            return $this->place_item($order_id, $orderable[0], $quantity, $heard, $questions, $next_id);
        }

        if ($heard === '') {
            return self::REASON_UNKNOWN_ITEM;
        }

        // "1,5" can only become a weight: if no candidate is sold by weight, whatever the seller picks
        // could not take that quantity.
        if ($quantity !== null && ! self::is_whole($quantity) && array_filter($orderable, static fn (array $item): bool => Item::unit_of_measure_is_weight($item['unit_of_measure'] ?? null)) === []) {
            return self::REASON_BAD_QUANTITY;
        }

        if (count($questions) >= self::MAX_QUESTIONS) {
            return self::REASON_TOO_MANY_LINES;
        }

        if ($orderable === []) {
            $questions[] = ['question_id' => $next_id++, 'kind' => 'not_found', 'heard' => $heard, 'quantity' => null];

            return null;
        }

        $questions[] = [
            'question_id'        => $next_id++,
            'kind'               => 'choice',
            'heard'              => $heard,
            'quantity'           => $quantity,
            'candidate_item_ids' => array_map(static fn (array $item): int => (int) $item['item_id'], $orderable),
        ];

        return null;
    }

    private function op_not_found(array $op, array &$questions, int &$next_id): ?string
    {
        $heard = $this->clean_text($op['heard'] ?? '');

        if ($heard === '') {
            return self::REASON_MALFORMED;
        }

        if (count($questions) >= self::MAX_QUESTIONS) {
            return self::REASON_TOO_MANY_LINES;
        }

        $questions[] = ['question_id' => $next_id++, 'kind' => 'not_found', 'heard' => $heard, 'quantity' => null];

        return null;
    }

    /**
     * Unlike the seller's edit, a quantity of 0 from the model is NOT a removal: it has `remove` for
     * that, and a model that says "0" by mistake must not delete a line.
     */
    private function op_set_quantity(int $order_id, array $op): ?string
    {
        if (! $this->present($op['line_id'] ?? null)) {
            return self::REASON_MALFORMED;
        }

        $line_id = $this->parse_id($op['line_id']);
        $line    = $line_id === null ? null : $this->lines->get_line($order_id, $line_id);

        if ($line === null) {
            return self::REASON_BAD_LINE;
        }

        $quantity = $this->optional_quantity($op['quantity'] ?? null, $failed);

        if ($failed || $quantity === null || ! $this->fits_line($line, $quantity)) {
            return self::REASON_BAD_QUANTITY;
        }

        return $this->lines->set_quantity($order_id, $line_id, $quantity) ? null : self::REASON_BAD_LINE;
    }

    private function op_remove(int $order_id, array $op): ?string
    {
        if (! $this->present($op['line_id'] ?? null)) {
            return self::REASON_MALFORMED;
        }

        $line_id = $this->parse_id($op['line_id']);

        if ($line_id === null || ! $this->lines->remove_line($order_id, $line_id)) {
            return self::REASON_BAD_LINE;
        }

        return null;
    }

    private function op_answer(int $order_id, array $op, array &$questions, int &$next_id): ?string
    {
        if (! $this->present($op['question_id'] ?? null)) {
            return self::REASON_MALFORMED;
        }

        $question_id = $this->parse_id($op['question_id']);

        if ($question_id === null) {
            return self::REASON_BAD_QUESTION;
        }

        $item_id = null;

        if ($this->present($op['item_id'] ?? null)) {
            $item_id = $this->parse_id($op['item_id']);

            if ($item_id === null) {
                return self::REASON_BAD_QUESTION;
            }
        }

        return $this->resolve_question($order_id, $questions, $next_id, $question_id, $item_id, $op['quantity'] ?? null);
    }

    /**
     * Resolves an open question with an answer, from the model or from the seller.
     *
     * @return string|null null when resolved, else the reason; nothing changes on a reason
     */
    private function resolve_question(int $order_id, array &$questions, int &$next_id, int $question_id, ?int $item_id, mixed $quantity_raw): ?string
    {
        $index = null;

        foreach ($questions as $i => $candidate) {
            if (is_array($candidate) && (int) ($candidate['question_id'] ?? 0) === $question_id) {
                $index = $i;
                break;
            }
        }

        if ($index === null) {
            return self::REASON_BAD_QUESTION;
        }

        $question = $questions[$index];
        $quantity = $this->optional_quantity($quantity_raw, $failed);

        if ($failed) {
            return self::REASON_BAD_QUANTITY;
        }

        // Skipping: no choice and no weight. Any kind can be skipped.
        if ($item_id === null && $quantity === null) {
            unset($questions[$index]);
            $questions = array_values($questions);

            return null;
        }

        $kind = (string) ($question['kind'] ?? '');

        if ($kind === 'choice') {
            // The answer must be one of ITS candidates: a model that names another product is guessing.
            if ($item_id === null || ! in_array($item_id, array_map('intval', $question['candidate_item_ids'] ?? []), true)) {
                return self::REASON_BAD_QUESTION;
            }

            $target_id = $item_id;
            $use_qty   = $quantity ?? ($question['quantity'] ?? null);
        } elseif ($kind === 'weight') {
            $target_id = (int) ($question['item_id'] ?? 0);

            if ($item_id !== null && $item_id !== $target_id) {
                return self::REASON_BAD_QUESTION;
            }

            if ($quantity === null) {
                return self::REASON_BAD_QUANTITY;
            }

            $use_qty = $quantity;
        } else {
            // A `not_found` can only be dismissed.
            return self::REASON_BAD_QUESTION;
        }

        $item = model(Item::class, false)->get_orderable($target_id);

        if ($item === null) {
            return self::REASON_NOT_ORDERABLE;
        }

        $heard = (string) ($question['heard'] ?? '');

        // Placed first and the question removed after: if the line cannot be added (the order is full)
        // the question stays open and the order stays as it was.
        $reason = $this->place_item($order_id, $item, $use_qty === null ? null : (string) $use_qty, $heard, $questions, $next_id);

        if ($reason !== null) {
            return $reason;
        }

        foreach ($questions as $i => $candidate) {
            if (is_array($candidate) && (int) ($candidate['question_id'] ?? 0) === $question_id) {
                unset($questions[$i]);
            }
        }

        $questions = array_values($questions);

        return null;
    }

    /**
     * Puts a product in the order: a new line, or more of the line it already has. With no quantity a
     * unit product is 1 and a product sold by weight opens a `weight` question instead of a guess.
     *
     * @param array $item a row of Item::get_orderable()
     *
     * @return string|null null when done, else the reason
     */
    private function place_item(int $order_id, array $item, ?string $quantity, string $heard, array &$questions, int &$next_id): ?string
    {
        $scale   = $this->scale();
        $item_id = (int) $item['item_id'];

        if ($quantity === null) {
            if (Item::unit_of_measure_is_weight($item['unit_of_measure'] ?? null)) {
                if (count($questions) >= self::MAX_QUESTIONS) {
                    return self::REASON_TOO_MANY_LINES;
                }

                $questions[] = ['question_id' => $next_id++, 'kind' => 'weight', 'heard' => $heard, 'quantity' => null, 'item_id' => $item_id];

                return null;
            }

            $quantity = bcadd('1', '0', $scale);
        }

        if (! Item::unit_of_measure_is_weight($item['unit_of_measure'] ?? null) && ! self::is_whole($quantity)) {
            return self::REASON_BAD_QUANTITY;
        }

        foreach ($this->lines->get_lines($order_id) as $line) {
            if ((int) $line['item_id'] === $item_id) {
                $sum = bcadd((string) $line['quantity'], $quantity, $scale);

                if (bccomp($sum, self::MAX_QUANTITY, $scale) > 0) {
                    return self::REASON_BAD_QUANTITY;
                }

                $this->lines->set_quantity($order_id, (int) $line['sales_agent_order_line_id'], $sum);

                return null;
            }
        }

        if ($this->lines->count_lines($order_id) >= Sales_agent_order::MAX_LINES) {
            return self::REASON_TOO_MANY_LINES;
        }

        $this->lines->add_line($order_id, $item_id, $quantity, (string) $item['unit_price'], $heard);

        return null;
    }

    // ---------------------------------------------------------------------------------------------
    // Reading what the model sends
    // ---------------------------------------------------------------------------------------------

    /**
     * The order, only when it exists and is open.
     */
    private function open_order(int $order_id): ?array
    {
        $order = $this->orders->get_order($order_id);

        return $order !== null && $order['status'] === Sales_agent_order::STATUS_OPEN ? $order : null;
    }

    /**
     * A value the model actually filled in: neither missing, null nor an empty string.
     */
    private function present(mixed $value): bool
    {
        return $value !== null && $value !== '' && ! (is_string($value) && trim($value) === '');
    }

    /**
     * A positive integer id out of whatever the model sent: an int, a whole float, or a string of digits
     * (no sign, no exponent, no leading zero). Anything else is null.
     */
    private function parse_id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 && $value <= 2147483647 ? $value : null;
        }

        if (is_float($value)) {
            return is_finite($value) && floor($value) === $value && $value >= 1 && $value <= 2147483647 ? (int) $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', trim($value)) === 1) {
            $id = (int) trim($value);

            return $id <= 2147483647 ? $id : null;
        }

        return null;
    }

    /**
     * The product as the order may hold it, or null with the reason: unknown_item when there is no such
     * product (or the id is not an id), not_orderable when it exists but is deleted or not sellable.
     */
    private function orderable_item(mixed $raw_id, ?string &$reason): ?array
    {
        $reason  = null;
        $item_id = $this->parse_id($raw_id);

        if ($item_id === null) {
            $reason = self::REASON_UNKNOWN_ITEM;

            return null;
        }

        $item = model(Item::class, false)->get_orderable($item_id);

        if ($item !== null) {
            return $item;
        }

        $reason = $this->lines->get_items_info([$item_id]) === [] ? self::REASON_UNKNOWN_ITEM : self::REASON_NOT_ORDERABLE;

        return null;
    }

    /**
     * A quantity the model may have left out. Null with $failed false when it did; null with $failed
     * true when it said something that is not a positive quantity.
     */
    private function optional_quantity(mixed $raw, ?bool &$failed): ?string
    {
        $failed = false;

        if (! $this->present($raw)) {
            return null;
        }

        $quantity = $this->parse_quantity($raw);

        if ($quantity === null) {
            $failed = true;
        }

        return $quantity;
    }

    /**
     * A positive quantity at the business's scale, or null. The only reader of a quantity here is
     * Sale_lib::normalize_weight_input(): "0,735" and "0.735" are both 0.735, "1e3", "-1", "dos" and
     * "1.234,5" are nothing. Rounded half up, not cut: "0.7355" is 0.736.
     */
    private function parse_quantity(mixed $raw): ?string
    {
        if (is_int($raw)) {
            $text = (string) $raw;
        } elseif (is_float($raw)) {
            if (! is_finite($raw)) {
                return null;
            }

            $text = rtrim(rtrim(number_format($raw, 6, '.', ''), '0'), '.');
            $text = $text === '' ? '0' : $text;
        } elseif (is_string($raw)) {
            $text = $raw;
        } else {
            return null;
        }

        $normalized = Sale_lib::normalize_weight_input($text);

        if ($normalized === null) {
            return null;
        }

        $scale   = $this->scale();
        $rounded = bcadd($normalized, '0.' . str_repeat('0', $scale) . '5', $scale);

        if (bccomp($rounded, '0', $scale) <= 0 || bccomp($rounded, self::MAX_QUANTITY, $scale) > 0) {
            return null;
        }

        return $rounded;
    }

    /**
     * True for a quantity the seller typed as zero ("0", "0,0"). Not a valid quantity, but for an edit
     * it means "take the line out".
     */
    private function is_zero(string $raw): bool
    {
        $normalized = Sale_lib::normalize_weight_input($raw);

        return $normalized !== null && bccomp($normalized, '0', 6) === 0;
    }

    /**
     * A plain decimal with nothing after the point but zeros: "2", "2.000". Only a product sold by
     * weight may take anything else. A unit product at "1.5" would be shown rounded to the business's
     * quantity decimals ("2" with none) and loaded as 1.5: what is approved must be what is loaded.
     */
    private static function is_whole(string $quantity): bool
    {
        return preg_match('/^\d+(\.0*)?$/', $quantity) === 1;
    }

    /**
     * Whether a line's product can take $quantity: anything for a weight, a whole number otherwise. A
     * line whose product is gone is held to the stricter rule.
     */
    private function fits_line(array $line, string $quantity): bool
    {
        $item_id = (int) $line['item_id'];
        $info    = $this->lines->get_items_info([$item_id])[$item_id] ?? null;

        return self::is_whole($quantity) || ($info !== null && Item::unit_of_measure_is_weight($info['unit_of_measure']));
    }

    /**
     * Takes a line out of an order already locked and open (inside write_while_open()).
     */
    private function remove_open_line(int $order_id, int $line_id): bool
    {
        if (! $this->lines->remove_line($order_id, $line_id)) {
            return $this->refuse(self::REASON_BAD_LINE);
        }

        $this->orders->touch($order_id);

        return true;
    }

    /**
     * A decimal column value at exactly $scale decimals, for version_of(): "2", "2.0" and "2.000" are
     * the same quantity and must hash the same. Anything that is not a plain number (it cannot come
     * from a DECIMAL column) is kept as it is rather than thrown on.
     */
    private static function fixed(string $value, int $scale): string
    {
        return preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 ? bcadd($value, '0', $scale) : $value;
    }

    /**
     * Records why a seller's edit or answer was refused, and answers false.
     */
    private function refuse(string $reason): bool
    {
        $this->last_error = $reason;

        return false;
    }

    private function scale(): int
    {
        return min(Item_quantity::quantity_scale(), self::COLUMN_SCALE);
    }

    /**
     * Text from the model, kept as it is (escaping is the view's job) but made safe to store: valid
     * UTF-8, no control characters, cut to the column's 255.
     */
    private function clean_text(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub($value));

        return mb_substr(trim($value), 0, 255);
    }

    /**
     * A rejected operation as it is recorded: the operation itself when it is an array, else a note of
     * what arrived.
     */
    private function describe_op(mixed $op): array
    {
        if (is_array($op)) {
            return $op;
        }

        return ['value' => is_scalar($op) ? mb_substr((string) $op, 0, 100) : gettype($op)];
    }

    // ---------------------------------------------------------------------------------------------
    // Building the state
    // ---------------------------------------------------------------------------------------------

    /**
     * The questions the database holds, minus any entry that is not a question: the column is JSON
     * written by this class, but a row read must never be able to break the panel.
     *
     * @return list<array>
     */
    private function well_formed_questions(array $stored): array
    {
        $questions = [];

        foreach ($stored as $question) {
            if (! is_array($question) || ! isset($question['question_id'], $question['kind'])) {
                continue;
            }

            if (! in_array($question['kind'], ['choice', 'weight', 'not_found'], true)) {
                continue;
            }

            if ($question['kind'] === 'choice') {
                $question['candidate_item_ids'] = array_values(array_filter(
                    array_map('intval', is_array($question['candidate_item_ids'] ?? null) ? $question['candidate_item_ids'] : []),
                    static fn (int $id): bool => $id > 0,
                ));
            }

            $questions[] = $question;
        }

        return $questions;
    }

    private function question_state(array $question, array $infos, int $location, array $cart): ?array
    {
        $base = [
            'question_id' => (int) $question['question_id'],
            'kind'        => $question['kind'],
            'heard'       => (string) ($question['heard'] ?? ''),
        ];

        if ($question['kind'] === 'not_found') {
            return $base;
        }

        if ($question['kind'] === 'weight') {
            $info = $infos[(int) ($question['item_id'] ?? 0)] ?? null;

            if ($info === null) {
                return null;
            }

            return $base + [
                'item_id' => (int) $info['item_id'],
                'name'    => (string) $info['name'],
                'unit'    => Item::unit_of_measure_symbol($info['unit_of_measure']),
            ];
        }

        $quantity   = $question['quantity'] ?? null;
        $quantity   = is_string($quantity) && $quantity !== '' ? $quantity : '1';
        $candidates = [];

        foreach ($question['candidate_item_ids'] as $candidate_id) {
            $info = $infos[$candidate_id] ?? null;

            if ($info === null || ! $this->is_orderable_row($info)) {
                continue;
            }

            $candidates[] = [
                'item_id'            => $candidate_id,
                'name'               => (string) $info['name'],
                'unit_price_display' => to_currency((string) $info['unit_price']),
                'stock_warning'      => $this->stock_warning($info, $location, $cart, $quantity),
            ];
        }

        return $base + ['quantity' => $this->trim_zeros($quantity), 'candidates' => $candidates];
    }

    private function is_orderable_row(array $info): bool
    {
        return (int) $info['deleted'] === 0 && in_array((int) $info['item_type'], Item::ORDERABLE_ITEM_TYPES, true);
    }

    /**
     * The total of the order and whether it can be trusted.
     *
     * @return array{0: ?string, 1: string, 2: bool} total, total_display, quoted
     */
    private function total(array $order_lines, array $infos, array $context, int $location, array $cart): array
    {
        $unavailable = [null, lang('Sales_agent.orders_total_unavailable'), false];

        $quote_lines = array_map(static fn (array $line): array => [
            'line_id'  => (int) $line['sales_agent_order_line_id'],
            'item_id'  => (int) $line['item_id'],
            'quantity' => (string) $line['quantity'],
        ], $order_lines);

        $scale = max(2, totals_decimals());

        if ($quote_lines === []) {
            $zero = bcadd('0', '0', $scale);

            return [$zero, to_currency($zero), true];
        }

        try {
            $quote = $this->pricing()->quote(
                $cart,
                $quote_lines,
                $location,
                (int) ($context['customer_id'] ?? NEW_ENTRY),
                (string) ($context['discount'] ?? '0'),
                (int) ($context['discount_type'] ?? PERCENT),
            );
        } catch (Throwable $e) {
            log_message('critical', 'Agente de ventas (total del pedido): ' . $e->getMessage());

            return $unavailable;
        }

        if (($quote['failed'] ?? []) !== [] || ! isset($quote['added'])) {
            return $unavailable;
        }

        $total = $this->round_money((string) $quote['added'], $scale);

        return [$total, to_currency($total), true];
    }

    /**
     * Rounds half away from zero to $scale decimals; bcadd() alone cuts.
     */
    private function round_money(string $amount, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';

        return str_starts_with($amount, '-')
            ? bcsub($amount, $half, $scale)
            : bcadd($amount, $half, $scale);
    }

    /**
     * "2.000" is "2" and "0.735" stays: the quantity as a plain number, for the panel and the model.
     */
    private function trim_zeros(string $quantity): string
    {
        if (! str_contains($quantity, '.')) {
            return $quantity;
        }

        $trimmed = rtrim(rtrim($quantity, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    /**
     * The quantity as the register shows a line: a weight is never shown with fewer decimals than it has
     * (register.php, $format_line_quantity), the rest with the business's quantity decimals.
     *
     * Never with fewer decimals than will be loaded, either: a unit line holds whole numbers
     * (is_whole()), but one stored before that rule, or whose product stopped being sold by weight,
     * shows every decimal it has instead of being rounded to what the business displays.
     */
    private function quantity_display(string $quantity, bool $by_weight): string
    {
        $config   = config(OSPOS::class)->settings;
        $trimmed  = $this->trim_zeros($quantity);
        $fraction = str_contains($trimmed, '.') ? strlen(substr($trimmed, strpos($trimmed, '.') + 1)) : 0;

        if (! $by_weight && $fraction <= (int) ($config['quantity_decimals'] ?? 0)) {
            return to_quantity_decimals($quantity);
        }

        $digits    = max($by_weight ? Item_quantity::quantity_scale() : 0, $fraction);
        $formatter = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $digits);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $digits);

        if (empty($config['thousands_separator'])) {
            $formatter->setTextAttribute(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, '');
        }

        return (string) $formatter->format((float) $quantity);
    }

    /**
     * Above the business's threshold (sales_agent_quantity_alert, 20 by default). Not blocked, only
     * flagged. Applied to weights too: "queso 500" meaning grams would otherwise go in as 500 kilos.
     */
    private function is_unusual(string $quantity): bool
    {
        $threshold = (string) (config(OSPOS::class)->settings['sales_agent_quantity_alert'] ?? self::UNUSUAL_QUANTITY_DEFAULT);
        $threshold = Sale_lib::normalize_weight_input($threshold) ?? self::UNUSUAL_QUANTITY_DEFAULT;

        return bccomp($quantity, $threshold, 6) > 0;
    }

    /**
     * The till's stock warning for this product, with the same rule and texts as Sale_lib::out_of_stock(),
     * but resolving the product by id: out_of_stock() reads its argument as a printed code first, and the
     * order holds ids.
     *
     * What counts as already taken is what the account's cart holds of the product plus $quantity, the
     * amount about to be added.
     */
    private function stock_warning(array $info, int $location, array $cart, string $quantity): string
    {
        if ((int) $info['stock_type'] !== HAS_STOCK) {
            return '';
        }

        $item_id = (int) $info['item_id'];
        $row     = model(Item_quantity::class, false)->get_item_quantity($item_id, $location);
        $stock   = (string) ($row->quantity ?? 0);
        $taken   = $quantity;

        foreach ($cart as $cart_line) {
            if ((int) ($cart_line['item_id'] ?? 0) === $item_id && (int) ($cart_line['item_location'] ?? 0) === $location) {
                $taken = bcadd($taken, (string) $cart_line['quantity'], 6);
            }
        }

        $left = bcsub($stock, $taken, 6);

        if (bccomp($left, '0', 6) < 0) {
            return lang('Sales.quantity_less_than_zero');
        }

        if (bccomp($left, (string) $info['reorder_level'], 6) < 0) {
            return lang('Sales.quantity_less_than_reorder_level');
        }

        return '';
    }
}
