<?php

namespace App\Libraries;

use App\Models\Item;
use App\Models\Sales_agent_order;
use App\Models\Sales_agent_order_line;
use Throwable;

/**
 * The register's side of the sales agent: the approved order goes into the account, whole or not
 * at all.
 *
 * The order the seller dictated lives OUTSIDE the cart (sales_agent_orders) until they approve it.
 * apply() checks that it can still be loaded as it was shown -- this session's, still open, nothing
 * left to answer, the same account, the same prices, the same lines (its version) -- and only then
 * adds its lines with the till's own logic (Register_line_adder): the catalogue price of this
 * instant, no deleted products, the discount the cashier would get typing the product, a kit with
 * its ingredients. If any line cannot go in, the cart is put back exactly as it was.
 *
 * It does not autosave and it does not decide which sale the order belongs to: that is Sales's
 * (postAgentApply(), postComplete()), which owns the tab and the session. Same split as
 * Order_ticket_register and Presale_register.
 *
 * NEVER THROWS INTO THE REGISTER. Whatever fails is logged as critical and answered with the
 * harmless value: a cart left as it was and `add_failed`. OBSERVAR NO PUEDE TUMBAR LO OBSERVADO.
 *
 * See docs/Tecnico/agente-de-ventas.md §7 and agente-de-ventas-contratos.md §4 (carril D).
 */
class Sales_agent_register
{
    /**
     * Questions that stop the order from being loaded: the seller still has to pick a product or
     * give a weight. A `not_found` is only a notice the seller dismisses.
     */
    private const BLOCKING_QUESTIONS = ['choice', 'weight'];

    /**
     * The approval paths sales_agent_orders.approved_via records.
     */
    private const APPROVED_VIA = ['button', 'voice'];

    /**
     * Prices are stored with two decimals (items.unit_price, unit_price_shown).
     */
    private const PRICE_SCALE = 2;

