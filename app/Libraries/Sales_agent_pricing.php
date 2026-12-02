<?php

namespace App\Libraries;

use Throwable;

/**
 * What a sales agent order adds to the account, to the cent, without touching the account.
 *
 * WHY NOT A SUM OF LINES
 *
 * The seller approves a total, and the till must then charge that total. A sum of quantity × price
 * is not it: in a kit priced by its parts the components carry price too, a product already in the
 * account is added to its own line at THAT line's price and discount, the discount of a kit is
 * combined with the customer's, and the taxes the price does not include are worked out over the
 * whole cart and rounded by group. Any copy of those rules here would be right until one of them
 * changed.
 *
 * So there is no copy. The order's lines are added -- through Register_line_adder, the same function
 * that will load them when the seller approves -- to a Sale_lib that keeps its cart in memory, seeded
 * with a copy of the account's cart, and the till's own Tax_lib::get_taxes() and
 * Sale_lib::get_totals() give the total before and after. The difference is what the order adds.
 * Presale_register::register_charge() is the precedent.
 *
 * THE SESSION IS NEVER WRITTEN
 *
 * The cashier's sale lives in the session, and this runs while it is open -- from the agent's own
 * requests too, after Session::close(), where a write would be lost without a word. Everything
 * Sale_lib reads or writes in the session on this path is answered from memory instead; see
 * sale_lib_for().
 */
class Sales_agent_pricing
{
    /**
     * How much the order adds to the account, exact (kits and taxes as the till works them out).
     *
     * The lines go in as the agent will load them: the catalogue price of this instant, no deleted
     * products, the given discount -- the one Sales::_effective_discount() answers for the account --
     * combined with a kit's own as Sales::postAdd() does.
     *
     * A line the till cannot add -- the product is gone, a component of its kit is, the quantity is
     * not a number -- is listed in `failed` and adds nothing: whatever part of it went in is taken
     * back out before the next line.
     *
     * The three amounts are the till's unrounded total (Sale_lib::get_totals()['total']) at the
     * scale Load_config sets on every request, max(2, currency decimals + tax decimals), which is
     * set here too so the figure does not depend on who calls. Formatting them is the caller's.
     * Cash rounding is not applied: it depends on how the sale ends up being paid.
     *
     * Not wrapped in try/catch as a whole: there is no harmless value for an amount of money. If
     * the totals cannot be worked out this throws, and the caller decides what the screen shows.
     *
     * @param array                                                     $base_cart   copy of the account's cart, as Sale_lib::get_cart() returns it
     * @param list<array{line_id: int, item_id: int, quantity: string}> $lines
     * @param int                                                       $customer_id the account's customer; NEW_ENTRY (or anything not positive) for none
     *
     * @return array{added: string, base_total: string, total: string, failed: list<int>} failed = line_id of the lines the till could not add
     */
    public function quote(array $base_cart, array $lines, int $item_location, int $customer_id, string $discount, int $discount_type): array
    {
        helper('locale');

        $ambient_scale = bcscale();
        $scale         = max(2, totals_decimals() + tax_decimals());

        bcscale($scale);

        try {
            $sale_lib = self::sale_lib_for($base_cart, $customer_id > 0 ? $customer_id : NEW_ENTRY);
            // Tax_lib reads the customer and the mode from the Sale_lib it is given.
            $tax_lib = new Tax_lib($sale_lib);
            $adder   = new Register_line_adder();
            $options = [
                'include_deleted'    => false,
                'discount'           => $discount,
                'discount_type'      => $discount_type,
                'merge_kit_discount' => true,
            ];

            $base_total = $this->register_total($sale_lib, $tax_lib);
            $failed     = [];

            foreach ($lines as $line) {
                $line_id = (int) ($line['line_id'] ?? 0);
                $before  = $sale_lib->get_cart();

                try {
                    $added = $adder->add($sale_lib, (int) ($line['item_id'] ?? 0), (string) ($line['quantity'] ?? ''), $item_location, $options);
                } catch (Throwable $e) {
                    log_message('critical', 'Agente de ventas (quote, línea ' . $line_id . '): ' . $e->getMessage());
                    $added = false;
                }

                if (! $added) {
                    // A kit that failed halfway left its first lines in: out they go.
                    $sale_lib->set_cart($before);
                    $failed[] = $line_id;
                }
            }

            $total = $this->register_total($sale_lib, $tax_lib);

            return [
                'added'      => bcsub($total, $base_total, $scale),
                'base_total' => bcadd($base_total, '0', $scale),
                'total'      => bcadd($total, '0', $scale),
                'failed'     => $failed,
            ];
        } finally {
            bcscale($ambient_scale);
        }
    }

    /**
     * The till's total for the cart $sale_lib holds, as Sales::_reload() works it out.
     */
    private function register_total(Sale_lib $sale_lib, Tax_lib $tax_lib): string
    {
        // get_taxes() takes the cart by reference and stamps a display flag on every line: it gets
        // a copy, and the cart being quoted stays as add_item() left it.
        $cart  = $sale_lib->get_cart();
        $taxes = $tax_lib->get_taxes($cart)[0];

        return (string) $sale_lib->get_totals($taxes)['total'];
    }

    /**
     * A Sale_lib whose cart lives in a property and that answers $customer_id, sale mode and no
     * payments, whatever the session holds. Everything else is the till's own code.
     *
     * What add_item(), add_item_kit(), Tax_lib::get_taxes() and get_totals() touch in the session,
     * and what answers instead:
     *
     * - get_cart()            reads `sales_cart`, and WRITES an empty one when there is none
     * - set_cart()            WRITES `sales_cart`
     * - empty_cart()          removes `sales_cart` (not on this path; closed so it never can)
     * - get_customer()        reads `sales_customer`, and WRITES -1 when there is none
     * - get_mode()            reads `sales_mode`; the agent only works in sale mode
     * - get_payments()        reads `sales_payments`
     * - get_payments_total()  reads the payments, and WRITES `cash_mode` when `cash_rounding` is set
     *
     * Left alone: get_totals() reads `cash_rounding` and `cash_mode` straight from the session. They
     * are reads, and they only decide cash_total and what derives from it, not the total used here.
     */
    private static function sale_lib_for(array $cart, int $customer_id): Sale_lib
    {
        return new class ($cart, $customer_id) extends Sale_lib {
            public function __construct(private array $quote_cart, private readonly int $quote_customer_id)
            {
                parent::__construct();
            }

            public function get_cart(): array
            {
                return $this->quote_cart;
            }

            public function set_cart(array $cart_data): void
            {
                $this->quote_cart = $cart_data;
            }

            public function empty_cart(): void
            {
                $this->quote_cart = [];
            }

            public function get_customer(): int
            {
                return $this->quote_customer_id;
            }

            public function get_mode(): string
            {
                return 'sale';
            }

            public function get_payments(): array
            {
                return [];
            }

            public function get_payments_total(): string
            {
                return '0.0';
            }
        };
    }
}
