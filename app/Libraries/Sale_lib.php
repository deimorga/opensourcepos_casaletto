<?php

namespace app\Libraries;

use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Dinner_table;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Enums\Rounding_mode;
use App\Models\Sale;
use CodeIgniter\Session\Session;
use App\Models\Stock_location;
use Config\OSPOS;
use ReflectionException;

/**
 * Sale library
 *
 * Library with utilities to manage sales
 */
class Sale_lib
{
    private const KEY_SHORTCUT_DEFAULTS = [
        'cancel'    => ['value' => '27 | ESC', 'code' => 27, 'label' => 'ESC'],
        'items'     => ['value' => '49 | ALT + 1', 'code' => 49, 'label' => 'ALT + 1'],
        'customers' => ['value' => '50 | ALT + 2', 'code' => 50, 'label' => 'ALT + 2'],
        'suspend'   => ['value' => '51 | ALT + 3', 'code' => 51, 'label' => 'ALT + 3'],
        'suspended' => ['value' => '52 | ALT + 4', 'code' => 52, 'label' => 'ALT + 4'],
        'amount'    => ['value' => '53 | ALT + 5', 'code' => 53, 'label' => 'ALT + 5'],
        'payment'   => ['value' => '54 | ALT + 6', 'code' => 54, 'label' => 'ALT + 6'],
        'complete'  => ['value' => '55 | ALT + 7', 'code' => 55, 'label' => 'ALT + 7'],
        'finish'    => ['value' => '56 | ALT + 8', 'code' => 56, 'label' => 'ALT + 8'],
        'help'      => ['value' => '57 | ALT + 9', 'code' => 57, 'label' => 'ALT + 9'],
    ];

    private Attribute $attribute;
    private Customer $customer;
    private Dinner_table $dinner_table;
    private Item $item;
    private Item_kit $item_kit;
    private Item_kit_items $item_kit_items;
    private Item_quantity $item_quantity;
    private Item_taxes $item_taxes;
    private Sale $sale;
    private Stock_location $stock_location;
    private Session $session;
    private array $config;

    /**
     * Session key holding the item that is waiting for its weight.
     */
    private const WEIGHT_ENTRY_KEY = 'sales_weight_entry';

    /**
     * Session key holding the presale whose delivery is the cart on screen. Cleared by clear_all(),
     * so anything that replaces the cart also forgets it. See App\Libraries\Presale_register.
     */
    private const PRESALE_KEY = 'sales_presale_id';

    /**
     * A round number this long, typed with no decimal separator, is not a
     * weight: it is a barcode that a scanner fired into the weight field while
     * that field had the focus -- which it does, by design, for exactly as long
     * as the register is waiting to be told a weight.
     *
     * Eight digits is the shortest standard retail barcode (EAN-8), and no shop
     * weighs ten million kilos of anything, so the two ranges do not overlap.
     *
     * This is a barcode-shaped guard, not a scale limit. What a particular
     * scale can weigh, and in what steps, belongs to that scale's configuration
     * and not to this code -- the next customer will have a different one.
     */
    private const BARCODE_DIGITS = 8;

    public function __construct()
    {
        $this->session = session();

        $this->attribute = model(Attribute::class);
        $this->customer = model(Customer::class);
        $this->dinner_table = model(Dinner_table::class);
        $this->item = model(Item::class);
        $this->item_kit = model(Item_kit::class);
        $this->item_kit_items = model(Item_kit_items::class);
        $this->item_quantity = model(Item_quantity::class);
        $this->item_taxes = model(Item_taxes::class);
        $this->sale = model(Sale::class);
        $this->stock_location = model(Stock_location::class);
        $this->config = config(OSPOS::class)->settings;
    }

    /**
     * @return array
     */
    public function get_line_sequence_options(): array
    {
        return [
            '0' => lang('Sales.entry'),
            '1' => lang('Sales.group_by_type'),
            '2' => lang('Sales.group_by_category')
        ];
    }

    /**
     * @return array
     */
    public function get_register_mode_options(): array
    {
        $register_modes = [];

        if (!$this->config['invoice_enable']) {
            $register_modes['sale'] = lang('Sales.sale');
        } else {
            $register_modes['sale'] = lang('Sales.receipt');
            $register_modes['sale_quote'] = lang('Sales.quote');

            if ($this->config['work_order_enable']) {
                $register_modes['sale_work_order'] = lang('Sales.work_order');
            }

            $register_modes['sale_invoice'] = lang('Sales.invoice');
        }

        $register_modes['return'] = lang('Sales.return');

        return $register_modes;
    }

    private const ALLOWED_INVOICE_TYPES = [
        'invoice',
        'tax_invoice',
        'custom_invoice',
        'custom_tax_invoice'
    ];

    private const ALLOWED_RECEIPT_TEMPLATES = [
        'receipt_default',
        'receipt_short'
    ];

    public function get_invoice_type_options(): array
    {
        $invoice_types = [];
        $invoice_types['invoice'] = lang('Sales.invoice_type_invoice');
        $invoice_types['tax_invoice'] = lang('Sales.invoice_type_tax_invoice');
        $invoice_types['custom_invoice'] = lang('Sales.invoice_type_custom_invoice');
        $invoice_types['custom_tax_invoice'] = lang('Sales.invoice_type_custom_tax_invoice');
        return $invoice_types;
    }

    /**
     * Returns the available keyboard shortcut choices for the configuration screen.
     *
     * @return array<string, string>
     */
    public function getKeyShortcutsOptions(): array
    {
        $keyShortcuts = [];

        foreach (self::KEY_SHORTCUT_DEFAULTS as $shortcut) {
            $keyShortcuts[$shortcut['value']] = $shortcut['label'];
        }

        return $keyShortcuts;
    }

    /**
     * Returns parsed shortcut bindings from app_config with sensible defaults.
     *
     * @return array<string, array{value:string,code:int,label:string}>
     */
    public function getKeyShortcuts(): array
    {
        $keyboardShortcuts = [];

        foreach (self::KEY_SHORTCUT_DEFAULTS as $name => $default) {
            $value = $this->config["key_$name"] ?? $default['value'];
            $parts = array_map('trim', explode('|', $value, 2));
            $keyboardShortcuts[$name] = [
                'value' => $value,
                'code'  => (int)($parts[0] ?? $default['code']),
                'label' => $parts[1] ?? $default['label']
            ];
        }

        return $keyboardShortcuts;
    }

    public static function isValidInvoiceType(string $invoice_type): bool
    {
        return in_array($invoice_type, self::ALLOWED_INVOICE_TYPES, true);
    }

    /**
     * The papers a receipt can be printed on.
     *
     * The empty string is the shipped value and means "whatever the printer driver says", which is
     * how every till behaved before this existed. It stays first because it is the safe default.
     */
    public const RECEIPT_PAPERS = ['', '58mm', '80mm'];

    /**
     * Millimetres a roll can actually print on, which is NOT the millimetres it is sold as.
     *
     * A 58 mm roll prints on 48 mm and an 80 mm roll on 72 mm: the rest is the margin the mechanism
     * cannot reach. Laying the receipt out at the roll's nominal width is the classic way to lose
     * the right-hand column -- the totals -- off the edge of the paper. The driver of the client's
     * printer confirms it: it reports a printable width of 480 tenths of a millimetre for a paper
     * it calls "58".
     */
    private const PRINTABLE_WIDTH_MM = [
        '58mm' => 48,
        '80mm' => 72
    ];

    /**
     * Answers the printable width for a configured paper, or null when the business has not said.
     *
     * Null is not a failure: it means "leave printing exactly as it was", which is what protects a
     * shop that already prints correctly from a change it never asked for.
     */
    public static function receipt_printable_width_mm(string $receipt_paper): ?int
    {
        return self::PRINTABLE_WIDTH_MM[$receipt_paper] ?? null;
    }

    /**
     * The options for the paper dropdown, labelled for a shopkeeper rather than for a technician.
     */
    public static function get_receipt_paper_options(): array
    {
        return [
            ''     => self::translate_or('Config.receipt_paper_system', 'System default'),
            '58mm' => self::translate_or('Config.receipt_paper_58mm', '58 mm roll'),
            '80mm' => self::translate_or('Config.receipt_paper_80mm', '80 mm roll')
        ];
    }

    /**
     * What the drawer does when a sale is completed.
     *
     * Three states and not a switch, because "abrirlo siempre" y "abrirlo cuando entra efectivo"
     * son dos negocios distintos. Un cajon que salta en un pago con tarjeta se nota enseguida, y
     * en un mostrador que cobra por transferencia no hay ningun billete que guardar.
     *
     * The drawer hangs off the receipt printer by RJ11, so opening it is a control sequence sent to
     * the printer -- NOT a print. That distinction is the whole point: the shop was printing a
     * receipt it did not want, on every sale, purely to reach the cash.
     */
    public const CASH_DRAWER_NEVER = 'never';
    public const CASH_DRAWER_CASH = 'cash';
    public const CASH_DRAWER_ALWAYS = 'always';

    private const CASH_DRAWER_BEHAVIOURS = [
        self::CASH_DRAWER_NEVER,
        self::CASH_DRAWER_CASH,
        self::CASH_DRAWER_ALWAYS
    ];