    /**
     * Checks and loads the order into the cart of $sale_lib, all or nothing.
     *
     * The checks run in the order of docs/Tecnico/agente-de-ventas.md §7.2 (the switch, the
     * permission and the presale delivery are the controller's), and the first that fails is the
     * answer, before the cart is touched:
     *
     *  not_found          no such order, or it belongs to another session
     *  not_open / expired it was applied, cancelled or failed already / it was left too long
     *  pending_questions  a choice or a weight is still unanswered
     *  empty              no lines
     *  wrong_mode         the register is not in plain sale mode
     *  wrong_account      the account on screen is not the one the order was taken for
     *  price_changed      a catalogue price moved since it was shown: the lines are updated to the
     *                     new prices so the panel shows them, and the seller approves again
     *  changed            once claimed, the order is not what the panel showed: its version is not
     *                     $context['order_version'] (or none was sent). Released, cart untouched;
     *                     the seller looks at it again
     *  add_failed         a line could not go in (the cart is as it was), or anything threw
     *
     * Once every check passes, the order is CLAIMED atomically (Sales_agent_order::claim_for_apply(),
     * open -> applying) before the cart is touched; an approval that finds it already taken answers
     * not_open. Then it is read again -- nothing can write it any more, every edit locks the row and
     * needs `open` -- and its version (Sales_agent_orders::version_of()) must be the one the panel
     * showed; exactly those lines, read after the claim, are what is loaded. When the load fails the
     * claim is released (back to open). When it succeeds the order
     * stays `applying` and the CALLER finishes it: mark_applied() once the account is saved, or
     * release() if saving the tab failed. If neither happens -- the request died, or recording
     * `applied` failed -- the order stays `applying` and is never offered again: the price of that
     * rare case is dictating it anew, never loading it twice.
     *
     * `warnings` are the register's stock warnings of what was added, one per product, with its
     * name. `order` is the order with its `lines`, or null when there is none to show.
     *
     * @param array{item_location: int, customer_id: int, discount: string, discount_type: int, dinner_table_id: ?int, mode: string, session_token_hash: string, order_version: string} $context
     *
     * @return array{ok: bool, error: string, warnings: list<string>, order: ?array}
     */
    public function apply(Sale_lib $sale_lib, int $order_id, array $context): array
    {
        $order   = null;
        $before  = null;
        $claimed = false;

        try {
            $order = $this->own_order($order_id, (string) ($context['session_token_hash'] ?? ''));

            if ($order === null) {
                return self::result('not_found', null);
            }

            $error = $this->refusal($order, $context);

            if ($error !== '') {
                return self::result($error, $order);
            }

            if ($this->update_changed_prices($order)) {
                $order['lines'] = model(Sales_agent_order_line::class)->get_lines($order_id);

                return self::result('price_changed', $order);
            }

            // Taken for this approval before the cart is touched. Another approval of the same order
            // that got here first -- or one already finished -- leaves nothing to take.
            if (! model(Sales_agent_order::class)->claim_for_apply($order_id, (string) $context['session_token_hash'])) {
                return self::result('not_open', $order);
            }

            $claimed = true;

            // Read again now that it is claimed: from here on nothing can write it (every edit locks
            // the row and needs `open`), so this is exactly what will be loaded. It must be what the
            // panel showed -- a slow model answer that finished after the panel was drawn, or a line
            // written between the first read and the claim, changes the version.
            $claimed_order = $this->own_order($order_id, (string) $context['session_token_hash']);
            $expected      = (string) ($context['order_version'] ?? '');

            if ($claimed_order === null
                || $expected === ''
                || ! hash_equals(Sales_agent_orders::version_of($claimed_order['lines'], $claimed_order['pending_questions']), $expected)) {
                $this->release($order_id);
                $claimed = false;
                $order   = $claimed_order ?? $order;

                $order['status'] = Sales_agent_order::STATUS_OPEN;

                return self::result('changed', $order);
            }

            $order           = $claimed_order;
            $order['status'] = Sales_agent_order::STATUS_APPLYING;

            // The same version as shown already implies this, but it costs nothing to be sure that
            // what is about to be loaded has nothing left to answer.
            $unfinished = $this->unfinished($order);

            if ($unfinished !== '') {
                $this->release($order_id);
                $claimed         = false;
                $order['status'] = Sales_agent_order::STATUS_OPEN;

                return self::result($unfinished, $order);
            }

            $before        = $sale_lib->get_cart();
            $item_location = (int) ($context['item_location'] ?? 0);
            $adder         = new Register_line_adder();
            $options       = [
                'include_deleted'    => false,
                'discount'           => (string) ($context['discount'] ?? '0'),
                'discount_type'      => (int) ($context['discount_type'] ?? PERCENT),
                'merge_kit_discount' => true,
            ];

            foreach ($order['lines'] as $line) {
                $quantity = (string) $line['quantity'];
                // A quantity that is not a positive plain number is not something the till would sell.
                $sellable = preg_match('/^\d+(\.\d+)?$/', $quantity) === 1 && bccomp($quantity, '0', 3) > 0;

                if (! $sellable || ! $adder->add($sale_lib, (int) $line['item_id'], $quantity, $item_location, $options)) {
                    $sale_lib->set_cart($before);
                    $this->release($order_id);
                    $order['status'] = Sales_agent_order::STATUS_OPEN;

                    return self::result('add_failed', $order);
                }
            }

            $warnings = $this->stock_warnings($sale_lib, $before, $item_location);

            return ['ok' => true, 'error' => '', 'warnings' => $warnings, 'order' => $order];
        } catch (Throwable $e) {
            $this->log('apply', $order_id, $e);

            if ($before !== null) {
                try {
                    $sale_lib->set_cart($before);
                } catch (Throwable $restore) {
                    $this->log('apply, restore', $order_id, $restore);
                }
            }

            if ($claimed) {
                $this->release($order_id);
            }

            return self::result('add_failed', $order);
        }
    }

