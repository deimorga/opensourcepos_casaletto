<?php

namespace App\Libraries;

use App\Models\Item;
use App\Models\Item_kit;
use Throwable;

/**
 * One product into a register cart, exactly as the till adds it when the cashier picks it.
 *
 * The single place that knows how, shared by everything that puts products in a cart on somebody's
 * behalf: order tickets (Order_ticket_register) and the sales agent (Sales_agent_register to load
 * the account, Sales_agent_pricing to work out what the order adds). Before this class the logic
 * lived in Order_ticket_register::add_line(); a second copy for the agent would have drifted.
 *
 * THE ID TRAVELS MARKED
 *
 * Sale_lib::add_item() resolves what it is given with Item::get_info_by_id_or_number(), which looks
 * the value up as a PRINTED CODE first and as an item_id only afterwards -- right for what a cashier
 * types or a scanner sends, wrong for a caller that already holds an id. A bare "7" loads the product
 * whose item_number is "7", not product 7: the waiter orders one dish, the seller approves one
 * product, and another one is charged, silently. Every call here passes Item::id_token() ("ID 7"),
 * which the resolver reads as an id and nothing else, deleted items included when asked.
 *
 * That covers the product asked for and a kit's representative item. A kit's COMPONENTS are added by
 * Sale_lib::add_item_kit(), which marks their ids the same way.
 *
 * ALL OR NOTHING
 *
 * A kit goes in as several lines. When one of them cannot be added -- or Sale_lib throws halfway --
 * the cart is put back exactly as it was and the answer is false: a half kit never stays behind.
 * It used to stay, and an order ticket's tab was then autosaved with the kit's representative item
 * and no ingredients, and the same dish (still unbilled) was added again on every redraw. What was
 * thrown is logged as critical and not passed on: each caller only has to read the boolean.
 *
 * A DELETED INGREDIENT DOES NOT STOP THE KIT
 *
 * A kit's components always go in with include_deleted, whoever calls. At the till (postAdd()) a
 * component that fails leaves the kit's own line in the cart and the dish is charged; here a failed
 * component reverts the whole kit, so without this a recipe with one deleted ingredient -- Casaletto
 * has them -- would never be charged at all, from order tickets or from the agent. Whether the KIT
 * may be sold is decided by its representative item, under the caller's include_deleted.
 */
class Register_line_adder
{
    /**
     * Scale for comparing two discounts. Discounts are stored with two decimals; the ambient bcmath
     * scale depends on who is calling and can be zero.
     */
    private const DISCOUNT_SCALE = 4;

    /**
     * Adds $quantity of the product $item_id to the cart of $sale_lib.
     *
     * A normal product goes through add_item() at the catalogue price. A kit -- its representative
     * item has item_type ITEM_KIT -- goes the way Sales::postAdd() adds one: the representative item
     * in PRICE_MODE_KIT with the kit's price and print options, then its components through
     * add_item_kit(). One deliberate difference with postAdd(): it adds the components once whatever
     * the kit quantity; here the quantity is add_item_kit()'s multiplier, so two kits deduct the
     * ingredients of two.
     *
     * Options:
     * - include_deleted (bool, false): also add a product that has been deleted. Order tickets pass
     *   true -- the dish was ordered while it existed and still has to be charged, the way
     *   copy_entire_sale() reloads a tab. It reaches the product and a kit's representative item. A
     *   kit's components are always added deleted or not (see the class comment).
     * - discount (string, '0') and discount_type (int, PERCENT): the discount of a normal product.
     *   The till passes the business default or the selected customer's (Sales::_effective_discount()).
     * - merge_kit_discount (bool, false): how a kit is discounted. With false the kit carries only
     *   its own kit_discount, whatever `discount` says -- what order tickets have always done. With
     *   true the given discount is combined with the kit's as Sales::postAdd() does: same type, the
     *   larger of the two; different types, the kit's.
     *
     * The quantity is not judged here (zero, negative for a return): that belongs to the caller, as
     * it does at the till. It only has to be a plain decimal number.
     *
     * @param array{include_deleted?: bool, discount?: string, discount_type?: int, merge_kit_discount?: bool} $options
     *
     * @return bool false when the product, or any line of a kit, could not be added; the cart is
     *              then exactly as it was before the call
     */
    public function add(Sale_lib $sale_lib, int $item_id, string $quantity, int $item_location, array $options = []): bool
    {
        if ($item_id <= 0 || ! self::is_decimal($quantity)) {
            return false;
        }

        $before = $sale_lib->get_cart();

        try {
            $added = $this->add_lines($sale_lib, $item_id, $quantity, $item_location, $options);
        } catch (Throwable $e) {
            log_message('critical', 'Register_line_adder (item ' . $item_id . '): ' . $e->getMessage());
            $added = false;
        }

        if (! $added) {
            $sale_lib->set_cart($before);
        }

        return $added;
    }