    /**
     * The configured behaviour, already validated.
     *
     * Anything unknown reads as 'never': a settings map cached from before the migration, or a
     * hand-made request that went around the dropdown. The fallback has to be the state where
     * nothing moves -- a counter with no drawer, or one that sells by delivery, must not have
     * anything change under it.
     */
    public function cash_drawer_behaviour(): string
    {
        return self::sanitizeCashDrawerBehaviour($this->config['open_cash_drawer_behaviour'] ?? null);
    }

    /**
     * Takes anything on purpose: what arrives from the form is whatever the request carried, and a
     * type error here would be a 500 on the settings screen instead of a value falling back.
     */
    public static function sanitizeCashDrawerBehaviour(mixed $behaviour): string
    {
        return in_array($behaviour, self::CASH_DRAWER_BEHAVIOURS, true)
            ? (string)$behaviour
            : self::CASH_DRAWER_NEVER;
    }

    /**
     * The options for the drawer dropdown, labelled for a shopkeeper rather than for a technician.
     */
    public static function get_cash_drawer_options(): array
    {
        return [
            self::CASH_DRAWER_NEVER  => self::translate_or('Config.open_cash_drawer_never', 'Do not open it'),
            self::CASH_DRAWER_CASH   => self::translate_or('Config.open_cash_drawer_cash', 'Only on cash payments'),
            self::CASH_DRAWER_ALWAYS => self::translate_or('Config.open_cash_drawer_always', 'On every sale')
        ];
    }