    /**
     * The approval that apply() answered ok for did not reach the account after all -- the tab
     * could not be saved and the cart was put back: the order is open again, to approve again.
     * Only an order in STATUS_APPLYING is touched.
     */
    public function release(int $order_id): void
    {
        try {
            model(Sales_agent_order::class)->release_claim($order_id);
        } catch (Throwable $e) {
            $this->log('release', $order_id, $e);
        }
    }

    /**
     * The order went into the account. $sale_id when the sale is already known (a real table,
     * autosaved); null when the cart lives only in the session and the sale is linked on
     * completion (link_sale()). Anything but `voice` is recorded as `button`. If this fails the
     * order stays `applying`, which is never offered again (see apply()).
     */
    public function mark_applied(int $order_id, string $approved_via, ?int $sale_id): void
    {
        try {
            // Only from `applying`, the claim apply() left: an order released, cancelled or already
            // applied is not rewritten.
            $marked = model(Sales_agent_order::class)->mark_applied($order_id, [
                'approved_via' => in_array($approved_via, self::APPROVED_VIA, true) ? $approved_via : 'button',
                'applied_at'   => date('Y-m-d H:i:s'),
                'sale_id'      => $sale_id !== null && $sale_id > 0 ? $sale_id : null,
            ]);

            if (! $marked) {
                log_message('error', 'Agente de ventas (mark_applied, pedido ' . $order_id . '): el pedido no estaba en applying; no se marcó.');
            }
        } catch (Throwable $e) {
            $this->log('mark_applied', $order_id, $e);
        }
    }

    /**
     * On completing a sale whose cart lived only in the session (Delivery, Take Away, no tables):
     * the applied order now belongs to that sale. Only an applied order without a sale is linked;
     * anything else is left alone.
     */
    public function link_sale(int $order_id, int $sale_id): void
    {
        if ($order_id <= 0 || $sale_id <= 0) {
            return;
        }

        try {
            $orders = model(Sales_agent_order::class);
            $order  = $orders->get_order($order_id);

            if ($order === null || $order['status'] !== Sales_agent_order::STATUS_APPLIED || ! empty($order['sale_id'])) {
                return;
            }

            $orders->set_status($order_id, Sales_agent_order::STATUS_APPLIED, ['sale_id' => $sale_id]);
        } catch (Throwable $e) {
            $this->log('link_sale', $order_id, $e);
        }
    }

    /**
     * The order with its lines, or null when there is none or it is not this session's. Another
     * session's order is answered exactly like a missing one: nothing about it is told.
     */
    private function own_order(int $order_id, string $session_token_hash): ?array
    {
        if ($order_id <= 0 || $session_token_hash === '') {
            return null;
        }

        $order = model(Sales_agent_order::class)->get_order($order_id);

        if ($order === null || ! hash_equals((string) $order['session_token_hash'], $session_token_hash)) {
            return null;
        }

        $order['lines'] = model(Sales_agent_order_line::class)->get_lines($order_id);

        return $order;
    }

    /**
     * The first check that fails, or ''. Expiry follows Sales_agent_order::get_open(): an open order
     * untouched for EXPIRY_MINUTES is marked expired on the way in.
     */
    private function refusal(array &$order, array $context): string
    {
        if ($order['status'] === Sales_agent_order::STATUS_EXPIRED) {
            return 'expired';
        }

        if ($order['status'] !== Sales_agent_order::STATUS_OPEN) {
            return 'not_open';
        }

        $updated = strtotime((string) $order['updated_at']);

        if ($updated === false || $updated < time() - Sales_agent_order::EXPIRY_MINUTES * 60) {
            model(Sales_agent_order::class)->set_status((int) $order['sales_agent_order_id'], Sales_agent_order::STATUS_EXPIRED);
            $order['status'] = Sales_agent_order::STATUS_EXPIRED;

            return 'expired';
        }

        $unfinished = $this->unfinished($order);

        if ($unfinished !== '') {
            return $unfinished;
        }

        if (($context['mode'] ?? '') !== 'sale') {
            return 'wrong_mode';
        }

        $order_table   = $order['dinner_table_id'] === null ? null : (int) $order['dinner_table_id'];
        $context_table = isset($context['dinner_table_id']) ? (int) $context['dinner_table_id'] : null;

        if ($order_table !== $context_table) {
            return 'wrong_account';
        }

        return '';
    }