    /**
     * The lines themselves; add() keeps the cart it had and puts it back when this answers false
     * or throws.
     *
     * @param array{include_deleted?: bool, discount?: string, discount_type?: int, merge_kit_discount?: bool} $options
     */
    private function add_lines(Sale_lib $sale_lib, int $item_id, string $quantity, int $item_location, array $options): bool
    {
        $include_deleted    = (bool) ($options['include_deleted'] ?? false);
        $discount           = self::decimal_or_zero((string) ($options['discount'] ?? '0'));
        $discount_type      = (int) ($options['discount_type'] ?? PERCENT);
        $merge_kit_discount = (bool) ($options['merge_kit_discount'] ?? false);

        // add_item() takes the item and the discount by reference and rewrites both.
        $token = Item::id_token($item_id);
        $item  = model(Item::class)->get_info($item_id);

        if ((int) ($item->item_type ?? ITEM) !== ITEM_KIT) {
            return $sale_lib->add_item($token, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_STANDARD, null, null, null, null, null, null, $include_deleted);
        }

        $item_kits   = model(Item_kit::class);
        $item_kit_id = $item_kits->get_item_kit_id_for_item_id($item_id);

        if ($item_kit_id === null) {
            return false;
        }

        $kit = $item_kits->get_info($item_kit_id);

        // Item_kit::get_info() matches the kit's id OR its code, and answers an object of empty
        // strings when that is not exactly one kit (this kit's id is another kit's code). Nothing
        // can be priced from that.
        if ((int) $kit->item_kit_id !== $item_kit_id) {
            return false;
        }

        $kit_discount      = self::decimal_or_zero((string) $kit->kit_discount);
        $kit_discount_type = (int) $kit->kit_discount_type;

        if (! $merge_kit_discount || $discount_type !== $kit_discount_type) {
            $discount      = $kit_discount;
            $discount_type = $kit_discount_type;
        } elseif (bccomp($kit_discount, $discount, self::DISCOUNT_SCALE) > 0) {
            $discount = $kit_discount;
        }

        $price_option = (int) $kit->price_option;
        $print_option = (int) $kit->print_option;

        if (! $sale_lib->add_item($token, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_KIT, $price_option, $print_option, null, null, null, null, $include_deleted)) {
            return false;
        }

        $stock_warning = null;

        // $discount is what add_item() left of it: with a fixed discount, the part the kit's own
        // line did not use is what its components get. The two options go as booleans because that
        // is what add_item_kit() declares, and what the till ends up passing. The components go in
        // deleted or not: a sellable kit is charged whole (see the class comment).
        return $sale_lib->add_item_kit((string) $item_kit_id, $item_location, (float) $discount, (string) $discount_type, (bool) $price_option, (bool) $print_option, $stock_warning, $quantity, [], true);
    }

    /**
     * A plain decimal number, the only thing bcmath takes: Sale_lib multiplies the quantity with it
     * and throws on anything else.
     */
    private static function is_decimal(string $value): bool
    {
        return preg_match('/^-?\d+(\.\d+)?$/', $value) === 1;
    }

    private static function decimal_or_zero(string $value): string
    {
        return self::is_decimal($value) ? $value : '0';
    }
}