    /**
     * Whether THIS sale should pop the drawer.
     *
     * It takes the sale's payments rather than reading the session, because the decision belongs to
     * the sale that was just completed and because the caller has already adjusted them: when a
     * sale gives change, a cash line is added even if the customer paid by card -- and that change
     * comes out of the drawer, so it counts.
     *
     * @param array $payments the sale's payment lines, as they were saved
     */
    public function should_open_cash_drawer(array $payments): bool
    {
        $behaviour = $this->cash_drawer_behaviour();

        if ($behaviour === self::CASH_DRAWER_NEVER) {
            return false;
        }

        if ($behaviour === self::CASH_DRAWER_ALWAYS) {
            return true;
        }

        // La clave del arreglo TAMBIEN es el tipo de pago -- asi lo arma add_payment() -- y sirve
        // de respaldo para una linea a la que le falte el campo.
        foreach ($payments as $tipo => $payment) {
            $nombre = is_array($payment) ? (string)($payment['payment_type'] ?? $tipo) : (string)$tipo;

            if (self::is_cash_payment($nombre)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a payment line moved physical cash.
     *
     * Payments are keyed and stored by their translated name -- that is how this library has always
     * kept them, and the rows already written carry those strings -- so the comparison is against
     * the same lang() values the rest of the file uses. See get_payments_total().
     *
     * The rounding adjustment counts as cash: it only ever exists alongside a cash payment, and it
     * is literally the coins that make the total land on a round figure.
     */
    public static function is_cash_payment(string $payment_type): bool
    {
        return $payment_type === lang('Sales.cash') || $payment_type === lang('Sales.cash_adjustment');
    }

    public static function isValidReceiptPaper(string $receipt_paper): bool
    {
        return in_array($receipt_paper, self::RECEIPT_PAPERS, true);
    }

    public static function isValidReceiptTemplate(string $receipt_template): bool
    {
        return in_array($receipt_template, self::ALLOWED_RECEIPT_TEMPLATES, true);
    }

    /**
     * @return array
     */
    public function get_cart(): array
    {
        if (!$this->session->get('sales_cart')) {
            $this->set_cart([]);
        }

        return $this->session->get('sales_cart');
    }

    /**
     * Unit of measure of a cart line.
     *
     * Every read of the key goes through here, and the reason is the cart's
     * storage: it lives in the *session*, not in the database. On the day this
     * ships, every register with a sale open is holding lines that were built
     * before the key existed, and a bare $line['unit_of_measure'] would raise
     * "undefined array key" in the middle of somebody's sale. There is no
     * migration that can reach those lines, and edit_item() mutates the line in
     * place, so an old line never gains the key by being edited either -- it
     * stays keyless until that sale is finished or cancelled.
     */
    public static function line_unit_of_measure(array $line): string
    {
        return $line['unit_of_measure'] ?? Item::UNIT_OF_MEASURE_UNIT;
    }

    /**
     * El repreciado que esta línea está pidiendo, o null si no pide ninguno.
     *
     * Se lee SIEMPRE por aquí y nunca con `$line['reprice']` pelado. Hay carritos abiertos en
     * producción creados antes de que esta clave existiera --el carrito vive en sesión y
     * `edit_item()` muta la línea en sitio sin añadirle claves nuevas--, así que un acceso directo
     * reventaría la caja de quien tuviera una mesa abierta durante el despliegue. Mismo motivo y
     * mismo patrón que line_unit_of_measure().
     */
    public static function line_pending_reprice(array $line): ?array
    {
        $reprice = $line['reprice'] ?? null;

        return is_array($reprice) ? $reprice : null;
    }

    /**
     * Si esta línea puede fijar el precio del catálogo.
     *
     * NO se pregunta por `$line['price']`, sino por lo que la línea ES. Un ingrediente de kit puede
     * llevar un precio de '0.00' forzado por la opción de precio del kit (ver add_item_kit), y
     * mirar el precio abriría un campo que no debe abrirse nunca.
     */
    public static function line_can_be_repriced(array $line): bool
    {
        // Los ingredientes de un kit no se distinguen por item_type sino por print_option: su
        // precio es un artefacto de cómo se compone el kit, no el precio del artículo.
        if (($line['print_option'] ?? PRINT_YES) == PRINT_NO) {
            return false;
        }

        $item_type = (int) ($line['item_type'] ?? ITEM);

        // ITEM_KIT: su precio se compone de sus partes.
        // ITEM_AMOUNT_ENTRY: el "precio" es el importe que se teclea, distinto en cada venta.
        // ITEM_TEMP: la fila del artículo se tira al terminar.
        if (in_array($item_type, [ITEM_KIT, ITEM_AMOUNT_ENTRY, ITEM_TEMP], true)) {
            return false;
        }

        return (int) ($line['item_id'] ?? 0) > 0;
    }

    /**
     * True when this cart line is priced by what it weighs rather than by the unit.
     *
     * Asks Item which codes are weights rather than comparing against 'kg' here. Today that set
     * has exactly one member and this could have been an equality test -- but the question belongs
     * beside the codes, so that the set can never widen in one file and not the other.
     */
    public static function line_sells_by_weight(array $line): bool
    {
        return Item::unit_of_measure_is_weight(self::line_unit_of_measure($line));
    }

    /**
     * The symbol to print beside this line's quantity: 'kg', or nothing for a line sold by unit.
     *
     * Goes through line_unit_of_measure() for the same reason everything else does -- the cart is
     * in the session and a line built before the key existed has no unit on it.
     */
    public static function line_unit_of_measure_symbol(array $line): string
    {
        return Item::unit_of_measure_symbol(self::line_unit_of_measure($line));
    }

    /**
     * The unit the register is asking a weight in, for the item currently waiting to be weighed.
     *
     * Defaults to kilograms, and that default is about deploy day rather than about taste: a weight
     * entry parked in a session before this key existed belongs to a sale somebody has open, and
     * kilos is what it was when it was created. Anything that is not a weight at all -- which
     * cannot get here through Sales::postAdd(), but a session is not a place to be sure about --
     * reads as kilos too, because the prompt has to say something and only a weighed item can be
     * standing there.
     */
    public static function weight_entry_unit_of_measure(array $entry): string
    {
        $unit_of_measure = Item::normalize_unit_of_measure($entry['unit_of_measure'] ?? null);

        return Item::unit_of_measure_is_weight($unit_of_measure)
            ? $unit_of_measure
            : Item::UNIT_OF_MEASURE_KG;
    }

    /**
     * @param array $cart
     * @return array
     */
    public function sort_and_filter_cart(array $cart): array
    {
        if (empty($cart)) {
            return $cart;
        }

        $filtered_cart = [];

        foreach ($cart as $k => $v) {    // TODO: We should not be using single-letter variable names for readability.  Several of these foreach loops should be refactored.
            if ($v['print_option'] == PRINT_YES) {
                if ($v['price'] == 0.0) {
                    $v['discount'] = 0.0;
                }
                $filtered_cart[] = $v;
            }
        }

        // TODO: This set of if/elseif/else needs to be converted to a switch statement
        // Entry sequence (this will render kits in the expected sequence)
        if ($this->config['line_sequence'] == '0') {
            $sort = [];
            foreach ($filtered_cart as $k => $v) {
                $sort['line'][$k] = $v['line'];
            }
            array_multisort($sort['line'], SORT_ASC, $filtered_cart);
        }
        // Group by Stock Type (nonstock first - type 1, stock next - type 0)
        elseif ($this->config['line_sequence'] == '1') {    // TODO: Need to change these to constants
            $sort = [];
            foreach ($filtered_cart as $k => $v) {
                $sort['stock_type'][$k] = $v['stock_type'];
                $sort['description'][$k] = $v['description'];
                $sort['name'][$k] = $v['name'];
            }
            array_multisort($sort['stock_type'], SORT_DESC, $sort['description'], SORT_ASC, $sort['name'], SORT_ASC, $filtered_cart);
        }
        // Group by Item Category
        elseif ($this->config['line_sequence'] == '2') {    // TODO: Need to change these to constants
            $sort = [];
            foreach ($filtered_cart as $k => $v) {
                $sort['category'][$k] = $v['stock_type'];
                $sort['description'][$k] = $v['description'];
                $sort['name'][$k] = $v['name'];
            }
            array_multisort($sort['category'], SORT_DESC, $sort['description'], SORT_ASC, $sort['name'], SORT_ASC, $filtered_cart);
        }
        // Group by entry sequence in descending sequence (the Standard)
        else {
            $sort = [];
            foreach ($filtered_cart as $k => $v) {
                $sort['line'][$k] = $v['line'];
            }
            array_multisort($sort['line'], SORT_ASC, $filtered_cart);
        }

        return $filtered_cart;
    }

    /**
     * @param array $cart_data
     * @return void
     */
    public function set_cart(array $cart_data): void
    {
        $this->session->set('sales_cart', $cart_data);
    }

    /**
     * @return void
     */
    public function empty_cart(): void
    {
        $this->session->remove('sales_cart');
    }

    /**
     * The item that was scanned, sells by the kilo, and is waiting for the
     * cashier to say how much it weighs.
     *
     * It is held here instead of being put in the cart with a placeholder
     * quantity on purpose: a line that defaulted to 1 kg and was never
     * corrected is a sale of 1 kg that nobody notices. Nothing reaches the
     * cart until there is a real weight for it.
     *
     * @return array Empty when no item is waiting for a weight.
     */
    public function get_weight_entry(): array
    {
        $entry = $this->session->get(self::WEIGHT_ENTRY_KEY);

        return is_array($entry) ? $entry : [];
    }

    /**
     * @param array $entry
     * @return void
     */
    public function set_weight_entry(array $entry): void
    {
        $this->session->set(self::WEIGHT_ENTRY_KEY, $entry);
    }

    /**
     * @return void
     */
    public function clear_weight_entry(): void
    {
        $this->session->remove(self::WEIGHT_ENTRY_KEY);
    }

    /**
     * Reads a weight as the cashier typed it -- or as a scale in keyboard
     * mode sent it -- and returns it as a plain decimal string, or null when
     * it is not a weight at all.
     *
     * Deliberately NOT parse_decimals(). That helper runs the text through
     * NumberFormatter with the tenant's number_locale, and in es_CO the dot is
     * the *thousands* separator, so it reads "0.735" as 735. Verified:
     *
     *     es_CO   "0.735" => 735.0        en_US   "0.735" => 0.735
     *     es_CO   "0,735" => 0.735        en_US   "0,735" => 735.0
     *
     * A scale in keyboard mode types a dot, and so does anybody who learned to
     * type numbers on a calculator. Through parse_decimals() that is 735 kg of
     * tomatoes on the receipt instead of 735 grams, at the till, with nothing
     * on screen to suggest anything went wrong.
     *
     * A weight is a single number and never needs digit grouping, so the rule
     * here has no ambiguity to resolve: exactly one separator, dot or comma,
     * and it is the decimal point. Anything else -- two separators, a sign, a
     * unit suffix, a barcode fired into the field by a scanner -- is rejected
     * instead of guessed at.
     *
     * Returns a string and never a float: the value goes straight into bcmath,
     * which is the only arithmetic allowed to touch a quantity.
     */
    public static function normalize_weight_input(string $raw): ?string
    {
        $candidate = trim($raw);

        if (!preg_match('/^(?:\d+(?:[.,]\d*)?|[.,]\d+)$/', $candidate)) {
            return null;
        }

        // A long round number is a barcode that went into the weight field,
        // not a weight. Rejected here rather than sold: "7702001002344" is a
        // perfectly well-formed number, and at 4.500 a kilo it is a line worth
        // more than the shop.
        if (!str_contains($candidate, '.') && !str_contains($candidate, ',') && strlen($candidate) >= self::BARCODE_DIGITS) {
            return null;
        }

        $normalized = str_replace(',', '.', $candidate);

        // ".735" and "5." are what a keypad produces mid-thought; bcmath wants
        // a digit on both sides of the point.
        if (str_starts_with($normalized, '.')) {
            $normalized = '0' . $normalized;
        }

        if (str_ends_with($normalized, '.')) {
            $normalized .= '0';
        }

        return $normalized;
    }

    /**
     * Translation with a built-in fallback.
     *
     * lang() returns the key itself when the line is missing, so a screen
     * built on keys that do not exist yet shows the cashier "Sales.weight"
     * where the label should be. The weight-entry strings are introduced by
     * this change but app/Language/ belongs to another work stream, so the
     * text ships here and moves out the moment the keys land: nothing has to
     * change at the call sites, and the translations take over on their own.
     */
    public static function translate_or(string $key, string $fallback): string
    {
        $translated = lang($key);

        return $translated === $key ? $fallback : $translated;
    }

    /**
     * @return void
     */
    public function remove_temp_items(): void
    {
        // Loop through the cart items and delete temporary items specific to this sale
        $cart = $this->get_cart();
        foreach ($cart as $line => $item) {
            if ($item['item_type'] == ITEM_TEMP) {    // TODO: === ?
                $this->item->delete($item['item_id']);
            }
        }
    }

    /**
     * @return string
     */
    public function get_comment(): string
    {
        // Avoid returning a null that results in a 0 in the comment if nothing is set/available
        $comment = $this->session->get('sales_comment');

        return empty($comment) ? '' : $comment;
    }

    /**
     * @param string $comment
     * @return void
     */
    public function set_comment(string $comment): void
    {
        $this->session->set('sales_comment', $comment);
    }

    /**
     * @return void
     */
    public function clear_comment(): void
    {
        $this->session->remove('sales_comment');
    }

    /**
     * @return string|null
     */
    public function get_invoice_number(): ?string
    {
        return $this->session->get('sales_invoice_number');
    }

    /**
     * @return string|null
     */
    public function get_quote_number(): ?string
    {
        return $this->session->get('sales_quote_number');
    }

    /**
     * @return string|null
     */
    public function get_work_order_number(): ?string
    {
        return $this->session->get('sales_work_order_number');
    }

    /**
     * @return int|null
     */
    public function get_sale_type(): ?int
    {
        return $this->session->get('sale_type', 0);
    }

    /**
     * @param int $invoice_number
     * @param bool $keep_custom
     * @return void
     */
    public function set_invoice_number(int $invoice_number, bool $keep_custom = false): void
    {
        $current_invoice_number = $this->session->get('sales_invoice_number');

        if (!$keep_custom || empty($current_invoice_number)) {
            $this->session->set('sales_invoice_number', $invoice_number);
        }
    }

    /**
     * @param string|null $quote_number
     * @param bool $keep_custom
     * @return void
     */
    public function set_quote_number(?string $quote_number, bool $keep_custom = false): void
    {
        $current_quote_number = $this->session->get('sales_quote_number');

        if (!$keep_custom || empty($current_quote_number)) {
            $this->session->set('sales_quote_number', $quote_number);
        }
    }

    /**
     * @param string|null $work_order_number
     * @param bool $keep_custom
     * @return void
     */
    public function set_work_order_number(?string $work_order_number, bool $keep_custom = false): void
    {
        $current_work_order_number = $this->session->get('sales_work_order_number');

        if (!$keep_custom || empty($current_work_order_number)) {
            $this->session->set('sales_work_order_number', $work_order_number);
        }
    }

    /**
     * @param int $sale_type
     * @param bool $keep_custom
     * @return void
     */
    public function set_sale_type(int $sale_type, bool $keep_custom = false): void
    {
        $current_sale_type = $this->session->get('sale_type');

        if (!$keep_custom || empty($current_sale_type)) {
            $this->session->set('sale_type', $sale_type);
        }
    }

    /**
     * @return void
     */
    public function clear_invoice_number(): void
    {
        $this->session->remove('sales_invoice_number');
    }

    /**
     * @return void
     */
    public function clear_quote_number(): void
    {
        $this->session->remove('sales_quote_number');
    }

    /**
     * @return void
     */
    public function clear_work_order_number(): void
    {
        $this->session->remove('sales_work_order_number');
    }

    /**
     * @return void
     */
    public function clear_sale_type(): void
    {
        $this->session->remove('sale_type');
    }

    /**
     * @param int $suspended_id
     * @return void
     */
    public function set_suspended_id(int $suspended_id): void
    {
        $this->session->set('suspended_id', $suspended_id);
    }

    /**
     * @return int
     */
    public function get_suspended_id(): int
    {
        return $this->session->get('suspended_id');
    }

    /**
     * @return bool
     */
    public function is_invoice_mode(): bool
    {
        return ($this->session->get('sales_mode') == 'sale_invoice'    && $this->config['invoice_enable']);
    }

    /**
     * @return bool
     */
    public function is_sale_by_receipt_mode(): bool    // TODO: This function is not called anywhere in the code.
    {
        return ($this->session->get('sales_mode') == 'sale');    // TODO: === ?
    }

    /**
     * @return bool
     */
    public function is_quote_mode(): bool
    {
        return ($this->session->get('sales_mode') == 'sale_quote');    // TODO: === ?
    }

    /**
     * @return bool
     */
    public function is_return_mode(): bool
    {
        return ($this->session->get('sales_mode') == 'return');    // TODO: === ?
    }

    /**
     * @return bool
     */
    public function is_work_order_mode(): bool
    {
        return ($this->session->get('sales_mode') == 'sale_work_order');    // TODO: === ?
    }

    /**
     * @param string $price_work_orders
     * @return void
     */
    public function set_price_work_orders(string $price_work_orders): void
    {
        $this->session->set('sales_price_work_orders', $price_work_orders);
    }

    /**
     * @return bool
     */
    public function is_price_work_orders(): bool
    {
        return ($this->session->get('sales_price_work_orders') == 'true'    // TODO: === ?
            || $this->session->get('sales_price_work_orders') == '1');    // TODO: === ?
    }

    /**
     * @param bool $print_after_sale
     * @return void
     */
    public function set_print_after_sale(bool $print_after_sale): void
    {
        $this->session->set('sales_print_after_sale', $print_after_sale);
    }

    /**
     * Whether the cashier asked for THIS sale's receipt: what the «Imprimir recibo» box holds now.
     *
     * print_receipt_check_behaviour decides how the box STARTS each sale -- ticked, unticked, or as
     * it was left -- and nothing else. «Siempre desmarcada» means every sale opens unticked, not that
     * printing is forbidden: a cashier who ticks it for a customer who wants the paper gets it. The
     * fix of 2026-09-18 read the configuration here instead, and turned the box into a decoration.
     *
     * Reading the session is safe only because the register re-seeds it every time it draws the box
     * (Sales::_reload()). That is what keeps a "yes" from an earlier sale out of this one -- the bug
     * the 2026-09-18 fix was about: a box drawn unticked while the session still said yes.
     */
    public function print_after_sale_choice(): bool
    {
        return in_array($this->session->get('sales_print_after_sale'), [true, 1, '1', 'true'], true);
    }

    /**
     * How the «Imprimir recibo» box STARTS a sale. Not whether the sale prints: see
     * print_after_sale_choice().
     *
     * @return bool
     */
    public function is_print_after_sale(): bool
    {   // TODO: this needs to be converted to a switch statement
        if ($this->config['print_receipt_check_behaviour'] == 'always') {    // TODO: 'behaviour' is the british spelling, but the rest of the code is in American English.  Not a big deal, but noticed. Also ===
            return true;
        } elseif ($this->config['print_receipt_check_behaviour'] == 'never') {    // TODO: === ?
            return false;
        } else { // Remember last setting, session based though
            return ($this->session->get('sales_print_after_sale') == 'true'    // TODO: === ?
                || $this->session->get('sales_print_after_sale') == '1');    // TODO: === ?
        }
    }

    /**
     * @param string $email_receipt
     * @return void
     */
    public function set_email_receipt(string $email_receipt): void
    {
        $this->session->set('sales_email_receipt', $email_receipt);
    }

    /**
     * @return void
     */
    public function clear_email_receipt(): void
    {
        $this->session->remove('sales_email_receipt');
    }

    /**
     * @return bool
     */
    public function is_email_receipt(): bool
    {   // TODO: this needs to be converted to a switch statement
        if ($this->config['email_receipt_check_behaviour'] == 'always') {    // TODO: 'behaviour' is the british spelling, but the rest of the code is in American English.  Not a big deal, but noticed. Also ===
            return true;
        } elseif ($this->config['email_receipt_check_behaviour'] == 'never') {    // TODO: === ?
            return false;
        } else { // Remember last setting, session based though
            return ($this->session->get('sales_email_receipt') == 'true'    // TODO: === ?
                || $this->session->get('sales_email_receipt') == '1');    // TODO: === ?
        }
    }

    /**
     * Multiple Payments
     */
    public function get_payments(): array
    {
        if (!$this->session->get('sales_payments')) {
            $this->set_payments([]);
        }

        return $this->session->get('sales_payments');
    }

    /**
     * Multiple Payments
     */
    public function set_payments(array $payments_data): void
    {
        $this->session->set('sales_payments', $payments_data);
    }

    /**
     * Adds a new payment to the payments array or updates an existing one.
     * It will also disable cash_mode if a non-qualifying payment type is added.
     * @param string $payment_id
     * @param string $payment_amount
     * @param int $cash_adjustment
     * @param string|null $payment_type_code the stored code, when the payment comes back from the
     *        database (copy_entire_sale()). The label is in the language of whoever saved it; the
     *        code is what Presale_register recognises a 'presale' payment by.
     */
    public function add_payment(string $payment_id, string $payment_amount, int $cash_adjustment = CASH_ADJUSTMENT_FALSE, ?string $payment_type_code = null): void
    {
        $payments = $this->get_payments();
        if (isset($payments[$payment_id])) {
            // payment_method already exists, add to payment_amount
            $payments[$payment_id]['payment_amount'] = bcadd($payments[$payment_id]['payment_amount'], $payment_amount);
        } else {
            // Add to existing array
            $payment = [
                $payment_id => [
                    'payment_type'    => $payment_id,
                    'payment_amount'  => $payment_amount,
                    'cash_refund'     => 0,
                    'cash_adjustment' => $cash_adjustment
                ]
            ];

            if ($payment_type_code !== null) {
                $payment[$payment_id]['payment_type_code'] = $payment_type_code;
            }

            $payments += $payment;
        }

        if ($this->session->get('cash_mode')) {
            if ($this->session->get('cash_rounding') && $payment_id != lang('Sales.cash') && $payment_id != lang('Sales.cash_adjustment')) {
                $this->session->set('cash_mode', CASH_MODE_FALSE);
            }
        }

        $this->set_payments($payments);
    }

    /**
     * Multiple Payments
     */
    public function edit_payment(string $payment_id, float $payment_amount): bool
    {
        $payments = $this->get_payments();
        if (isset($payments[$payment_id])) {
            $payments[$payment_id]['payment_type'] = $payment_id;
            $payments[$payment_id]['payment_amount'] = $payment_amount;
            $this->set_payments($payments);

            return true;
        }

        return false;
    }

    /**
     * Delete the selected payment from the payment array and if cash rounding is enabled
     * and the payment type is one of the cash types then automatically delete the other
     * @param string $payment_id
     */
    public function delete_payment(string $payment_id): void
    {
        $payments = $this->get_payments();
        $decoded_payment_id = urldecode($payment_id);

        unset($payments[$decoded_payment_id]);

        $cash_rounding = $this->reset_cash_rounding();

        if ($cash_rounding) {
            if ($decoded_payment_id == lang('Sales.cash')) {    // TODO: === ?
                unset($payments[lang('Sales.cash_adjustment')]);
            }

            if ($decoded_payment_id == lang('Sales.cash_adjustment')) {    // TODO: === ?
                unset($payments[lang('Sales.cash')]);
            }
        }
        $this->set_payments($payments);
    }

    /**
     * Multiple Payments
     */
    public function empty_payments(): void    // TODO: function verbs are very inconsistent in these libraries.
    {
        $this->session->remove('sales_payments');
    }

    /**
     * Retrieve the total payments made, excluding any cash adjustments
     * and establish if cash_mode is in play
     */
    public function get_payments_total(): string
    {
        $subtotal = '0.0';
        $cash_mode_eligible = CASH_MODE_TRUE;

        foreach ($this->get_payments() as $payments) {
            if (!$payments['cash_adjustment']) {
                $subtotal = bcadd($payments['payment_amount'], $subtotal);
            }
            if (lang('Sales.cash') != $payments['payment_type'] && lang('Sales.cash_adjustment') != $payments['payment_type']) {
                $cash_mode_eligible = CASH_MODE_FALSE;
            }
        }

        if ($cash_mode_eligible && $this->session->get('cash_rounding')) {    // TODO: $cache_mode_eligible will always evaluate to true
            $this->session->set('cash_mode', CASH_MODE_TRUE);
        }

        return $subtotal;
    }

    /**
     * Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'paid_in_full'
     * 'subtotal', 'discounted_subtotal', 'tax_exclusive_subtotal', 'item_count', 'total_units', 'cash_adjustment_amount'
     */
    public function get_totals(array $taxes): array
    {
        $totals = [];

        $prediscount_subtotal = '0.0';
        $subtotal = '0.0';
        $total = '0.0';
        $total_discount = '0.0';
        $item_count = 0;
        $total_units = 0.0;

        foreach ($this->get_cart() as $item) {
            if ($item['stock_type'] == HAS_STOCK) {
                $item_count++;
                $total_units += $item['quantity'];
            }
            $discount_amount = $this->get_item_discount($item['quantity'], $item['price'], $item['discount'], $item['discount_type']);
            $total_discount = bcadd($total_discount, $discount_amount);

            $extended_amount = $this->get_extended_amount($item['quantity'], $item['price']);
            $extended_discounted_amount = $this->get_extended_amount($item['quantity'], $item['price'], $discount_amount);
            $prediscount_subtotal = bcadd($prediscount_subtotal, $extended_amount);
            $total = bcadd($total, $extended_discounted_amount);

            $subtotal = bcadd($subtotal, $extended_discounted_amount);
        }

        $totals['prediscount_subtotal'] = $prediscount_subtotal;
        $totals['total_discount'] = $total_discount;
        $sales_tax = '0';

        foreach ($taxes as $tax) {
            if ($tax['tax_type'] === Tax_lib::TAX_TYPE_EXCLUDED) {
                $total = bcadd($total, $tax['sale_tax_amount']);
                $sales_tax = bcadd($sales_tax, $tax['sale_tax_amount']);
            } else {
                $subtotal = bcsub($subtotal, $tax['sale_tax_amount']);
            }
        }

        $totals['subtotal'] = $subtotal;
        $totals['total'] = $total;
        $totals['tax_total'] = $sales_tax;

        $payment_total = $this->get_payments_total();
        $totals['payment_total'] = $payment_total;
        $cash_rounding = $this->session->get('cash_rounding');
        $cash_mode = $this->session->get('cash_mode');

        if ($cash_rounding) {
            $cash_total = $this->check_for_cash_rounding($total);
            $totals['cash_total'] = $cash_total;
        } else {
            $cash_total = $total;
            $totals['cash_total'] = $cash_total;
        }

        $amount_due = bcsub($total, $payment_total);
        $totals['amount_due'] = $amount_due;

        $cash_amount_due = bcsub($cash_total, $payment_total);
        $totals['cash_amount_due'] = $cash_amount_due;

        if ($cash_mode) {    // TODO: Convert to ternary notation
            $current_due = $cash_amount_due;
        } else {
            $current_due = $amount_due;
        }

        // 0 decimal -> 1 / 2 = 0.5, 1 decimals -> 0.1 / 2 = 0.05, 2 decimals -> 0.01 / 2 = 0.005
        $threshold = bcpow('10', (string)-totals_decimals()) / 2;

        if ($this->get_mode() == 'return') {    // TODO: Convert to ternary notation.
            $totals['payments_cover_total'] = $current_due > -$threshold;
        } else {
            $totals['payments_cover_total'] = $current_due < $threshold;
        }

        $totals['item_count'] = $item_count;
        $totals['total_units'] = $total_units;
        $totals['cash_adjustment_amount'] = 0.0;

        if ($totals['payments_cover_total']) {
            $totals['cash_adjustment_amount'] = round($cash_total - $totals['total'], totals_decimals(), PHP_ROUND_HALF_UP);
        }

        $cash_mode = $this->session->get('cash_mode');    // TODO: This variable is never used.

        return $totals;
    }

    /**
     * Multiple Payments
     */
    public function get_amount_due(): string
    {
        // Payment totals need to be identified first so that we know whether or not there is a non-cash payment involved
        $payment_total = $this->get_payments_total();
        $sales_total = $this->get_total();
        $amount_due = bcsub($sales_total, $payment_total);
        $precision = totals_decimals();
        $rounded_due = bccomp((string)round((float)$amount_due, $precision, PHP_ROUND_HALF_UP), '0', $precision);    // TODO: Is round() currency safe?

        // Take care of rounding error introduced by round tripping payment amount to the browser
        return $rounded_due == 0 ? '0' : $amount_due;    // TODO: ===
    }

    /**
     * @return int
     */
    public function get_customer(): int
    {
        if (!$this->session->get('sales_customer')) {
            $this->set_customer(-1);    // TODO: Replace -1 with a constant
        }

        return $this->session->get('sales_customer');
    }

    /**
     * @param int $customer_id
     * @return void
     */
    public function set_customer(int $customer_id): void
    {
        $this->session->set('sales_customer', $customer_id);
    }

    /**
     * @return void
     */
    public function remove_customer(): void
    {
        $this->session->remove('sales_customer');
    }

    /**
     * @return int
     */
    public function get_employee(): int
    {
        if (!$this->session->get('sales_employee')) {
            $this->set_employee(-1);    // TODO: Replace -1 with a constant
        }

        return $this->session->get('sales_employee');
    }

    /**
     * @param int $employee_id
     * @return void
     */
    public function set_employee(int $employee_id): void
    {
        $this->session->set('sales_employee', $employee_id);
    }

    /**
     * @return void
     */
    public function remove_employee(): void
    {
        $this->session->remove('sales_employee');
    }

    /**
     * @return string
     */
    public function get_mode(): string
    {
        if (!$this->session->get('sales_mode')) {
            $this->set_mode('sale');
        }
        return $this->session->get('sales_mode');
    }

    /**
     * @param string $mode
     * @return void
     */
    public function set_mode(string $mode): void
    {
        $this->session->set('sales_mode', $mode);
    }

    /**
     * @return void
     */
    public function clear_mode(): void
    {
        $this->session->remove('sales_mode');
    }

    /**
     * @return int|null
     */
    public function get_dinner_table(): ?int
    {
        if (!$this->session->get('dinner_table')) {
            if ($this->config['dinner_table_enable']) {
                $this->set_dinner_table(1);    // TODO: Replace 1 with constant
            }
        }

        return $this->session->get('dinner_table');
    }

    /**
     * @param int|null $dinner_table
     * @return void
     */
    public function set_dinner_table(?int $dinner_table): void
    {
        $this->session->set('dinner_table', $dinner_table);
    }

    /**
     * @return void
     */
    public function clear_table(): void
    {
        $this->session->remove('dinner_table');
    }

    /**
     * @return int
     */
    public function get_sale_location(): int
    {
        if (!$this->session->get('sales_location')) {
            $this->set_sale_location($this->stock_location->get_default_location_id('sales'));
        }

        return $this->session->get('sales_location');
    }

    /**
     * @param int $location
     * @return void
     */
    public function set_sale_location(int $location): void
    {
        $this->session->set('sales_location', $location);
    }

    /**
     * @param string $payment_type
     * @return void
     */
    public function set_payment_type(string $payment_type): void
    {
        $this->session->set('payment_type', $payment_type);
    }

    /**
     * @return string|null
     */
    public function get_payment_type(): ?string
    {
        return $this->session->get('payment_type');
    }

    /**
     * @return void
     */
    public function clear_sale_location(): void
    {
        $this->session->remove('sales_location');
    }

    /**
     * @param string $value
     * @return void
     */
    public function set_giftcard_remainder(string $value): void
    {
        $this->session->set('sales_giftcard_remainder', $value);
    }

    /**
     * @return string|null
     */
    public function get_giftcard_remainder(): ?string
    {
        return $this->session->get('sales_giftcard_remainder');
    }

    /**
     * @return void
     */
    public function clear_giftcard_remainder(): void
    {
        $this->session->remove('sales_giftcard_remainder');
    }

    /**
     * @param string $value
     * @return void
     */
    public function set_rewards_remainder(string $value): void
    {
        $this->session->set('sales_rewards_remainder', $value);
    }

    /**
     * @return string|null
     */
    public function get_rewards_remainder(): ?string
    {
        return $this->session->get('sales_rewards_remainder');
    }

    /**
     * @return void
     */
    public function clear_rewards_remainder(): void
    {
        $this->session->remove('sales_rewards_remainder');
    }

    // TODO: this function needs to be reworked... way too many parameters.  Also, optional parameters must go after mandatory parameters.

    /**
     * @param string $item_id
     * @param int $item_location
     * @param string $quantity
     * @param string $discount
     * @param int $discount_type
     * @param int $price_mode
     * @param int|null $kit_price_option
     * @param int|null $kit_print_option
     * @param string|null $price_override
     * @param string|null $description
     * @param string|null $serialnumber
     * @param int|null $sale_id
     * @param bool $include_deleted
     * @param bool|null $print_option
     * @param bool|null $line
     * @return bool
     */
    public function add_item(string &$item_id, int $item_location, string $quantity = '1', string &$discount = '0.0', int $discount_type = 0, int $price_mode = PRICE_MODE_STANDARD, ?int $kit_price_option = null, ?int $kit_print_option = null, ?string $price_override = null, ?string $description = null, ?string $serialnumber = null, ?int $sale_id = null, bool $include_deleted = false, ?bool $print_option = null, ?bool $line = null): bool
    {
        $item_info = $this->item->get_info_by_id_or_number($item_id, $include_deleted);

        // Make sure item exists
        if (empty($item_info)) {
            $item_id = NEW_ENTRY;
            return false;
        }

        $applied_discount = $discount;
        $item_id = $item_info->item_id;
        $item_type = $item_info->item_type;
        $stock_type = $item_info->stock_type;

        $price = $item_info->unit_price;
        $cost_price = $item_info->cost_price;
        if ($price_override != null) {
            $price = $price_override;
        }

        if ($price_mode == PRICE_MODE_KIT) {
            if (!($kit_price_option == PRICE_OPTION_ALL
                || $kit_price_option == PRICE_OPTION_KIT  && $item_type == ITEM_KIT
                || $kit_price_option == PRICE_OPTION_KIT_STOCK && $stock_type == HAS_STOCK))    // TODO: === ?
            {
                $price = '0.00';
                $applied_discount = '0.00';
            }

            // If price is zero do not include a discount regardless of type
            if ($price == '0.00') {    // TODO: === ?
                $applied_discount = '0.00';
            }

            // If fixed discount then apply no more than the item price
            if ($discount_type == FIXED) {    // TODO: === ?
                if ($applied_discount > $price) {
                    $applied_discount = $price;
                    $discount -= $applied_discount;
                } else {
                    $discount = 0;
                }
            }
        }

        // Serialization and Description

        // Get all items in the cart so far...
        $items = $this->get_cart();

        // We need to loop through all items in the cart.
        // If the item is already there, get it's key($updatekey).
        // We also need to get the next key that we are going to use in case we need to add the
        // item to the cart. Since items can be deleted, we can't use a count. we use the highest key + 1.

        $maxkey = 0;                   // Highest key so far
        $itemalreadyinsale = false;    // We did not find the item yet. // TODO: variable naming here does not match the convention
        $insertkey = 0;                // Key to use for new entry.     // TODO: $insertkey is never used
        $updatekey = 0;                // Key to use to update(quantity)

        foreach ($items as $item) {
            // We primed the loop so maxkey is 0 the first time.
            // Also, we have stored the key in the element itself so we can compare.

            if ($maxkey <= $item['line']) {    // TODO: variable naming here does not match the convention
                $maxkey = $item['line'];
            }

            if ($item['item_id'] == $item_id && $item['item_location'] == $item_location) {    // TODO: === ?
                $itemalreadyinsale = true;
                $updatekey = $item['line'];
                if (!$item_info->is_serialized) {
                    // Explicit scale. Without it this bcadd() runs at the
                    // ambient scale, which Load_config.php derives from the
                    // *money* settings (currency_decimals + tax_decimals) --
                    // typically 2. Weighing two bags of the same product then
                    // stored 1.47 kg instead of 1.475: five grams gone per
                    // repetition, in the most common operation of the shop,
                    // with nothing on screen to show for it. See
                    // docs/Tecnico/venta-por-peso-y-hardware-de-caja.md 2.4.
                    $quantity = bcadd($quantity, $items[$updatekey]['quantity'], Item_quantity::quantity_scale());
                }
            }
        }

        $insertkey = $maxkey + 1; // TODO: Does not follow naming conventions.
        // Array/cart records are identified by $insertkey and item_id is just another field.

        if ($price_mode == PRICE_MODE_KIT) {    // TODO: === ?
            if ($kit_print_option == PRINT_ALL) {    // TODO: === ?
                $print_option_selected = PRINT_YES;
            } elseif ($kit_print_option == PRINT_KIT && $item_type == ITEM_KIT) {    // TODO: === ?
                $print_option_selected = PRINT_YES;
            } elseif ($kit_print_option == PRINT_PRICED && $price > 0) {    // TODO: === ?
                $print_option_selected = PRINT_YES;
            } else {
                $print_option_selected = PRINT_NO;
            }
        } else {    // TODO: Convert this to ternary notation
            if ($print_option != null) {    // TODO: === ?
                $print_option_selected = $print_option;
            } else {
                $print_option_selected = PRINT_YES;
            }
        }

        $total = $this->get_item_total($quantity, $price, $applied_discount, $discount_type);
        $discounted_total = $this->get_item_total($quantity, $price, $applied_discount, $discount_type, true);

        if ($this->config['multi_pack_enabled']) {
            $item_info->name .= NAME_SEPARATOR . $item_info->pack_name;
        }

        $attribute_links = $this->attribute->get_link_values($item_id, 'sale_id', $sale_id, Attribute::SHOW_IN_SALES)->getRowObject();

        // Item already exists and is not serialized, add to quantity
        if (!$itemalreadyinsale || $item_info->is_serialized) {
            $item = [
                $insertkey => [
                    'item_id'               => $item_id,
                    'item_location'         => $item_location,
                    'stock_name'            => $this->stock_location->get_location_name($item_location),
                    'line'                  => $insertkey,
                    'name'                  => $item_info->name,
                    'item_number'           => $item_info->item_number,
                    'attribute_values'      => $attribute_links->attribute_values,
                    'attribute_dtvalues'    => $attribute_links->attribute_dtvalues,
                    'description'           => $description != null ? $description : $item_info->description,
                    'serialnumber'          => $serialnumber != null ? $serialnumber : '',
                    'allow_alt_description' => $item_info->allow_alt_description,
                    'is_serialized'         => $item_info->is_serialized,
                    'quantity'              => $quantity,
                    'discount'              => $applied_discount,
                    'discount_type'         => $discount_type,
                    'in_stock'              => $this->item_quantity->get_item_quantity($item_id, $item_location)->quantity,
                    'price'                 => $price,
                    'cost_price'            => $cost_price,
                    'total'                 => $total,
                    'discounted_total'      => $discounted_total,
                    'print_option'          => $print_option_selected,
                    'stock_type'            => $stock_type,
                    'item_type'             => $item_type,
                    'hsn_code'              => $item_info->hsn_code,
                    'tax_category_id'       => $item_info->tax_category_id,
                    // The cart is built from a literal list of keys, so a column
                    // that is not named here simply does not exist in the sale.
                    // normalize_unit_of_measure() also covers the item rows that
                    // predate the column and come back with a null.
                    'unit_of_measure'       => Item::normalize_unit_of_measure($item_info->unit_of_measure ?? null)
                ]
            ];

            // Add to existing array
            $items += $item;
        } else {
            $line = &$items[$updatekey];
            $line['quantity'] = $quantity;
            $line['total'] = $total;
            $line['discounted_total'] = $discounted_total;
        }

        $this->set_cart($items);

        return true;
    }

    /**
     * The register's stock warning for an item already resolved to its id.
     *
     * Every caller hands over an item_id -- the one add_item() resolved and wrote back, or a cart
     * line's -- never what the cashier typed. So it is looked up as an id (Item::id_token()), not
     * through the printed-code-first rule: the quantities below were always read by id, and the
     * type and reorder level came from whichever product carried that number as its code.
     *
     * @param int $item_id
     * @param int $item_location
     * @return string
     */
    public function out_of_stock(int $item_id, int $item_location): string
    {
        // Make sure item exists
        if ($item_id != -1) {    // TODO: !== ?.  Also Replace -1 with a constant
            $item_info = $this->item->get_info_by_id_or_number(Item::id_token($item_id));

            // No such id: no warning. Read by code first, a value with no item behind its id could
            // still find one; now it cannot, and reading a property of '' would end the request.
            if (!is_object($item_info)) {
                return '';
            }

            if ($item_info->stock_type == HAS_STOCK) {    // TODO: === ?
                $item_quantity = $this->item_quantity->get_item_quantity($item_id, $item_location)->quantity;
                $quantity_added = $this->get_quantity_already_added($item_id, $item_location);

                if ($item_quantity - $quantity_added < 0) {
                    return lang('Sales.quantity_less_than_zero');
                } elseif ($item_quantity - $quantity_added < $item_info->reorder_level) {
                    return lang('Sales.quantity_less_than_reorder_level');
                }
            }
        }

        return '';
    }

    /**
     * @param int $item_id
     * @param int $item_location
     * @return string
     */
    public function get_quantity_already_added(int $item_id, int $item_location): string
    {
        $items = $this->get_cart();
        $quantity_already_added = '0.0';
        foreach ($items as $item) {
            if ($item['item_id'] == $item_id && $item['item_location'] == $item_location) {    // TODO: === ?
                $quantity_already_added += $item['quantity'];    // TODO: for precision we likely need to use bcadd() since we are using that everywhere else for quantity
            }
        }

        return $quantity_already_added;
    }

    /**
     * @param string $line_to_get
     * @return int
     */
    public function get_item_id(string $line_to_get): int
    {
        $items = $this->get_cart();

        foreach ($items as $line => $item) {
            if ($line == $line_to_get) {
                return $item['item_id'];
            }
        }

        return -1;    // TODO: Replace -1 with constant
    }

    /* @param string $line
     * @param string $description
     * @param string $serialnumber
     * @param string $quantity
     * @param string $discount
     * @param string|null $discount_type
     * @param string|null $price
     * @param string|null $discounted_total
     * @return bool
     */
    public function edit_item(string $line, string $description, string $serialnumber, string $quantity, string $discount, ?string $discount_type, ?string $price, ?string $discounted_total = null): bool
    {
        $items = $this->get_cart();
        if (isset($items[$line])) {
            $line = &$items[$line];
            if ($discounted_total != null && $discounted_total != $line['discounted_total']) {
                // Note when entered the "discounted_total" is expected to be entered without a discount
                $quantity = $this->get_quantity_sold($discounted_total, $price);
            }
            $line['description'] = $description;
            $line['serialnumber'] = $serialnumber;
            $line['quantity'] = $quantity;
            $line['discount'] = $discount;

            if ($discount_type != null) {
                $line['discount_type'] = $discount_type;
            }

            $line['price'] = $price;
            $line['total'] = $this->get_item_total($quantity, $price, $discount, $line['discount_type']);
            $line['discounted_total'] = $this->get_item_total($quantity, $price, $discount, $line['discount_type'], true);
            $this->set_cart($items);
        }

        return false;    // TODO: This function will always return false.
    }

    /**
     * Pone el precio en la línea editada y en TODAS las demás líneas del mismo artículo.
     *
     * POR QUÉ AL EDITAR Y NO AL FINALIZAR
     *
     * El cajero cobra lo que dice la pantalla. Si el mismo tomate está en la línea 1 y en la 7 y la
     * pantalla muestra una en 0 y la otra en 4.500, el subtotal, los impuestos, el pago ya tecleado
     * y el recibo impreso salen todos de esa pantalla. Propagar al finalizar haría crecer el total
     * en silencio entre «el cliente me dio 20.000» y la impresión del recibo. Eso no es una
     * sorpresa: es una discusión en el mostrador.
     *
     * POR QUÉ NO SE REUSA edit_item() EN UN BUCLE
     *
     * Porque `edit_item()` deriva la CANTIDAD del `discounted_total` cuando este cambió. Un bucle
     * escrito de la forma obvia recalcularía la cantidad de cada línea hermana desde su
     * `discounted_total` viejo y cambiaría cuánto se está vendiendo -- un error de inventario y de
     * plata que no se ve en ninguna prueba manual. Aquí solo se toca el precio; la cantidad y el
     * descuento de cada línea son suyos y no se rozan.
     *
     * @return int cuántas líneas quedaron con el precio nuevo, la editada incluida
     */
    public function apply_reprice(string $line, string $price, array $reprice): int
    {
        $items = $this->get_cart();

        if (!isset($items[$line]) || !self::line_can_be_repriced($items[$line])) {
            return 0;
        }

        $item_id = (int) $items[$line]['item_id'];
        $tocadas = 0;

        foreach ($items as $key => $otra) {
            if ((int) ($otra['item_id'] ?? 0) !== $item_id || !self::line_can_be_repriced($otra)) {
                continue;
            }

            $items[$key]['price']   = $price;
            $items[$key]['reprice'] = $reprice;

            // Con SU propia cantidad y SU propio descuento. Es la línea entre repreciar y cambiar
            // lo que se está vendiendo.
            $items[$key]['total'] = $this->get_item_total(
                $otra['quantity'],
                $price,
                $otra['discount'],
                $otra['discount_type']
            );
            $items[$key]['discounted_total'] = $this->get_item_total(
                $otra['quantity'],
                $price,
                $otra['discount'],
                $otra['discount_type'],
                true
            );

            $tocadas++;
        }

        $this->set_cart($items);

        return $tocadas;
    }

    /**
     * @param int $line
     * @return void
     */
    public function delete_item(int $line): void
    {
        $items = $this->get_cart();
        $item_type = $items[$line]['item_type'];

        if ($item_type == ITEM_TEMP) {
            $item_id = $items[$line]['item_id'];
            $this->item->delete($item_id);
        }

        unset($items[$line]);
        $this->set_cart($items);
    }

    /**
     * @param string $receipt_sale_id
     * @return void
     */
    public function return_entire_sale(string $receipt_sale_id): void
    {
        // POS #
        $pieces = explode(' ', $receipt_sale_id);
        $sale_id = $pieces[1];

        $this->empty_cart();
        $this->remove_customer();

        foreach ($this->sale->get_sale_items_ordered($sale_id)->getResult() as $row) {
            $this->add_item($row->item_id, $row->item_location, -$row->quantity_purchased, $row->discount, $row->discount_type, PRICE_MODE_STANDARD, null, null, $row->item_unit_price, $row->description, $row->serialnumber, null, true);
        }

        $this->set_customer($this->sale->get_customer($sale_id)->person_id);
    }

    /**
     * Adds a kit's items to the sale. When a component is itself the representative
     * item of another kit (a "kit of kits"), its own components are expanded
     * recursively instead of adding a single line for it -- so nested kits deduct
     * stock for their raw ingredients, not just one line for the inner kit's item.
     *
     * @param string $external_item_kit_id
     * @param int $item_location
     * @param float $discount
     * @param string $discount_type
     * @param bool $kit_price_option
     * @param bool $kit_print_option
     * @param string $stock_warning
     * @param string $quantity_multiplier Scales component quantities; accumulates across nesting levels.
     * @param array $ancestor_kit_ids item_kit_ids already being expanded in this call chain, to guard against circular kit references.
     * @param bool $include_deleted Also add a component that has been deleted. The cashier's postAdd() keeps the default (false):
     *                              there a failed component leaves the kit's own line in the cart, charged. Register_line_adder
     *                              passes true, because it reverts the whole kit when any line fails, and a kit that can be sold
     *                              must be charged even if one of its ingredients was deleted.
     * @return bool
     */
    public function add_item_kit(string $external_item_kit_id, int $item_location, float $discount, string $discount_type, bool $kit_price_option, bool $kit_print_option, ?string &$stock_warning, string $quantity_multiplier = '1', array $ancestor_kit_ids = [], bool $include_deleted = false): bool
    {
        // KIT #
        $pieces = explode(' ', $external_item_kit_id);
        $item_kit_id = (count($pieces) > 1) ? $pieces[1] : $external_item_kit_id;

        // Guard against circular kit-of-kits references (kit A contains kit B which contains kit A).
        if (in_array((int) $item_kit_id, $ancestor_kit_ids, true)) {
            return false;
        }
        $ancestor_kit_ids[] = (int) $item_kit_id;

        $result = true;
        $applied_discount = $discount;

        foreach ($this->item_kit_items->get_info($item_kit_id) as $item_kit_item) {
            $component_quantity = bcmul((string) $item_kit_item['quantity'], $quantity_multiplier, 4);

            if ((int) $item_kit_item['item_type'] === ITEM_KIT) {
                $nested_item_kit_id = $this->item_kit->get_item_kit_id_for_item_id((int) $item_kit_item['item_id']);

                if ($nested_item_kit_id !== null) {
                    $result &= $this->add_item_kit((string) $nested_item_kit_id, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning, $component_quantity, $ancestor_kit_ids, $include_deleted);

                    continue;
                }
            }

            // The component's id travels marked, as Item::id_token(): add_item() reads a bare number as
            // a printed code first, and a component whose id was another product's code brought that
            // other product into every sale of the kit. add_item() rewrites the token into the id it
            // resolved (or NEW_ENTRY), which is what out_of_stock() is then asked about.
            $component_id = Item::id_token($item_kit_item['item_id']);
            $result &= $this->add_item($component_id, $item_location, $component_quantity, $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option, null, null, null, null, $include_deleted);

            if ($stock_warning == null) {
                $stock_warning = $this->out_of_stock((int) $component_id, $item_location);
            }
        }

        return $result;
    }

    /**
     * @param int $sale_id
     * @return void
     */
    public function copy_entire_sale(int $sale_id): void
    {
        $this->empty_cart();
        $this->remove_customer();

        foreach ($this->sale->get_sale_items_ordered($sale_id)->getResult() as $row) {
            $this->add_item($row->item_id, $row->item_location, $row->quantity_purchased, $row->discount, $row->discount_type, PRICE_MODE_STANDARD, null, null, $row->item_unit_price, $row->description, $row->serialnumber, $sale_id, true, $row->print_option);
        }

        $this->session->set('cash_mode', CASH_MODE_FALSE);

        // Establish cash_mode for this sale by inspecting the payments
        if ($this->session->get('cash_rounding')) {
            $cash_types_only = true;
            foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $row) {
                if ($row->payment_type != lang('Sales.cash') && $row->payment_type != lang('Sales.cash_adjustment')) {
                    $cash_types_only = false;
                }
            }
            // TODO: Consider converting to ternary notation.
            //$cash_types_only
            // ? $this->session->set('cash_mode', CASH_MODE_TRUE)
            // : $this->session->set('cash_mode', CASH_MODE_FALSE);
            if ($cash_types_only) {
                $this->session->set('cash_mode', CASH_MODE_TRUE);
            } else {
                $this->session->set('cash_mode', CASH_MODE_FALSE);
            }
        }

        // Now load payments
        foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $row) {
            $this->add_payment($row->payment_type, $row->payment_amount, $row->cash_adjustment, $row->payment_type_code ?? null);
        }

        $this->set_customer($this->sale->get_customer($sale_id)->person_id);
        $this->set_employee($this->sale->get_employee($sale_id)->person_id);
        $this->set_quote_number($this->sale->get_quote_number($sale_id));
        $this->set_work_order_number($this->sale->get_work_order_number($sale_id));
        $this->set_sale_type($this->sale->get_sale_type($sale_id));
        $this->set_comment($this->sale->get_comment($sale_id));
        $this->set_dinner_table($this->sale->get_dinner_table($sale_id));
        $this->session->set('sale_id', $sale_id);
    }

    /**
     * @return int
     */
    public function get_sale_id(): int
    {
        // Defaults to NEW_ENTRY, same as clear_all() -- postChangeMode()'s
        // table-tab lookup can now call this before any cart has ever been
        // started in this session (clear_all() not called yet).
        return $this->session->get('sale_id') ?? NEW_ENTRY;
    }

    /**
     * Sets the active sale_id in session without touching any other sale state.
     * Used by the table-tab autosave flow (see Sales::_autosave_open_tab()) to
     * remember the sale_id created on the first save, so subsequent autosaves
     * update the same row instead of inserting a new one each time.
     */
    public function set_sale_id(int $sale_id): void
    {
        $this->session->set('sale_id', $sale_id);
    }

    /**
     * The presale whose delivery is the cart on screen, or 0. Only App\Libraries\Presale_register
     * reads and writes it.
     */
    public function get_presale_id(): int
    {
        return (int) ($this->session->get(self::PRESALE_KEY) ?? 0);
    }

    public function set_presale_id(int $presale_id): void
    {
        $this->session->set(self::PRESALE_KEY, $presale_id);
    }

    public function clear_presale_id(): void
    {
        $this->session->remove(self::PRESALE_KEY);
    }

    /**
     * @return void
     */
    public function clear_all(): void
    {
        $this->session->set('sale_id', -1);    // TODO: Replace -1 with constant
        $this->clear_mode();
        $this->clear_table();
        $this->empty_cart();
        $this->clear_weight_entry();
        $this->clear_comment();
        $this->clear_email_receipt();
        $this->clear_invoice_number();
        $this->clear_quote_number();
        $this->clear_work_order_number();
        $this->clear_sale_type();
        $this->clear_giftcard_remainder();
        $this->empty_payments();
        $this->remove_customer();
        $this->clear_cash_flags();
        $this->clear_presale_id();
        // The sales agent's orders loaded into this cart before it had a sale: Sales::postComplete()
        // links them first; any other way out of the cart leaves them applied without a sale.
        $this->session->remove(Sales_agent_gate::SESSION_APPLIED_KEY);
    }

    /**
     * @return void
     */
    public function clear_cash_flags(): void
    {
        $this->session->remove('cash_rounding');
        $this->session->remove('cash_mode');
        $this->session->remove('payment_type');
    }

    /**
     * Determines if cash rounding should be a consideration for this site
     * It also set resets the cash mode to disabled which will then be re-evaluated when
     * retrieving payments.
     */
    public function reset_cash_rounding(): int
    {
        $cash_rounding_code = $this->config['cash_rounding_code'];

        if (cash_decimals() < totals_decimals() || $cash_rounding_code == Rounding_mode::HALF_FIVE) {    // TODO: convert to ternary notation.
            $cash_rounding = 1;    // TODO: Replace with constant
        } else {
            $cash_rounding = 0;    // TODO: Replace with constant
        }
        $this->session->set('cash_rounding', $cash_rounding);
        $this->session->set('cash_mode', CASH_MODE_FALSE);

        return $cash_rounding;
    }

    /**
     * @return bool
     */
    public function is_customer_taxable(): bool    // TODO: This function is never called in the code
    {
        $customer_id = $this->get_customer();
        $customer = $this->customer->get_info($customer_id);

        // Do not charge sales tax if we have a customer that is not taxable
        return $customer->taxable or $customer_id == -1;    // TODO: Replace with constant.  Also, I'm not sure we should be using the or operator instead of || here. $a || $b guarantees that the result of those two get returned.  It's possible that return $a or $b could return just the result of $a since `or` has a lower precedence.
    }

    /**
     * @param string $discount
     * @param int $discount_type
     * @return void
     */
    public function apply_customer_discount(string $discount, int $discount_type): void
    {
        // Get all items in the cart so far...
        $items = $this->get_cart();

        foreach ($items as &$item) {
            $quantity = $item['quantity'];
            $price = $item['price'];

            // Set a new discount only if the current one is 0
            if ($item['discount'] == 0.0) {    // TODO: === ?
                $item['discount'] = $discount;
                $item['total'] = $this->get_item_total($quantity, $price, $discount, $discount_type);
                $item['discounted_total'] = $this->get_item_total($quantity, $price, $discount, $discount_type, true);
            }
        }

        $this->set_cart($items);
    }

    /**
     * @return string
     */
    public function get_discount(): string
    {
        $discount = '0.0';
        foreach ($this->get_cart() as $item) {
            if ($item['discount'] > '0.0') {
                $item_discount = $this->get_item_discount($item['quantity'], $item['price'], $item['discount'], $item['discount_type']);
                $discount = bcadd($discount, $item_discount);
            }
        }

        return $discount;
    }

    /**
     * @param bool $include_discount
     * @param bool $exclude_tax
     * @return string
     */
    public function get_subtotal(bool $include_discount = false, bool $exclude_tax = false): string
    {
        return $this->calculate_subtotal($include_discount, $exclude_tax);
    }

    /**
     * @param int $item_id
     * @param string $quantity
     * @param string $price
     * @param string $discount
     * @param int $discount_type
     * @param bool $include_discount
     * @return string
     */
    public function get_item_total_tax_exclusive(int $item_id, string $quantity, string $price, string $discount, int $discount_type, bool $include_discount = false): string
    {
        $tax_info = $this->item_taxes->get_info($item_id);
        $item_total = $this->get_item_total($quantity, $price, $discount, $discount_type, $include_discount);

        // Only additive tax here
        foreach ($tax_info as $tax) {
            $tax_percentage = $tax['percent'];
            $item_total = bcsub($item_total, $this->get_item_tax($quantity, $price, $discount, $discount_type, $tax_percentage));
        }

        return $item_total;
    }

    // TODO: This function doesn't seem to be called anywhere in the code.

    /**
     * @param int $item_id
     * @param string $discounted_extended_amount
     * @param string $quantity
     * @param string $price
     * @param string $discount
     * @param int $discount_type
     * @return string
     */
    public function get_extended_total_tax_exclusive(int $item_id, string $discounted_extended_amount, string $quantity, string $price, string $discount = '0.0', int $discount_type = 0): string
    {
        $tax_info = $this->item_taxes->get_info($item_id);

        // Only additive tax here
        foreach ($tax_info as $tax) {
            $tax_percentage = $tax['percent'];
            $discounted_extended_amount = bcsub($discounted_extended_amount, $this->get_item_tax($quantity, $price, $discount, $discount_type, $tax_percentage));
        }

        return $discounted_extended_amount;
    }

    /**
     * @param string $quantity
     * @param string $price
     * @param string $discount
     * @param int $discount_type
     * @param bool $include_discount
     * @return string
     */
    public function get_item_total(string $quantity, string $price, string $discount, int $discount_type, bool $include_discount = false): string
    {
        $total = bcmul($quantity, $price);
        if ($include_discount) {
            $discount_amount = $this->get_item_discount($quantity, $price, $discount, $discount_type);

            return bcsub($total, $discount_amount);
        }

        return $total;
    }

    /**
     * Derive the quantity sold based on the new total entered, returning the quanitity rounded to the
     * appropriate decimal positions.
     * @param string $total
     * @param string $price
     * @return string
     */
    public function get_quantity_sold(string $total, string $price): string
    {
        return bcdiv($total, $price, quantity_decimals());
    }

    /**
     * @param string $quantity
     * @param string $price
     * @param string $discount_amount
     * @return string
     */
    public function get_extended_amount(string $quantity, string $price, string $discount_amount = '0.0'): string
    {
        $extended_amount = bcmul($quantity, $price);

        return bcsub($extended_amount, $discount_amount);
    }

    /**
     * @param string $quantity
     * @param string $price
     * @param string $discount
     * @param int $discount_type
     * @return string
     */
    public function get_item_discount(string $quantity, string $price, string $discount, int $discount_type): string
    {
        $total = bcmul($quantity, $price);
        if ($discount_type == PERCENT) {    // TODO: === ?.  Also, ternary notation
            $discount = bcmul($total, bcdiv($discount, '100'));
        } else {
            $discount = bcmul($quantity, $discount);
        }

        return (string)round((float)$discount, totals_decimals(), PHP_ROUND_HALF_UP);    // TODO: is this safe with monetary amounts?
    }

    /**
     * @param string $quantity
     * @param string $price
     * @param string $discount
     * @param int $discount_type
     * @param string $tax_percentage
     * @return string
     */
    public function get_item_tax(string $quantity, string $price, string $discount, int $discount_type, string $tax_percentage): string
    {
        $item_total = $this->get_item_total($quantity, $price, $discount, $discount_type, true);

        if ($this->config['tax_included']) {
            $tax_fraction = bcdiv(bcadd('100', $tax_percentage), '100');
            $price_tax_excl = bcdiv($item_total, $tax_fraction);

            return bcsub($item_total, $price_tax_excl);
        }

        $tax_fraction = bcdiv($tax_percentage, '100');

        return bcmul($item_total, $tax_fraction);
    }

    /**
     * @param bool $include_discount
     * @param bool $exclude_tax
     * @return string
     */
    public function calculate_subtotal(bool $include_discount = false, bool $exclude_tax = false): string
    {
        $subtotal = '0.0';
        foreach ($this->get_cart() as $item) {
            if ($exclude_tax && $this->config['tax_included']) {
                $subtotal = bcadd($subtotal, $this->get_item_total_tax_exclusive($item['item_id'], $item['quantity'], $item['price'], $item['discount'], $item['discount_type'], $include_discount));
            } else {
                $subtotal = bcadd($subtotal, $this->get_item_total($item['quantity'], $item['price'], $item['discount'], $item['discount_type'], $include_discount));
            }
        }

        return $subtotal;
    }

    /**
     * Calculates the total sales amount with the default option to include cash rounding
     * @param bool $include_cash_rounding
     * @return string
     */
    public function get_total(bool $include_cash_rounding = true): string
    {
        $total = $this->calculate_subtotal(true);

        $cash_mode = $this->session->get('cash_mode');

        if (!$this->config['tax_included']) {
            $cart = $this->get_cart();
            $tax_lib = new Tax_lib();

            foreach ($tax_lib->get_taxes($cart)[0] as $tax) {
                $total = bcadd($total, $tax['sale_tax_amount']);
            }
        }

        if ($include_cash_rounding && $cash_mode) {
            $total = $this->check_for_cash_rounding($total);
        }

        return $total;
    }

    /**
     * @param int|null $current_dinner_table_id
     * @return array
     */
    public function get_empty_tables(?int $current_dinner_table_id): array
    {
        return $this->dinner_table->get_empty_tables($current_dinner_table_id);
    }

    /**
     * @param string $total
     * @return string
     */
    public function check_for_cash_rounding(string $total): string
    {
        $cash_decimals = cash_decimals();
        $cash_rounding_code = $this->config['cash_rounding_code'];

        return Rounding_mode::round_number($cash_rounding_code, (float)$total, $cash_decimals);
    }
}