    /**
     * 'pending_questions' while a choice or a weight is unanswered, 'empty' without lines, else ''.
     */
    private function unfinished(array $order): string
    {
        foreach ($order['pending_questions'] as $question) {
            if (is_array($question) && in_array($question['kind'] ?? null, self::BLOCKING_QUESTIONS, true)) {
                return 'pending_questions';
            }
        }

        return $order['lines'] === [] ? 'empty' : '';
    }

    /**
     * Compares each line's price shown with the catalogue's now and writes the new one on the lines
     * that moved. True when any did. A product that can no longer be sold is not a price change:
     * the adder refuses it and the order answers add_failed.
     */
    private function update_changed_prices(array $order): bool
    {
        $items   = model(Item::class);
        $lines   = model(Sales_agent_order_line::class);
        $changed = false;

        foreach ($order['lines'] as $line) {
            $current = $items->get_orderable((int) $line['item_id']);

            if ($current === null) {
                continue;
            }

            $now = (string) $current['unit_price'];

            if (bccomp((string) $line['unit_price_shown'], $now, self::PRICE_SCALE) !== 0) {
                $lines->set_price_shown((int) $order['sales_agent_order_id'], (int) $line['sales_agent_order_line_id'], $now);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * The register's stock warning for every product whose quantity in the cart changed, a kit's
     * ingredients included, prefixed with its name: on the register's screen the warning otherwise
     * says nothing about which product it is.
     *
     * The order is already in the cart when this runs: a failure here costs the warnings, never
     * the load.
     *
     * @return list<string>
     */
    private function stock_warnings(Sale_lib $sale_lib, array $before, int $item_location): array
    {
        try {
            $before_quantities = self::quantities($before, $item_location);
            $after_quantities  = self::quantities($sale_lib->get_cart(), $item_location);
            $warnings          = [];

            foreach ($after_quantities as $item_id => [$quantity, $name]) {
                if (isset($before_quantities[$item_id]) && bccomp($before_quantities[$item_id][0], $quantity, 3) === 0) {
                    continue;
                }

                $warning = $sale_lib->out_of_stock($item_id, $item_location);

                if ($warning !== '') {
                    $warnings[] = $name . ': ' . $warning;
                }
            }

            return $warnings;
        } catch (Throwable $e) {
            $this->log('stock_warnings', 0, $e);

            return [];
        }
    }

    /**
     * Total quantity and name of each product in a cart, at one location.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function quantities(array $cart, int $item_location): array
    {
        $quantities = [];

        foreach ($cart as $line) {
            if ((int) ($line['item_location'] ?? 0) !== $item_location) {
                continue;
            }

            $item_id  = (int) $line['item_id'];
            $previous = $quantities[$item_id][0] ?? '0';

            $quantities[$item_id] = [bcadd($previous, (string) $line['quantity'], 3), (string) ($line['name'] ?? '')];
        }

        return $quantities;
    }

    /**
     * @return array{ok: bool, error: string, warnings: list<string>, order: ?array}
     */
    private static function result(string $error, ?array $order): array
    {
        return ['ok' => false, 'error' => $error, 'warnings' => [], 'order' => $order];
    }

    private function log(string $where, int $order_id, Throwable $e): void
    {
        log_message('critical', 'Agente de ventas (' . $where . ', pedido ' . $order_id . '): ' . $e->getMessage());
    }
}
