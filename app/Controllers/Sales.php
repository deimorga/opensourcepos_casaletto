<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Email_lib;
use App\Libraries\Identity_document;
use App\Libraries\Order_ticket_register;
use App\Libraries\Order_ticket_request_guard;
use App\Libraries\Presale_register;
use App\Libraries\Sale_lib;
use App\Libraries\Sales_agent_gate;
use App\Libraries\Sales_agent_register;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Models\Cashup;
use App\Models\Customer;
use App\Models\Customer_rewards;
use App\Models\Dinner_table;
use App\Models\Employee;
use App\Models\Giftcard;
use App\Models\Inventory;
use App\Models\Item;
use Throwable;
use App\Models\Item_price_history;
use App\Models\Item_kit;
use App\Models\Item_quantity;
use App\Models\Presale;
use App\Models\Presale_event;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Tokens\Token_invoice_count;
use App\Models\Tokens\Token_customer;
use App\Models\Tokens\Token_invoice_sequence;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Config\OSPOS;
use ReflectionException;
use stdClass;

class Sales extends Secure_Controller
{
    protected $helpers = ['file'];
    private Barcode_lib $barcode_lib;
    private Email_lib $email_lib;
    private Sale_lib $sale_lib;
    private Tax_lib $tax_lib;
    private Token_lib $token_lib;
    private Customer $customer;
    private Customer_rewards $customer_rewards;
    private Dinner_table $dinner_table;
    protected Employee $employee;
    private Item $item;
    private Item_kit $item_kit;
    private Order_ticket_register $order_tickets;
    private Presale_register $presale_register;
    private Sale $sale;
    private Stock_location $stock_location;
    private array $config;

    public function __construct()
    {
        parent::__construct('sales');

        $this->session = session();
        $this->barcode_lib = new Barcode_lib();
        $this->email_lib = new Email_lib();
        $this->sale_lib = new Sale_lib();
        $this->tax_lib = new Tax_lib();
        $this->token_lib = new Token_lib();
        $this->config = config(OSPOS::class)->settings;

        $this->customer = model(Customer::class);
        $this->sale = model(Sale::class);
        $this->item = model(Item::class);
        $this->item_kit = model(Item_kit::class);
        $this->stock_location = model(Stock_location::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table = model(Dinner_table::class);
        $this->order_tickets = new Order_ticket_register();
        $this->presale_register = new Presale_register();
        $this->employee = model(Employee::class);
    }

    public function getIndex(): ResponseInterface|string
    {
        $this->session->set('allow_temp_items', 1);
        return $this->_reload();    // TODO: Hungarian Notation
    }

    /**
     * Load the sale edit modal. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function getManage(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        } else {
            $data['table_headers'] = get_sales_manage_table_headers();

            $data['filters'] = [
                'only_cash'         => lang('Sales.cash_filter'),
                'only_due'          => lang('Sales.due_filter'),
                'only_check'        => lang('Sales.check_filter'),
                'only_creditcard'   => lang('Sales.credit_filter'),
                'only_debit'        => lang('Sales.debit'),
                'only_bank_transfer'=> lang('Sales.bank_transfer'),
                'only_wallet'       => lang('Sales.wallet'),
                'only_invoices'     => lang('Sales.invoice_filter'),
                'selected_customer' => lang('Sales.selected_customer')
            ];

            if ($this->sale_lib->get_customer() != -1) {
                $selectedFilters = ['selected_customer'];
                $data['customer_selected'] = true;
            } else {
                $data['customer_selected'] = false;
                $selectedFilters = [];
            }

            // Restore filters from URL query string
            $filters = restoreTableFilters($this->request);
            if (!empty($filters['selected_filters'])) {
                $selectedFilters = array_merge($selectedFilters, $filters['selected_filters']);
            }
            if (isset($filters['start_date'])) {
                $data['start_date'] = $filters['start_date'];
            }
            if (isset($filters['end_date'])) {
                $data['end_date'] = $filters['end_date'];
            }
            $data['selected_filters'] = $selectedFilters;

            return view('sales/manage', $data);
        }
    }

    /**
     * @param int $row_id
     * @return ResponseInterface
     */
    public function getRow(int $row_id): ResponseInterface
    {
        $sale_info = $this->sale->get_info($row_id)->getRow();
        $data_row = get_sale_data_row($sale_info);

        return $this->response->setJSON($data_row);
    }

    /**
     * @return void
     */
    public function getSearch(): ResponseInterface
    {
        // Read without FILTER_SANITIZE_FULL_SPECIAL_CHARS: it encodes accented characters as named
        // HTML entities, so searching for "Jamón" became "Jam&oacute;n" and matched nothing while the
        // rows were sitting right there. The term only ever reaches SQL through the query builder,
        // which escapes it, and is never echoed into a page. The suggestion endpoints in this same
        // controller already read it unfiltered, which is why the register's autocomplete found
        // accented items and the grid did not. See errores-produccion-upstream.md section 5.
        $search = $this->request->getGet('search');
        $limit = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort = $this->sanitizeSortColumn(sales_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'sale_id');
        $order = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $this->request->getGet('start_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'end_date'          => $this->request->getGet('end_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_debit'        => false,
            'only_bank_transfer'=> false,
            'only_wallet'       => false,
            'only_invoices'     => $this->config['invoice_enable'] && $this->request->getGet('only_invoices', FILTER_SANITIZE_NUMBER_INT),
            'is_valid_receipt'  => $this->sale->isValidReceipt($search)
        ];

        // Check if any filter is set in the multiselect dropdown
        $request_filters = array_fill_keys($this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [], true);
        $filters = array_merge($filters, $request_filters);

        $sales = $this->sale->search($search, $filters, $limit, $offset, $sort, $order);
        $total_rows = $this->sale->get_found_rows($search, $filters);
        $payments = $this->sale->get_payments_summary($search, $filters);
        $payment_summary = get_sales_manage_payments_summary($payments);

        $data_rows = [];
        foreach ($sales->getResult() as $sale) {
            $data_rows[] = get_sale_data_row($sale);
        }

        if ($total_rows > 0) {
            $data_rows[] = get_sale_data_last_row($sales);
        }

        return $this->response->setJSON(['total' => $total_rows, 'rows' => $data_rows, 'payment_summary' => $payment_summary]);
    }

    /**
     * Gets search suggestions for an item or item kit. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getItemSearch(): ResponseInterface
    {
        $suggestions = [];
        $receipt = $search = $this->request->getGet('term') != ''
            ? $this->request->getGet('term')
            : null;

        if ($this->sale_lib->get_mode() == 'return' && $this->sale->isValidReceipt($receipt)) {
            // If a valid receipt or invoice was found the search term will be replaced with a receipt number (POS #)
            $suggestions[] = $receipt;
        }
        // Item suggestions carry an `ID n` token, not a bare item_id. What comes back here goes
        // straight into the box that also receives typed codes and scanner output, and as a bare
        // number an id is indistinguishable from somebody else's printed code -- see the note on
        // Item::ID_TOKEN_PREFIX for the wrong product that reached a till because of it. Kit
        // suggestions already carry their own `KIT n` token and are merged untouched.
        $suggestions = array_merge($suggestions, Item::as_id_token_suggestions(
            $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true)
        ));
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        return $this->response->setJSON($suggestions);
    }

    /**
     * @return ResponseInterface
     */
    public function suggest_search(): ResponseInterface
    {
        $search = $this->request->getPost('term') != ''
            ? $this->request->getPost('term')
            : null;

        $suggestions = $this->sale->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Set a given customer. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSelectCustomer(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $customer_id = (int)$this->request->getPost('customer', FILTER_SANITIZE_NUMBER_INT);
        if ($this->customer->exists($customer_id)) {
            $this->sale_lib->set_customer($customer_id);
            $discount = $this->customer->get_info($customer_id)->discount;
            $discount_type = $this->customer->get_info($customer_id)->discount_type;

            // Apply customer default discount to items that have 0 discount
            if ($discount != '') {
                $this->sale_lib->apply_customer_discount($discount, $discount_type);
            }
        }

        return $this->_reload();
    }

    /**
     * Changes the sale mode in the register to carry out different types of sales
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postChangeMode(): ResponseInterface|string
    {
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        // A presale delivery is completed as a sale and nothing else (T4): a return, a quote or an
        // invoice of it would bypass the delivery. Leaving the tab -- the table selector below -- is
        // still allowed; the mode simply stays a sale.
        if ($this->presale_register->presale_for($this->sale_lib) !== null) {
            $mode = 'sale';
        }
        $this->sale_lib->set_mode($mode);

        if ($mode == 'sale') {
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        } elseif ($mode == 'sale_quote') {
            $this->sale_lib->set_sale_type(SALE_TYPE_QUOTE);
        } elseif ($mode == 'sale_work_order') {
            $this->sale_lib->set_sale_type(SALE_TYPE_WORK_ORDER);
        } elseif ($mode == 'sale_invoice') {
            $this->sale_lib->set_sale_type(SALE_TYPE_INVOICE);
        } else {
            $this->sale_lib->set_sale_type(SALE_TYPE_RETURN);
        }

        if ($this->config['dinner_table_enable']) {
            $occupied_dinner_table = (int) $this->request->getPost('dinner_table', FILTER_SANITIZE_NUMBER_INT);
            $current_dinner_table = $this->sale_lib->get_dinner_table();

            // Only touch session state when the table selection actually
            // changes -- re-selecting the currently active table must not
            // wipe its own in-progress cart. A post that names no table at all
            // (0) is a mode or location change, not a switch to "table 0".
            if ($occupied_dinner_table > 0 && $occupied_dinner_table !== $current_dinner_table) {
                $current_sale_id = $this->sale_lib->get_sale_id();
                $existing_sale_id = $this->sale->get_open_sale_by_table($occupied_dinner_table);

                // A cart on Delivery/Take Away lives only in session (see _autosave_open_tab()), so
                // the clear_all() below would throw it away for good. It goes with the cashier to
                // the table instead -- or, when that table already has a tab of its own, the switch
                // is refused rather than guessing how to merge two orders.
                if ($this->_cart_lives_only_in_session($current_dinner_table)) {
                    $refused = $this->_carry_session_cart_to($occupied_dinner_table, $existing_sale_id);

                    if ($refused !== null) {
                        return $this->_reload($refused);
                    }

                    return $this->_reload($occupied_dinner_table > 2
                        ? ['success' => lang('Sales.open_tab_moved', [$this->dinner_table->get_name((string) $occupied_dinner_table)])]
                        : []);
                }

                // Autosave already persisted whatever's about to be discarded
                // from session, so clearing here never loses data -- it just
                // stops the old table's cart from leaking into the new one
                // (the bug behind upstream issue #1933: switching to an empty
                // table only updated the table label, keeping the previous
                // table's items in the cart).
                $this->sale_lib->clear_all();

                if ($existing_sale_id !== null && $existing_sale_id !== $current_sale_id) {
                    // The target table already has an open tab -- load it in
                    // full, same pattern postUnsuspend() uses.
                    $this->sale_lib->copy_entire_sale($existing_sale_id);
                    $this->_trace_tab('abre');
                } else {
                    // Empty table: start a fresh, not-yet-persisted tab. The
                    // row gets created on the first item add via
                    // _autosave_open_tab().
                    $this->sale_lib->set_dinner_table($occupied_dinner_table);
                }
            }
        }

        $stock_location = $this->request->getPost('stock_location', FILTER_SANITIZE_NUMBER_INT);

        // A delivery takes its products from the presale's location: the register's location is not
        // changed under it. Asked after the table switch above, so leaving the tab is not affected.
        if ($stock_location && $stock_location != $this->sale_lib->get_sale_location()
            && $this->presale_register->presale_for($this->sale_lib) !== null) {
            $this->sale_lib->empty_payments();

            return $this->_reload(['error' => lang('Presale_register.locked')]);
        }

        if (!$stock_location || $stock_location == $this->sale_lib->get_sale_location()) {
            // TODO: The code below was removed in 2017 by @steveireland. We either need to reinstate some of it or remove this entire if block but we can't leave an empty if block
            //            $dinner_table = $this->request->getPost('dinner_table');
            //            $this->sale_lib->set_dinner_table($dinner_table);
        } elseif ($this->stock_location->is_allowed_location($stock_location, 'sales')) {
            $this->sale_lib->set_sale_location($stock_location);
        }

        $this->sale_lib->empty_payments();

        return $this->_reload();
    }

    /**
     * Creates a new dinner table on the fly from the Register screen (the
     * "+ New table" tab) and switches to it as a fresh, empty tab, without
     * needing to go through Config > Table first. See
     * docs/Tecnico/ventas-en-paralelo-pestanas.md section 10.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postCreateTable(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_while_presale_delivery()) !== null) {
            return $refused;
        }

        if ($this->config['dinner_table_enable']) {
            $table_name = trim((string) $this->request->getPost('table_name'));

            if ($table_name !== '') {
                // A cart on Delivery/Take Away that cannot become a tab (a return, a quote...) is
                // asked to be finished first: creating the table would have wiped it.
                $carry = $this->_cart_lives_only_in_session($this->sale_lib->get_dinner_table());

                if ($carry && $this->sale_lib->get_mode() !== 'sale') {
                    return $this->_reload(['warning' => lang('Sales.open_tab_unsaved_mode')]);
                }

                // ospos_dinner_tables.name is a varchar(30) -- truncate
                // rather than let the insert fail outright.
                $new_dinner_table_id = $this->dinner_table->create(mb_substr($table_name, 0, 30));

                if ($carry) {
                    // The order the cashier was ringing up is the new table's: "this one is for
                    // the customer who will come back". Same path as picking an empty table.
                    $this->_carry_session_cart_to($new_dinner_table_id, null);

                    return $this->_reload(['success' => lang('Sales.open_tab_moved', [$this->dinner_table->get_name((string) $new_dinner_table_id)])]);
                }

                $this->sale_lib->clear_all();
                $this->sale_lib->set_dinner_table($new_dinner_table_id);
            }
        }

        return $this->_reload();
    }

    /**
     * Whether the register holds products that exist nowhere but in this session: a cart on
     * Delivery (1) or Take Away (2), which are never autosaved. Leaving such a cart through
     * clear_all() loses it with no trace -- at Paraíso, where table 1 is called «Cuenta 1», a
     * split-paid sale vanished that way on 2026-10-19 when the cashier opened a second account.
     */
    private function _cart_lives_only_in_session(?int $dinner_table): bool
    {
        return $this->config['dinner_table_enable']
            && ($dinner_table === null || $dinner_table <= 2)
            && count($this->sale_lib->get_cart()) > 0;
    }

    /**
     * Moves the session-only cart to $dinner_table instead of discarding it, and saves it there.
     * Returns the reload data of a refusal, or null when the cart moved.
     *
     * Refused when the table already has a tab (merging two orders is the cashier's call, not
     * ours) and when the cart is not a plain sale (a return or a quote cannot become a tab).
     * Payments still pending are dropped: an open tab never holds payments (any change to it
     * empties them), and the cashier enters them again when charging.
     */
    private function _carry_session_cart_to(int $dinner_table, ?int $existing_sale_id): ?array
    {
        $from = $this->dinner_table->get_name((string) ($this->sale_lib->get_dinner_table() ?? 1));

        if ($existing_sale_id !== null) {
            return ['warning' => lang('Sales.open_tab_unsaved_switch', [$from, $this->dinner_table->get_name((string) $dinner_table), lang('Sales.new_table')])];
        }

        if ($this->sale_lib->get_mode() !== 'sale') {
            return ['warning' => lang('Sales.open_tab_unsaved_mode')];
        }

        $this->sale_lib->set_dinner_table($dinner_table);
        $this->sale_lib->empty_payments();

        // The cart now has a sale of its own: a sales agent order loaded while it lived only in the
        // session belongs to that sale from here on.
        if ($this->_autosave_open_tab()) {
            $this->_link_applied_agent_orders($this->sale_lib->get_sale_id());
        }

        $this->_trace_tab('lleva');

        return null;
    }

    /**
     * @param int $sale_type
     * @return ResponseInterface|string
     */
    public function change_register_mode(int $sale_type): ResponseInterface|string
    {
        $mode = match ($sale_type) {
            SALE_TYPE_QUOTE => 'sale_quote',
            SALE_TYPE_WORK_ORDER => 'sale_work_order',
            SALE_TYPE_INVOICE => 'sale_invoice',
            SALE_TYPE_RETURN => 'return',
            default => 'sale' // SALE_TYPE_POS
        };

        $this->sale_lib->set_mode($mode);
        return $this->_reload();
    }


    /**
     * Sets the sales comment. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetComment(): ResponseInterface
    {
        // Free-text fields in this controller are read without FILTER_SANITIZE_FULL_SPECIAL_CHARS:
        // despite what the manual says, it behaves like htmlentities() and stores accented letters as
        // named HTML entities ("Jamón" -> "Jam&oacute;n"). Escaping is the output's job and every
        // place these values are rendered -- register, receipts, invoices, quotes, work orders, the
        // e-mailed/PDF templates and the grids -- already escapes them. See
        // docs/Tecnico/errores-produccion-upstream.md section 5.
        $this->sale_lib->set_comment($this->request->getPost('comment'));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the invoice number. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetInvoiceNumber(): ResponseInterface|string
    {
        $this->sale_lib->set_invoice_number($this->request->getPost('sales_invoice_number', FILTER_SANITIZE_NUMBER_INT));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * @return ResponseInterface
     */
    public function postSetPaymentType(): ResponseInterface|string    // TODO: This function does not appear to be called anywhere in the code.
    {
        // Read without FILTER_SANITIZE_FULL_SPECIAL_CHARS on purpose. PHP documents that filter as
        // htmlspecialchars() with ENT_QUOTES, but it calls php_escape_html_entities_ex() with all=1,
        // so accented labels came back as HTML entities: "Tarjeta de débito" was stored as
        // "Tarjeta de d&eacute;bito" and stopped matching the grid filters. Escaping belongs to the
        // output, which now handles it. See docs/Tecnico/errores-produccion-upstream.md section 5.
        $this->sale_lib->set_payment_type($this->request->getPost('selected_payment_type'));
        return $this->_reload();    // TODO: Hungarian notation.
    }

    /**
     * Sets PrintAfterSale flag. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): ResponseInterface
    {
        $this->sale_lib->set_print_after_sale($this->request->getPost('sales_print_after_sale') != 'false');
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to include prices in the work order. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetPriceWorkOrders(): ResponseInterface
    {
        $price_work_orders = parse_decimals($this->request->getPost('price_work_orders'));
        $this->sale_lib->set_price_work_orders($price_work_orders);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to email receipt to the customer. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetEmailReceipt(): ResponseInterface
    {
        $this->sale_lib->set_email_receipt($this->request->getPost('email_receipt', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Add a payment to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postAddPayment(): ResponseInterface|string
    {
        $data = [];
        $giftcard = model(Giftcard::class);
        // Read without FILTER_SANITIZE_FULL_SPECIAL_CHARS on purpose. PHP documents that filter as
        // htmlspecialchars() with ENT_QUOTES, but it calls php_escape_html_entities_ex() with all=1,
        // so accented labels came back as HTML entities: "Tarjeta de débito" was stored as
        // "Tarjeta de d&eacute;bito" and stopped matching the grid filters. Escaping belongs to the
        // output, which now handles it. See docs/Tecnico/errores-produccion-upstream.md section 5.
        $payment_type = $this->request->getPost('payment_type');

        // The presale payment is put in the cart by Presale_register when a presale is delivered, for
        // exactly what the customer paid in instalments. Typed by hand it would be money nobody took.
        // No dropdown offers it; this refuses a forged post, on any tab.
        if (Presale_register::is_presale_payment((string) $payment_type)) {
            return $this->_reload(['error' => lang('Presale_register.presale_payment_refused')]);
        }

        if ($payment_type !== lang('Sales.giftcard')) {
            $rules = ['amount_tendered' => 'trim|required|decimal_locale',];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric')];
        } else {
            $rules = ['amount_tendered' => 'trim|required',];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric_giftcard')];
        }

        if (!$this->validate($rules, $messages)) {
            $data['error'] = $payment_type === lang('Sales.giftcard')
                ? lang('Sales.must_enter_numeric_giftcard')
                : lang('Sales.must_enter_numeric');
        } else {
            if ($payment_type === lang('Sales.giftcard')) {
                // In the case of giftcard payment the register input amount_tendered becomes the giftcard number
                $amount_tendered = parse_decimals($this->request->getPost('amount_tendered'));
                $giftcard_num = $amount_tendered;

                $payments = $this->sale_lib->get_payments();
                $payment_type = $payment_type . ':' . $giftcard_num;
                $current_payments_with_giftcard = isset($payments[$payment_type]) ? $payments[$payment_type]['payment_amount'] : 0;
                $cur_giftcard_value = $giftcard->get_giftcard_value($giftcard_num);
                $cur_giftcard_customer = $giftcard->get_giftcard_customer($giftcard_num);
                $customer_id = $this->sale_lib->get_customer();

                if (isset($cur_giftcard_customer) && $cur_giftcard_customer != $customer_id && $cur_giftcard_customer != null) {
                    $data['error'] = lang('Giftcards.cannot_use', [$giftcard_num]);
                } elseif (($cur_giftcard_value - $current_payments_with_giftcard) <= 0 && $this->sale_lib->get_mode() === 'sale') {
                    $data['error'] = lang('Giftcards.remaining_balance', [$giftcard_num, $cur_giftcard_value]);
                } else {
                    $new_giftcard_value = $giftcard->get_giftcard_value($giftcard_num) - $this->sale_lib->get_amount_due();
                    $new_giftcard_value = max($new_giftcard_value, 0);
                    $this->sale_lib->set_giftcard_remainder($new_giftcard_value);
                    $new_giftcard_value = to_currency($new_giftcard_value);
                    $data['warning'] = lang('Giftcards.remaining_balance', [$giftcard_num, $new_giftcard_value]);
                    $amount_tendered = min($this->sale_lib->get_amount_due(), $giftcard->get_giftcard_value($giftcard_num));

                    $this->sale_lib->add_payment($payment_type, $amount_tendered);
                }
            } elseif ($payment_type === lang('Sales.rewards')) {
                $customer_id = $this->sale_lib->get_customer();
                $package_id = $this->customer->get_info($customer_id)->package_id;
                if (!empty($package_id)) {
                    $points = $this->customer->get_info($customer_id)->points;
                    $points = ($points == null ? 0 : $points);

                    $payments = $this->sale_lib->get_payments();
                    $current_payments_with_rewards = isset($payments[$payment_type]) ? $payments[$payment_type]['payment_amount'] : 0;
                    $cur_rewards_value = $points;

                    if (($cur_rewards_value - $current_payments_with_rewards) <= 0) {
                        $data['error'] = lang('Sales.rewards_remaining_balance') . to_currency($cur_rewards_value);
                    } else {
                        $new_reward_value = $points - $this->sale_lib->get_amount_due();
                        $new_reward_value = max($new_reward_value, 0);
                        $this->sale_lib->set_rewards_remainder($new_reward_value);
                        $new_reward_value = str_replace('$', '\$', to_currency($new_reward_value));
                        $data['warning'] = lang('Sales.rewards_remaining_balance') . $new_reward_value;
                        $amount_tendered = min($this->sale_lib->get_amount_due(), $points);

                        $this->sale_lib->add_payment($payment_type, $amount_tendered);
                    }
                }
            } elseif ($payment_type === lang('Sales.cash')) {
                $amount_due = $this->sale_lib->get_total();
                $sales_total = $this->sale_lib->get_total(false);
                $amount_tendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->add_payment($payment_type, $amount_tendered);
                $cash_adjustment_amount = $amount_due - $sales_total;
                if ($cash_adjustment_amount <> 0) {
                    $this->session->set('cash_mode', CASH_MODE_TRUE);
                    $this->sale_lib->add_payment(lang('Sales.cash_adjustment'), $cash_adjustment_amount, CASH_ADJUSTMENT_TRUE);
                }
            } else {
                $amount_tendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->add_payment($payment_type, $amount_tendered);
            }
        }

        return $this->_reload($data);
    }

    /**
     * Multiple Payments. Used in app/Views/sales/register.php
     *
     * @param string $payment_id
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getDeletePayment(string $payment_id): ResponseInterface|string
    {
        helper('url');

        $payment_key = (string) base64url_decode($payment_id);

        if (Presale_register::is_presale_entry($payment_key, $this->sale_lib->get_payments()[$payment_key] ?? [])
            && ($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $this->sale_lib->delete_payment(base64url_decode($payment_id));

        return $this->_reload();
    }

    /**
     * Add an item to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postAdd(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $data = [];

        [$discount, $discount_type] = $this->_effective_discount();

        $item_id_or_number_or_item_kit_or_receipt = $this->request->getPost('item');
        $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);

        // parse_barcode() leaves the quantity at 1 unless the barcode itself
        // carried a weight (a {W:n} token in barcode_formats). If it did, the
        // weight is already known and there is nothing to ask the cashier for.
        $weight_came_from_barcode = ((float) $quantity !== 1.0);

        $mode = $this->sale_lib->get_mode();
        $quantity = ($mode == 'return') ? -$quantity : $quantity;
        $item_location = $this->sale_lib->get_sale_location();

        // A scan supersedes whatever was waiting: if the cashier scanned
        // something else instead of weighing, the old prompt is stale.
        $this->sale_lib->clear_weight_entry();

        if ($mode == 'return' && $this->sale->isValidReceipt($item_id_or_number_or_item_kit_or_receipt)) {
            $this->sale_lib->return_entire_sale($item_id_or_number_or_item_kit_or_receipt);
        } elseif ($this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            // A kit's own code, typed or scanned, becomes "KIT <id>" -- the form the live search
            // sends -- before anything below reads it as an id. See Item_kit::get_item_kit_id_by_number().
            if (count(explode(' ', $item_id_or_number_or_item_kit_or_receipt)) === 1) {
                $kit_id_from_number = $this->item_kit->get_item_kit_id_by_number($item_id_or_number_or_item_kit_or_receipt);

                if ($kit_id_from_number !== null) {
                    $item_id_or_number_or_item_kit_or_receipt = 'KIT ' . $kit_id_from_number;
                }
            }

            // Add kit item to order if one is assigned
            $pieces = explode(' ', $item_id_or_number_or_item_kit_or_receipt);

            $item_kit_id = (count($pieces) > 1) ? $pieces[1] : $item_id_or_number_or_item_kit_or_receipt;
            $item_kit_info = $this->item_kit->get_info($item_kit_id);
            $kit_item_id = $item_kit_info->kit_item_id;
            $kit_price_option = $item_kit_info->price_option;
            $kit_print_option = $item_kit_info->print_option; // 0-all, 1-priced, 2-kit-only

            if ($discount_type == $item_kit_info->kit_discount_type) {
                if ($item_kit_info->kit_discount > $discount) {
                    $discount = $item_kit_info->kit_discount;
                }
            } else {
                $discount = $item_kit_info->kit_discount;
                $discount_type = $item_kit_info->kit_discount_type;
            }

            $print_option = PRINT_ALL; // Always include in list of items on invoice // TODO: This variable is never used in the code

            if (!empty($kit_item_id)) {
                // The kit's own item is an id, and travels marked (Item::id_token()): bare, add_item()
                // reads it as a printed code first and a product whose code was that number came into
                // the sale instead. add_item() rewrites it into the id it resolved, and that item --
                // not the kit's id, which is no item's -- is what the stock warning is about.
                $kit_item_id = Item::id_token($kit_item_id);

                if (!$this->sale_lib->add_item($kit_item_id, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option, $price)) {
                    $data['error'] = lang('Sales.unable_to_add_item');
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock((int) $kit_item_id, $item_location);
                }
            }

            // Add item kit items to order
            $stock_warning = null;
            if (!$this->sale_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } elseif ($stock_warning != null) {
                $data['warning'] = $stock_warning;
            }
        } elseif (!$weight_came_from_barcode && ($weight_item = $this->_item_sold_by_weight($item_id_or_number_or_item_kit_or_receipt)) !== null) {
            // Nothing goes in the cart yet. The item is priced by what it
            // weighs, so the register asks how much it weighs and waits: a line
            // that defaulted to 1 and was never corrected is a sale of one kilo
            // -- or one pound -- that nobody notices.
            //
            // The unit travels with the prompt because the prompt is the only
            // thing telling the cashier which number to type, and asking for
            // kilos on a product priced by the pound is not a labelling
            // mistake. Nothing converts: the price is the price of one of the
            // item's own unit and the weight is stored in that unit.
            $this->sale_lib->set_weight_entry([
                'item_id_or_number' => (string) $item_id_or_number_or_item_kit_or_receipt,
                'name'              => $weight_item->name,
                'item_number'       => $weight_item->item_number,
                'unit_price'        => $weight_item->unit_price,
                'unit_of_measure'   => Item::normalize_unit_of_measure($weight_item->unit_of_measure ?? null)
            ]);
        } else {
            if ($item_id_or_number_or_item_kit_or_receipt == '' || !$this->sale_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_STANDARD, null, null, $price)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $data['warning'] = $this->sale_lib->out_of_stock($item_id_or_number_or_item_kit_or_receipt, $item_location);
            }
        }

        $this->_autosave_open_tab();

        return $this->_reload($data);
    }

    /**
     * Add the item that was waiting for its weight, now that there is one.
     * Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postAddWeight(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $data = [];
        $weight_entry = $this->sale_lib->get_weight_entry();

        if (empty($weight_entry)) {
            // A weight arrived with nothing waiting for it: a double submit, or
            // a page left open while the sale was completed or cancelled
            // somewhere else. Adding a line out of it would be worse than
            // dropping it.
            return $this->_reload($data);
        }

        // NOT parse_decimals(): with number_locale = es_CO that helper reads a
        // dot as the thousands separator, so "0.735" -- what a scale in
        // keyboard mode types -- comes back as 735. See
        // Sale_lib::normalize_weight_input().
        $weight = Sale_lib::normalize_weight_input((string) $this->request->getPost('weight'));
        $scale = Item_quantity::quantity_scale();

        if ($weight === null || bccomp($weight, '0', $scale) <= 0) {
            // The prompt stays up with the item still pending, so the cashier
            // retypes the weight instead of hunting for the product again.
            $data['error'] = Sale_lib::translate_or('Sales.weight_invalid', 'Enter the weight as a number greater than zero.');

            return $this->_reload($data);
        }

        // Explicit scale, never the ambient one: that is derived from currency
        // settings and would drop the third decimal (Item_quantity::quantity_scale()).
        $quantity = bcadd($weight, '0', $scale);

        if ($this->sale_lib->get_mode() == 'return') {
            $quantity = bcmul($quantity, '-1', $scale);
        }

        [$discount, $discount_type] = $this->_effective_discount();

        $item_id_or_number = (string) $weight_entry['item_id_or_number'];
        $item_location = $this->sale_lib->get_sale_location();

        if (!$this->sale_lib->add_item($item_id_or_number, $item_location, $quantity, $discount, $discount_type)) {
            $data['error'] = lang('Sales.unable_to_add_item');
        } else {
            $data['warning'] = $this->sale_lib->out_of_stock($item_id_or_number, $item_location);
            $this->sale_lib->clear_weight_entry();
        }

        $this->_autosave_open_tab();

        return $this->_reload($data);
    }

    /**
     * Turns a raw scale frame into kilograms. Used in app/Views/sales/register.php
     *
     * THE PAGE NEVER INTERPRETS THE FRAME, AND THAT IS THE WHOLE POINT
     *
     * The local agent hands over the bytes exactly as the scale emitted them and refuses to read
     * meaning into them; the meaning lives here, in `scale_format` and `scale_divisor`, which a
     * technician fills in on a settings screen. A second shop with a different scale is then a
     * screen to fill in, not another visit to a counter and another binary to install.
     *
     * What arrives has already survived the register's settling rule (see the scale block in
     * register.php): three separate readings agreed. This method still answers null for anything it
     * cannot read, because a weight is money and a wrong number here is a wrong price with no error
     * anywhere.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postScaleWeight(): ResponseInterface
    {
        $raw = (string) $this->request->getPost('raw');

        // Not the agent's job to know, and not this one's to guess: a till whose transport is the
        // keyboard has no business parsing frames, and answering anything at all would invite a
        // page to feed weights into a register that was never wired for them.
        if (($this->config['scale_transport'] ?? 'keys') !== 'agent') {
            return $this->response->setJSON(['ok' => false, 'code' => 'sin_transporte']);
        }

        $weight = $this->token_lib->parse_scale($raw);

        if ($weight === null) {
            return $this->response->setJSON(['ok' => false, 'code' => 'ilegible']);
        }

        return $this->response->setJSON(['ok' => true, 'weight' => $weight]);
    }

    /**
     * Give up on weighing the item that was scanned. Used in
     * app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postCancelWeight(): ResponseInterface|string
    {
        $this->sale_lib->clear_weight_entry();

        return $this->_reload();
    }

    /**
     * The item behind a scanned code when that item is priced by what it
     * weighs, and null in every other case -- including a code that matches
     * nothing.
     *
     * Looked up exactly the way add_item() looks it up (deleted items excluded)
     * so the register asks for a weight precisely when add_item() would store
     * one.
     *
     * "Priced by weight" is Item's question to answer, not a comparison against
     * one code: this used to test for 'kg' alone and so walked straight past
     * every pound-priced product, adding it silently at quantity 1.
     */
    /**
     * Fija en el catálogo los precios que esta venta acaba de establecer.
     *
     * SE LLAMA DESPUÉS DE QUE LA VENTA ESTÁ CONFIRMADA, Y ESO ES TODO EL DISEÑO.
     *
     * `Sale::save_value()` parecía el sitio natural y es el equivocado por tres razones: se llama
     * también al suspender y en CADA tecleo del carrito de una mesa abierta --así que repreciaría
     * mientras el cajero escribe, violando «al finalizar, nunca antes»--; no ramifica jamás por
     * `sale_type`, así que una devolución repreciaría; y corre dentro de la transacción de la venta,
     * donde un fallo de esto tumbaría un cobro.
     *
     * Aquí el dinero ya está en el cajón y la venta ya está escrita. Por eso esta función **no puede
     * lanzar** y **no envuelve el lote en una transacción**: si falla el tercero de cinco, los otros
     * cuatro quedan preciados. Un repreciado parcial es estrictamente mejor que ninguno; envolverlo
     * convertiría una fila mala en «no quedó nada y mañana los teclean todos otra vez».
     *
     * @return array los artículos que quedaron con precio nuevo
     */
    private function _apply_pending_reprices(int $sale_id, int $employee_id, int $sale_type): array
    {
        // Decisión del dueño: una devolución no reprecia.
        if ($sale_type === SALE_TYPE_RETURN) {
            return [];
        }

        $aplicados = [];

        // El carrito se lee AQUÍ y no de $data['cart']: ese ya pasó por sort_and_filter_cart(), que
        // descarta las líneas con print_option != PRINT_YES. No es fuente de verdad.
        foreach ($this->sale_lib->get_cart() as $line) {
            $reprice = Sale_lib::line_pending_reprice($line);

            if ($reprice === null || !Sale_lib::line_can_be_repriced($line)) {
                continue;
            }

            $item_id = (int) $line['item_id'];

            // El mismo artículo puede venir en varias líneas con la misma intención; se escribe una
            // sola vez.
            if (isset($aplicados[$item_id])) {
                continue;
            }

            try {
                $price = (string) $reprice['price'];

                if (bccomp($price, '0', 2) <= 0) {
                    continue;
                }

                // Se relee el catálogo: otra caja pudo fijar este mismo precio en el minuto que el
                // cajero tardó en cobrar. Si ya dice lo mismo, no hay nada que escribir.
                $catalog_price = $this->item->get_unit_prices([$item_id])[$item_id] ?? null;

                if ($catalog_price === null || bccomp($catalog_price, $price, 2) === 0) {
                    continue;
                }

                Item::with_price_change_context(
                    Item_price_history::SOURCE_SALE,
                    $employee_id,
                    $sale_id
                );

                $item_data = ['unit_price' => $price];

                if ($this->item->save_value($item_data, $item_id)) {
                    $aplicados[$item_id] = ['name' => $line['name'] ?? '', 'price' => $price];
                }
            } catch (Throwable $e) {
                // Observar no puede tumbar lo observado, y aquí lo observado ya se cobró.
                log_message(
                    'critical',
                    'No se pudo fijar el precio del articulo ' . $item_id . ' desde la venta ' . $sale_id . ': ' . $e->getMessage()
                );
            } finally {
                Item::clear_price_change_context();
            }
        }

        return $aplicados;
    }

    /**
     * En qué estado sale la casilla de precio de una línea: `open`, `locked` o `blocked`.
     *
     * **Se decide por el precio del CATÁLOGO, jamás por el de la línea.** El precio de línea de un
     * ingrediente de kit es un '0.00' forzado, y mirarlo abriría un campo que no debe abrirse nunca.
     *
     * @param array $catalog_prices [item_id => precio], leído fresco
     */
    private function _reprice_state(array $line, array $catalog_prices, bool $may_change_price): string
    {
        // Una devolución no reprecia: decisión del dueño. Devolver mercancía no dice nada sobre lo
        // que ese artículo debe costar mañana.
        if (!$may_change_price || $this->sale_lib->is_return_mode() || !Sale_lib::line_can_be_repriced($line)) {
            return 'blocked';
        }

        $catalog_price = $catalog_prices[(int) $line['item_id']] ?? null;

        if ($catalog_price === null) {
            return 'blocked';
        }

        // Cero significa «todavía sin precio», nunca «gratis». Por eso el campo sale abierto y sin
        // pedir confirmación: no hay ningún precio que se esté cambiando.
        return bccomp($catalog_price, '0', 2) === 0 ? 'open' : 'locked';
    }

    /**
     * El repreciado que esta edición está pidiendo, o null si no pide ninguno.
     */
    private function _intended_reprice(string $line, string $price, int $employee_id): ?array
    {
        $cart = $this->sale_lib->get_cart();

        if (!isset($cart[$line])) {
            return null;
        }

        // Un precio de cero no fija nada: es la ausencia de precio, no un precio.
        if (bccomp($price, '0', 2) <= 0) {
            return null;
        }

        $item_id        = (int) ($cart[$line]['item_id'] ?? 0);
        $catalog_prices = $this->item->get_unit_prices([$item_id]);
        $state          = $this->_reprice_state($cart[$line], $catalog_prices, true);

        $unlocked = $this->request->getPost('reprice_unlock') !== null;

        if ($state !== 'open' && !($state === 'locked' && $unlocked)) {
            return null;
        }

        $catalog_price = $catalog_prices[$item_id] ?? null;

        // Si el catálogo ya dice eso, no hay nada que fijar.
        if ($catalog_price !== null && bccomp($catalog_price, $price, 2) === 0) {
            return null;
        }

        return [
            'price'          => $price,
            'previous_price' => $catalog_price,
            'employee_id'    => $employee_id,
        ];
    }

    private function _item_sold_by_weight(?string $item_id_or_number): ?stdClass
    {
        if ($item_id_or_number === null || $item_id_or_number === '') {
            return null;
        }

        $item_info = $this->item->get_info_by_id_or_number($item_id_or_number, false);

        if (empty($item_info)) {
            return null;
        }

        // ?? null covers item rows written before the column existed.
        return Item::unit_of_measure_is_weight($item_info->unit_of_measure ?? null) ? $item_info : null;
    }

    /**
     * A weight as a signed decimal string at the quantity scale, or null when
     * what arrived is not a weight.
     *
     * The sign is handled here rather than inside normalize_weight_input(),
     * which reads a measurement and has no business knowing that a return is
     * recorded as a negative quantity. Refunding weighed goods is a real
     * operation, so "-0,735" has to survive being edited.
     */
    private function _parse_weight_quantity(string $raw): ?string
    {
        $candidate = trim($raw);
        $negative = str_starts_with($candidate, '-');

        $weight = Sale_lib::normalize_weight_input($negative ? substr($candidate, 1) : $candidate);

        if ($weight === null) {
            return null;
        }

        // Explicit scale: the ambient bcmath scale comes from currency
        // settings and would drop the gram.
        return bcadd($negative ? '-' . $weight : $weight, '0', Item_quantity::quantity_scale());
    }

    /**
     * The discount that applies to a line being added: the site default,
     * overridden by the selected customer's own discount when it has one.
     *
     * @return array{0: mixed, 1: mixed} discount and discount type
     */
    private function _effective_discount(): array
    {
        $discount = $this->config['default_sales_discount'];
        $discount_type = $this->config['default_sales_discount_type'];

        // Check if any discount is assigned to the selected customer
        $customer_id = $this->sale_lib->get_customer();
        if ($customer_id != NEW_ENTRY) {
            // Load the customer discount if any
            $customer_discount = $this->customer->get_info($customer_id)->discount;
            $customer_discount_type = $this->customer->get_info($customer_id)->discount_type;
            if ($customer_discount != '') {
                $discount = $customer_discount;
                $discount_type = $customer_discount_type;
            }
        }

        return [$discount, $discount_type];
    }

    /**
     * Edit an item in the sale. Used in app/Views/sales/register.php
     *
     * @param string $line
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postEditItem(string $line): ResponseInterface|string
    {
        if (($presale_edit = $this->_edit_presale_delivery_line($line)) !== null) {
            return $presale_edit;
        }

        $data = [];

        // EL PRECIO SE VUELVE A AUTORIZAR AQUÍ, Y NO ES REDUNDANTE
        //
        // La vista solo pinta la casilla de precio cuando el empleado tiene los dos permisos
        // (`$items_module_allowed && $change_price`, ver _reload()), pero cuando NO los tiene manda
        // igual el precio en un campo oculto --`register.php` lo necesita para que la regla
        // `required` de más abajo no falle--. Este método aceptaba lo que llegara.
        //
        // O sea que hasta hoy cualquiera con sesión podía cambiar el precio de una línea desde las
        // herramientas del navegador. Eso costaba una venta. Cuando el precio empiece a escribirse
        // en el catálogo al finalizar, costaría el catálogo entero.
        $employee_info = $this->employee->get_logged_in_employee_info();

        // Devuelve false sin sesión, y ->person_id sobre false es un error fatal. Una sesión que
        // caduca a mitad de una venta no puede tumbar la caja.
        if ($employee_info === false) {
            return $this->_reload(['error' => lang('Sales.unable_to_add_item')]);
        }

        $employee_id = (int) $employee_info->person_id;

        $may_change_price = $this->employee->has_grant('sales_change_price', $employee_id)
            && $this->employee->has_grant('items', $employee_id);

        $rules = [
            'price'    => 'trim|required|decimal_locale|nonNegativeDecimal',
            'quantity' => 'trim|required|decimal_locale',
            'discount' => 'trim|permit_empty|decimal_locale|nonNegativeDecimal',
        ];

        $messages = [
            'price' => [
                'nonNegativeDecimal' => lang('Sales.negative_price_invalid'),
            ],
            'discount' => [
                'nonNegativeDecimal' => lang('Sales.negative_discount_invalid'),
            ],
        ];

        if ($this->validate($rules, $messages)) {
            $description = $this->request->getPost('description');
            $serialnumber = $this->request->getPost('serialnumber');

            $cart = $this->sale_lib->get_cart();

            // Se IGNORA el precio posteado en vez de rechazar la petición entera. El mismo formulario
            // trae cantidad, descuento, descripción y serie, todas legítimas para un empleado sin el
            // permiso de precio; un 403 le rompería la caja por un campo que ni siquiera ve. El
            // servidor hace lo que esa persona sí puede hacer y descarta lo demás.
            $price = $may_change_price
                ? parse_decimals($this->request->getPost('price'))
                : (string) ($cart[$line]['price'] ?? '0.00');

            if (isset($cart[$line]) && Sale_lib::line_sells_by_weight($cart[$line])) {
                // A weighed line is read the same way the weight field reads
                // it, and for the same reason: parse_decimals() would take the
                // dot in "0.735" as the thousands separator on this tenant and
                // turn 735 grams into 735 kilos. Correcting a line is where a
                // weight is most likely to be retyped, so leaving this path on
                // the general parser would undo the whole point of the other
                // one.
                //
                // Only weighed lines take this branch. A shop that sells by the
                // unit has none, so its edits go through exactly the code they
                // went through before -- this must not become a change in what
                // "1.5" means to a shop that is already trading.
                $quantity = $this->_parse_weight_quantity((string) $this->request->getPost('quantity'));

                if ($quantity === null) {
                    $data['error'] = Sale_lib::translate_or('Sales.weight_invalid', 'Enter the weight as a number greater than zero.');

                    return $this->_reload($data);
                }
            } else {
                $quantity = parse_decimals($this->request->getPost('quantity'));
            }

            $discount_type = $this->request->getPost('discount_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $discount = $discount_type
                ? parse_quantity($this->request->getPost('discount'))
                : parse_decimals($this->request->getPost('discount'));
            $discount = $discount ?: 0;

            // Return mode legitimately uses negative quantities for refunds
            if ($this->sale_lib->get_mode() != 'return' && $quantity < 0) {
                $data['error'] = lang('Sales.negative_quantity_invalid');
                return $this->_reload($data);
            }

            // Business logic: discount bounds depend on discount_type and item values
            if ($discount_type == PERCENT && $discount > 100) {
                $data['error'] = lang('Sales.discount_percent_exceeds_100');
                return $this->_reload($data);
            }

            if ($discount_type == FIXED && bccomp((string)$discount, bcmul((string)abs($quantity), (string)$price, 2), 2) > 0) {
                $data['error'] = lang('Sales.discount_exceeds_item_total');
                return $this->_reload($data);
            }

            $item_location = $this->request->getPost('location', FILTER_SANITIZE_NUMBER_INT);
            $discounted_total = $this->request->getPost('discounted_total') != ''
                ? parse_decimals($this->request->getPost('discounted_total') ?? '')
                : null;

            // LA INTENCIÓN DE REPRECIAR SE DECIDE AQUÍ, EN EL SERVIDOR.
            //
            // El `reprice_unlock` que manda el navegador es solo permiso para USAR un precio que el
            // servidor ya decidió que era cambiable; nunca es la decisión. Un token forjado sobre un
            // ingrediente de kit no hace absolutamente nada.
            $reprice = $may_change_price ? $this->_intended_reprice($line, (string) $price, $employee_id) : null;

            $this->sale_lib->edit_item($line, $description, $serialnumber, $quantity, $discount, $discount_type, $price, $discounted_total);

            if ($reprice !== null) {
                // El precio se aplica a TODAS las líneas del mismo artículo, para que la venta sea
                // coherente consigo misma y el cajero cobre lo que la pantalla dice.
                $lineas = $this->sale_lib->apply_reprice($line, (string) $price, $reprice);

                if ($lineas > 1) {
                    $data['success'] = lang('Sales.reprice_applied_to_lines', [$lineas]);
                }
            }

            $this->sale_lib->empty_payments();

            $data['warning'] = $this->sale_lib->out_of_stock($this->sale_lib->get_item_id($line), $item_location);
        } else {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.error_editing_item');
        }

        $this->_autosave_open_tab();

        return $this->_reload($data);
    }

    /**
     * Deletes an item specified in the parameter from the shopping cart. Used in app/Views/sales/register.php
     *
     * @param int $item_id
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function getDeleteItem(int $item_id): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $this->sale_lib->delete_item($item_id);

        $this->sale_lib->empty_payments();

        $this->_autosave_open_tab();

        return $this->_reload();
    }

    /**
     * Remove the current customer from the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getRemoveCustomer(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->sale_lib->delete_payment(lang('Sales.rewards'));
        $this->sale_lib->clear_invoice_number();
        $this->sale_lib->clear_quote_number();
        $this->sale_lib->remove_customer();

        return $this->_reload();
    }

    /**
     * Complete and finalize a sale. Used in app/Views/sales/register.php
     *
     * @return string
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): string    // TODO: this function is huge.  Probably should be refactored.
    {
        $sale_id = $this->sale_lib->get_sale_id();
        $data = [];

        // An order ticket's tab: never charge a total the cashier has not seen. If the waiter added
        // dishes after this screen was drawn, or the ticket was cancelled from a phone, stop here and
        // redraw -- _reload() brings the dishes in (or drops the cancelled tab) and says why.
        $order_ticket = $this->order_tickets->ticket_for_sale((int) $sale_id);

        if ($order_ticket !== null && ($this->order_tickets->is_cancelled($order_ticket)
            || ($this->order_tickets->is_live($order_ticket) && $this->order_tickets->has_unbilled((int) $order_ticket['order_ticket_id'])))) {
            return $this->_reload(['warning' => lang('Order_tickets.register_changed_before_charge', [$order_ticket['name']])]);
        }

        // A presale delivery (Presale_register). Checked again further down, once the totals are known.
        // A presale payment in a cart that is NOT a delivery is money nobody took -- refused before
        // anything is written.
        $presale = $this->presale_register->presale_for($this->sale_lib);

        // No money is taken outside a shift (owner's decision of 2026-11-20): a sale, a return or an
        // invoice completed without an open cash-up is sealed with no shift, and the close of that day
        // never sees it -- Casaletto sold a whole afternoon that way. A quote and a work order take no
        // money and go on as before; so does an open tab, which is only stored, not completed. A
        // presale delivery has had the same rule since 2026-10-07, with its own message, further down.
        if ($presale === null && !$this->sale_lib->is_quote_mode() && !$this->sale_lib->is_work_order_mode()
            && model(Cashup::class)->get_open_cashup_id() === null) {
            return $this->_reload(['error' => lang('Sales.no_open_cashup')]);
        }

        if ($presale === null && Presale_register::has_presale_payment($this->sale_lib->get_payments())) {
            return $this->_reload(['error' => lang('Presale_register.payment_without_presale')]);
        }

        $data['dinner_table'] = $this->sale_lib->get_dinner_table();

        $data['cart'] = $this->sale_lib->get_cart();

        $data['include_hsn'] = (bool)$this->config['include_hsn'];
        $__time = time();
        $data['transaction_time'] = to_datetime($__time);
        $data['transaction_date'] = to_date($__time);
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');
        $data['comments'] = $this->sale_lib->get_comment();
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $employee_info = $this->employee->get_info($employee_id);
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }

        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['invoice_number_enabled'] = $this->sale_lib->is_invoice_mode();
        $data['cur_giftcard_value'] = $this->sale_lib->get_giftcard_remainder();
        $data['cur_rewards_value'] = $this->sale_lib->get_rewards_remainder();
        // Lo que la casilla «Imprimir recibo» tiene AHORA: su estado inicial para esta venta, o lo que
        // la cajera marco encima. Nunca la configuracion sola -- «Siempre desmarcada» dice como
        // arranca la casilla, no que este prohibido imprimir. Leer la configuracion aqui, como se
        // hizo el 2026-09-18, dejaba la casilla de adorno: la cajera la marcaba y no salia nada.
        //
        // Leer la sesion es seguro porque _reload() la siembra cada vez que dibuja la casilla, y
        // eso es lo que impide que un «si» de una venta anterior se cuele en esta.
        $data['print_after_sale'] = $this->sale_lib->print_after_sale_choice();

        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $data["invoice_number"] = $invoice_number;
        $work_order_number = $this->sale_lib->get_work_order_number();
        $data["work_order_number"] = $work_order_number;
        $quote_number = $this->sale_lib->get_quote_number();
        $data["quote_number"] = $quote_number;
        $customer_info = $this->_load_customer_data($customer_id, $data);

        if ($customer_info != null) {
            $data["customer_comments"] = $customer_info->comments;
        }
        $tax_details = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code
        $data['taxes'] = $tax_details[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->get_payments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_rounding'] = $this->session->get('cash_rounding');
        $data['cash_mode'] = $this->session->get('cash_mode');    // TODO: Duplicated code
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        // Prevent negative total sales (fraud/theft vector) - returns can have negative totals for legitimate refunds
        if ($this->sale_lib->get_mode() != 'return' && bccomp($totals['total'], '0') < 0) {
            $data['error'] = lang('Sales.negative_total_invalid');
            return $this->_reload($data);
        }

        // The delivery, re-read from the database: still open and paid, still the agreed lines, one
        // presale payment for exactly what was paid, and the weight difference covered (§7.3).
        // Read once (summary and agreed lines) and handed to every check and to the save below.
        $presale_facts = null;

        if ($presale !== null) {
            $presale_facts = $this->presale_register->delivery_facts((int) $presale['presale_id']);
            $refusal = $this->presale_register->completion_refusal($presale, $this->sale_lib->get_mode(), $customer_id, $data['cart'], $data['payments'], (bool) $totals['payments_cover_total'], $presale_facts);

            // A lighter weight hands cash back: above the business's limit, only with presales_manage.
            $refusal ??= $this->presale_register->weight_refund_refusal($presale, $data['cart'], (string) $totals['total'], $this->employee->has_grant('presales_manage', $employee_id), $presale_facts);

            if ($refusal !== null) {
                return $this->_reload(['error' => lang($refusal[0], $refusal[1])]);
            }
        }

        if ($data['cash_mode']) {    // TODO: Convert this to ternary notation
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        // A delivery paid by the presale's charge, rounded to the currency, may exceed the register's
        // unrounded total by less than half a unit: no change to hand over, no drawer to open.
        if ($presale !== null && Presale_register::is_rounding_remainder((float) $data['amount_change'])) {
            $data['amount_change'] = 0;
        }

        if ($data['amount_change'] > 0) {
            // Save cash refund to the cash payment transaction if found, if not then add as new Cash transaction

            if (array_key_exists(lang('Sales.cash'), $data['payments'])) {
                $data['payments'][lang('Sales.cash')]['cash_refund'] = $data['amount_change'];
            } else {
                $payment = [
                    lang('Sales.cash') => [
                        'payment_type'   => lang('Sales.cash'),
                        'payment_amount' => 0,
                        'cash_refund'    => $data['amount_change'],
                        // Sale::save_value() lee esta clave sin ?? al guardar cada pago, asi que
                        // sin ella la venta muere con un 500 justo aqui: una venta cobrada por
                        // completo con tarjeta a la que hay que devolver vueltas. No es un ajuste
                        // de redondeo -- es la linea de efectivo que sostiene el cambio.
                        'cash_adjustment' => CASH_ADJUSTMENT_FALSE
                    ]
                ];

                $data['payments'] += $payment;
            }
        }

        /*
         * El cajon es independiente de la impresion: son dos ordenes distintas a la impresora, y
         * por eso se puede abrir sin gastar una tirilla.
         *
         * Se decide AQUI y no arriba porque depende de con que se pago, y los pagos acaban de
         * quedar completos: el bloque anterior agrega la linea de efectivo cuando la venta da
         * cambio. Ese cambio sale del cajon, asi que cuenta.
         */
        $data['open_cash_drawer'] = $this->sale_lib->should_open_cash_drawer($data['payments']);

        $data['print_price_info'] = true;

        if ($this->sale_lib->is_invoice_mode()) {
            $invoice_format = $this->config['sales_invoice_format'];

            // Generate final invoice number (if using the invoice in sales by receipt mode then the invoice number can be manually entered or altered in some way
            if (!empty($invoice_format) && $invoice_number == null) {
                // The user can retain the default encoded format or can manually override it.  It still passes through the rendering step.
                $invoice_number = $this->token_lib->render($invoice_format);
            }


            if ($sale_id == NEW_ENTRY && $this->sale->check_invoice_number_exists($invoice_number)) {
                $data['error'] = lang('Sales.invoice_number_duplicate', [$invoice_number]);
                return $this->_reload($data);
            } else {
                $data['invoice_number'] = $invoice_number;
                $data['sale_status'] = COMPLETED;
                $sale_type = SALE_TYPE_INVOICE;

                $invoice_type = $this->config['invoice_type'];
                if (!Sale_lib::isValidInvoiceType($invoice_type)) {
                    $invoice_type = 'invoice';
                }
                $invoice_view = $invoice_type;

                // Save the data to the sales table
                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
                $data['sale_id'] = 'POS ' . $data['sale_id_num'];

                // Resort and filter cart lines for printing
                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

                if ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error_message'] = lang('Sales.transaction_failed');
                    return $this->_reload($data);
                } else {
                    $this->_apply_pending_reprices((int) $data['sale_id_num'], $employee_id, $sale_type);
                    // Never throws: a ticket register that fails cannot un-charge a paid sale.
                    $this->order_tickets->mark_charged((int) $data['sale_id_num']);
                    // Same: the sales agent's orders loaded into this cart now belong to this sale.
                    $this->_link_applied_agent_orders((int) $data['sale_id_num']);

                    $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
                    $this->sale_lib->clear_all();
                    return view('sales/' . $invoice_view, $data);
                }
            }
        } elseif ($this->sale_lib->is_work_order_mode()) {

            if (!($data['price_work_orders'] == 1)) {
                $data['print_price_info'] = false;
            }

            $data['sales_work_order'] = lang('Sales.work_order');
            $data['work_order_number_label'] = lang('Sales.work_order_number');

            if ($work_order_number == null) {
                // Generate work order number
                $work_order_format = $this->config['work_order_format'];
                $work_order_number = $this->token_lib->render($work_order_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_work_order_number_exists($work_order_number)) {
                $data['error'] = lang('Sales.work_order_number_duplicate');
                return $this->_reload($data);
            } else {
                $data['work_order_number'] = $work_order_number;
                $data['sale_status'] = SUSPENDED;
                $sale_type = SALE_TYPE_WORK_ORDER;

                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return view('sales/work_order', $data);
            }
        } elseif ($this->sale_lib->is_quote_mode()) {
            // A quote charges nothing, but Sale::save_value() stores whatever payments are in the
            // session -- and deducts gift cards and reward points -- whatever the status. Refused
            // here, before any number is used up, rather than saved and explained afterwards.
            if ($this->sale_lib->get_payments() !== []) {
                return $this->_reload(['error' => lang('Sales.quote_no_payments')]);
            }

            $data['sales_quote'] = lang('Sales.quote_document');
            $data['quote_number_label'] = lang('Sales.quote_number');
            $data['quote_valid_until'] = $this->quote_valid_until(time());

            if ($quote_number == null) {
                // Generate quote number
                $quote_format = $this->config['sales_quote_format'];
                $quote_number = $this->token_lib->render($quote_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_quote_number_exists($quote_number)) {
                $data['error'] = lang('Sales.quote_number_duplicate');
                return $this->_reload($data);
            } else {
                $data['quote_number'] = $quote_number;
                $data['sale_status'] = SUSPENDED;
                $sale_type = SALE_TYPE_QUOTE;

                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);
                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return view('sales/quote', $data);
            }
        } else {
            // Save the data to the sales table
            $data['sale_status'] = COMPLETED;
            if ($this->sale_lib->is_return_mode()) {
                $sale_type = SALE_TYPE_RETURN;
            } else {
                $sale_type = SALE_TYPE_POS;
            }

            if ($presale !== null) {
                // The sale and the delivery, both or neither (§7.4).
                $data['sale_id_num'] = $this->_save_presale_delivery((int) $presale['presale_id'], $presale_facts, $sale_id, $data, $customer_id, $employee_id, $invoice_number, $work_order_number, $quote_number, $sale_type, $tax_details);
            } else {
                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
            }

            $data['sale_id'] = 'POS ' . $data['sale_id_num'];

            $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

            if ($data['sale_id_num'] == NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');
                return $this->_reload($data);
            } else {
                // Each table is a disposable per-visit tab, not a permanent
                // fixture: once paid, it's gone from the free-table list
                // entirely rather than sitting there reusable. Ids 1/2
                // (Delivery/Take Away) are pseudo-tables, not real ones --
                // never delete those. See
                // docs/Tecnico/ventas-en-paralelo-pestanas.md section 12.
                if ($this->config['dinner_table_enable'] && (int) $data['dinner_table'] > 2) {
                    $this->dinner_table->delete((int) $data['dinner_table']);
                    $this->_trace_tab('cobra');
                }

                // Aquí, y no una línea antes: la venta ya está confirmada en la base.
                $this->_apply_pending_reprices((int) $data['sale_id_num'], $employee_id, $sale_type);
                // Same moment, same reason: the order ticket this sale charges is closed. Never throws.
                $this->order_tickets->mark_charged((int) $data['sale_id_num']);
                // And the sales agent's orders loaded into a cart that lived only in the session
                // (Delivery, Take Away, no tables) now know their sale. Never throws.
                $this->_link_applied_agent_orders((int) $data['sale_id_num']);

                $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);

                // Validate receipt template to prevent path traversal
                $receipt_template = $this->config['receipt_template'] ?? '';
                if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
                    $receipt_template = 'receipt_default';
                }
                $data['receipt_template_view'] = $receipt_template;

                $this->sale_lib->clear_all();
                return view('sales/receipt', $data);
            }
        }
    }

    /**
     * Email PDF invoice to customer. Used in app/Views/sales/form.php, invoice.php, quote.php, tax_invoice.php and work_order.php
     *
     * @param int $sale_id
     * @param string $type
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getSendPdf(int $sale_id, string $type = 'invoice'): ResponseInterface
    {
        $sale_data = $this->_load_sale_data($sale_id);

        $result = false;
        $message = lang('Sales.invoice_no_email');

        if (!empty($sale_data['customer_email'])) {
            $to = $sale_data['customer_email'];
            $number = array_key_exists($type . "_number", $sale_data) ?  $sale_data[$type . "_number"] : "";
            // Sales.quote is the verb on the register's button ("Cotizar"); the document is a noun.
            $document = $type === 'quote' ? lang('Sales.quote_document') : lang('Sales.' . $type);
            $subject = $document . ' ' . $number;

            $text = $this->config['invoice_email_message'];
            $tokens = [
                new Token_invoice_sequence($number),
                new Token_invoice_count('POS ' . $sale_data['sale_id']),
                new Token_customer((array)$sale_data)
            ];
            $text = $this->token_lib->render($text, $tokens);
            $sale_data['mimetype'] = $this->email_lib->getLogoMimeType();

            // Build img_tag for email views that need it (receipt_email.php)
            $sale_data['img_tag'] = $this->email_lib->buildLogoImgTag();

            // Generate email attachment: invoice in PDF format
            $view = Services::renderer();
            $html = $view->setData($sale_data)->render("sales/$type" . '_email', $sale_data);

            // Load PDF helper
            helper(['dompdf', 'file']);
            $filename = sys_get_temp_dir() . '/' . $document . '-' . str_replace('/', '-', $number) . '.pdf';
            if (file_put_contents($filename, create_pdf($html)) !== false) {
                $result = $this->email_lib->sendEmail($to, $subject, $text, $filename);
            }

            $message = lang($result ? "Sales." . $type . "_sent" : "Sales." . $type . "_unsent") . ' ' . $to;
        }

        $this->sale_lib->clear_all();

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $sale_id]);
    }

    /**
     * Emails sales receipt to customer. Used in app/Views/sales/receipt.php
     *
     * @param int $sale_id
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getSendReceipt(int $sale_id): ResponseInterface
    {
        $sale_data = $this->_load_sale_data($sale_id);

        $result = false;
        $message = lang('Sales.receipt_no_email');

        if (!empty($sale_data['customer_email'])) {
            $sale_data['barcode'] = $this->barcode_lib->generate_receipt_barcode($sale_data['sale_id']);
            $sale_data['img_tag'] = $this->email_lib->buildLogoImgTag();

            $to = $sale_data['customer_email'];
            $subject = lang('Sales.receipt');

            $view = Services::renderer();
            $text = $view->setData($sale_data)->render('sales/receipt_email');

            $result = $this->email_lib->sendEmail($to, $subject, $text);

            $message = lang($result ? 'Sales.receipt_sent' : 'Sales.receipt_unsent') . ' ' . $to;
        }

        $this->sale_lib->clear_all();

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $sale_id]);
    }

    /**
     * @param int $customer_id
     * @param array $data
     * @param bool $stats
     * @return array|stdClass|string|null
     */
    private function _load_customer_data(int $customer_id, array &$data, bool $stats = false): array|string|stdClass|null    // TODO: Hungarian notation
    {
        $customer_info = '';

        if ($customer_id != NEW_ENTRY) {
            $customer_info = $this->customer->get_info($customer_id);
            $data['customer_id'] = $customer_id;

            if (!empty($customer_info->company_name)) {
                $data['customer'] = $customer_info->company_name;
            } else {
                $data['customer'] = $customer_info->first_name . ' ' . $customer_info->last_name;
            }

            $data['first_name'] = $customer_info->first_name;
            $data['last_name'] = $customer_info->last_name;
            $data['customer_email'] = $customer_info->email;
            $data['customer_address'] = $customer_info->address_1;

            if (!empty($customer_info->zip) || !empty($customer_info->city)) {
                $data['customer_location'] = $customer_info->zip . ' ' . $customer_info->city . "\n" . $customer_info->state;
            } else {
                $data['customer_location'] = '';
            }

            $data['customer_account_number'] = $customer_info->account_number;
            $data['customer_discount'] = $customer_info->discount;
            $data['customer_discount_type'] = $customer_info->discount_type;
            $package_id = $this->customer->get_info($customer_id)->package_id;

            if ($package_id != null) {
                $package_name = $this->customer_rewards->get_name($package_id);
                $points = $this->customer->get_info($customer_id)->points;
                $data['customer_rewards']['package_id'] = $package_id;
                $data['customer_rewards']['points'] = empty($points) ? 0 : $points;
                $data['customer_rewards']['package_name'] = $package_name;
            }

            if ($stats) {
                $cust_stats = $this->customer->get_stats($customer_id);
                $data['customer_total'] = empty($cust_stats) ? 0 : $cust_stats->total;
            }

            $data['customer_info'] = implode("\n", [
                $data['customer'],
                $data['customer_address'],
                $data['customer_location']
            ]);

            if ($data['customer_account_number']) {
                $data['customer_info'] .= "\n" . lang('Sales.account_number') . ": " . $data['customer_account_number'];
            }

            // The identity document replaces «Id Impuesto» (docs/Tecnico/documento-de-identidad.md IT6):
            // "CC 1020345678", "NIT 900123456-8"; an old customer without type prints the number alone;
            // no number, no line. Receipts, invoices, quotes and work orders all take it from here.
            $data['customer_document'] = Identity_document::format($customer_info->document_type ?? null, $customer_info->document_number ?? null);

            if ($data['customer_document'] !== '') {
                $data['customer_info'] .= "\n" . $data['customer_document'];
            }
        }

        return $customer_info;
    }

    /**
     * @param $sale_id
     * @return array
     */
    private function _load_sale_data($sale_id): array    // TODO: Hungarian notation
    {
        $this->sale_lib->clear_all();
        $cash_rounding = $this->sale_lib->reset_cash_rounding();
        $data['cash_rounding'] = $cash_rounding;

        $sale_info = $this->sale->get_info($sale_id)->getRowArray();
        $this->sale_lib->copy_entire_sale($sale_id);
        $data = [];
        $data['cart'] = $this->sale_lib->get_cart();
        $data['payments'] = $this->sale_lib->get_payments();
        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        $tax_details = $this->tax_lib->get_taxes($data['cart'], $sale_id);
        $data['taxes'] = $this->sale->get_sales_taxes($sale_id);
        $data['discount'] = $this->sale_lib->get_discount();
        $data['transaction_time'] = to_datetime(strtotime($sale_info['sale_time']));
        $data['transaction_date'] = to_date(strtotime($sale_info['sale_time']));
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');

        $data['include_hsn'] = (bool)$this->config['include_hsn'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $this->session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);
        $data['subtotal'] = $totals['subtotal'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode'] = $this->session->get('cash_mode');    // TODO: Duplicated code.
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $employee_info = $this->employee->get_info($this->sale_lib->get_employee());
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);
        $this->_load_customer_data($this->sale_lib->get_customer(), $data);

        $data['sale_id_num'] = $sale_id;
        $data['sale_id'] = 'POS ' . $sale_id;
        $data['comments'] = $sale_info['comment'];
        $data['invoice_number'] = $sale_info['invoice_number'];
        $data['quote_number'] = $sale_info['quote_number'];
        $data['sale_status'] = $sale_info['sale_status'];
        $data['quote_valid_until'] = (int) $sale_info['sale_type'] === SALE_TYPE_QUOTE
            ? $this->quote_valid_until((int) strtotime($sale_info['sale_time']))
            : null;

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);    // TODO: Duplicated code.

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }
        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale'] = false;

        // Consultar una factura vieja no puede abrir el cajon: no hay dinero entrando.
        $data['open_cash_drawer'] = false;
        $data['price_work_orders'] = false;

        if ($this->sale_lib->get_mode() == 'sale_invoice') {    // TODO: Duplicated code.
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $invoice_type = $this->config['invoice_type'];
        if (!Sale_lib::isValidInvoiceType($invoice_type)) {
            $invoice_type = 'invoice';
        }
        $data['invoice_view'] = $invoice_type;

        // Validate receipt template to prevent path traversal
        $receipt_template = $this->config['receipt_template'] ?? '';
        if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
            $receipt_template = 'receipt_default';
        }
        $data['receipt_template_view'] = $receipt_template;

        return $data;
    }

    /**
     * Persists the active cart immediately when it belongs to an open
     * restaurant table tab, so it survives a disconnect/restart instead of
     * only living in session until Suspend/Complete. No-op outside of
     * dinner-table mode, and on the Delivery/Take Away pseudo-tables. See
     * docs/Tecnico/ventas-en-paralelo-pestanas.md sections 3 and 13.
     */
    /**
     * One line per tab event in writable/logs/cuentas-<date>.log: which session did what to which
     * tab, and what the tab held right after. Production logs only errors, and the access log
     * carries no request bodies, so without this a tab that "goes back to how it was" cannot be
     * explained afterwards -- as happened at Paraíso on 2026-10-19 (docs/Tecnico/
     * ventas-en-paralelo-pestanas.md §14). Never throws: a trace must not cost a sale.
     */
    private function _trace_tab(string $event): void
    {
        if (!$this->config['dinner_table_enable']) {
            return;
        }

        try {
            $lines = [];

            foreach ($this->sale_lib->get_cart() as $line) {
                $lines[] = $line['line'] . ':' . $line['item_id'] . 'x' . $line['quantity'] . '@' . $line['price'];
            }

            $employee = $this->employee->get_logged_in_employee_info();

            $text = implode("\t", [
                date('Y-m-d H:i:s'),
                db_connect()->getDatabase(),
                $event,
                $this->request->getMethod() . ' ' . $this->request->getPath(),
                'empleado=' . ($employee ? $employee->person_id : '-'),
                'sesion=' . substr(md5((string) session_id()), 0, 8),
                'venta=' . $this->sale_lib->get_sale_id(),
                'mesa=' . ($this->sale_lib->get_dinner_table() ?? '-'),
                $lines === [] ? '(vacia)' : implode(' ', $lines),
            ]) . "\n";

            @file_put_contents(WRITEPATH . 'logs/cuentas-' . date('Y-m-d') . '.log', $text, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Deliberately silent: see above.
        }
    }

    private function _autosave_open_tab(): bool
    {
        if (!$this->config['dinner_table_enable']) {
            return false;
        }

        $dinner_table = $this->sale_lib->get_dinner_table();

        if ($dinner_table === null) {
            return false;
        }

        // Delivery (1) and Take Away (2) are pseudo-tables, not tabs: they are
        // never occupied nor released (Dinner_table::occupy()/release() ignore
        // ids <= 2), never deleted on payment (postComplete()/postCancel() both
        // guard on > 2), and id 1 is what Sale_lib::get_dinner_table() falls
        // back to for EVERY new sale once clear_all() has run. Autosaving them
        // as open tabs therefore breaks the one-table-one-tab invariant the tab
        // bar relies on: each cart that started after a lost sale_id inserted
        // yet another OPENED row on table 1, rendering as an extra identical
        // "Delivery" tab that could never be reopened (they all carry the same
        // data-dinner-table-id, so postChangeMode() sees no table change and
        // no-ops). Pseudo-tables keep the stock OSPOS behaviour instead: the
        // cart lives in session until Complete/Suspend.
        if ($dinner_table <= 2) {
            return false;
        }

        $cart = $this->sale_lib->get_cart();
        $sale_id = $this->sale_lib->get_sale_id();

        // An order ticket cancelled from a phone while this till still had its tab open. save_value()
        // would write the sale back as OPENED and resurrect a tab everybody else already closed; the
        // next render drops it from this till instead (_sync_order_ticket()).
        $ticket = $this->order_tickets->ticket_for_sale((int) $sale_id);

        if ($ticket !== null && $this->order_tickets->is_cancelled($ticket)) {
            return false;
        }

        if (count($cart) === 0) {
            // A tab the cashier emptied is saved EMPTY. save_value() refuses an empty cart, and
            // until 2026-10-19 that refusal kept the last product in the database: deleting every
            // line, then going to another tab, brought that product back the next time the tab was
            // opened. Seen at Paraíso the same day ("se regresa a los productos iniciales").
            if ($sale_id === NEW_ENTRY || !$this->sale->empty_open_sale($sale_id)) {
                return false;
            }

            $this->_trace_tab('vacia');

            return true;
        }

        $sale_status = OPENED;
        $payments = $this->sale_lib->get_payments();
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number = $this->sale_lib->get_quote_number();
        $sale_type = $this->sale_lib->get_sale_type();

        if ($sale_type == '' || $sale_type === null) {
            $sale_type = SALE_TYPE_POS;
        }

        $comment = $this->sale_lib->get_comment();
        $sales_taxes = [[], []];

        $new_sale_id = $this->sale->save_value($sale_id, $sale_status, $cart, $customer_id, $employee_id, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes);

        if ($new_sale_id > 0 && $sale_id === NEW_ENTRY) {
            $this->sale_lib->set_sale_id($new_sale_id);
        }

        $this->_trace_tab($new_sale_id > 0 ? 'guarda' : 'no-guarda');

        // Whether the tab really reached the database. Order tickets only stamp a dish as billed after
        // this is true; every other caller ignores it.
        return $new_sale_id > 0;
    }

    // ---------------------------------------------------------------------------------------------
    // Presale deliveries (docs/Tecnico/venta-anticipada.md §7)
    //
    // A delivery is a cart nobody may change except the weight of lines sold by weight. The guards
    // are a deny-list: EVERY register endpoint that changes the cart, its customer, its payments,
    // its mode or location, or replaces it with another sale must ask first --
    // _refuse_on_presale_delivery() (changes), _refuse_while_presale_delivery() (replacements) or
    // presale_register->presale_for() directly. A new register endpoint without one is a hole.
    // ---------------------------------------------------------------------------------------------

    /**
     * Sends a fully paid presale to the register to be delivered (D17). Posted, with CSRF, by the
     * presale's own screen; answers with a redirect to the register showing the delivery, or back to
     * where it came from with the reason.
     *
     * TABLES ON: A TAB OF ITS OWN
     *
     * Like an order ticket (OrderTickets::postCreate()): a throwaway table named after the presale, an
     * OPENED sale on it, and the presale linked to that sale (presales.sale_id), all in one
     * transaction. The cashier can switch to another tab and come back, reload, or open it from
     * another till: the link in the database is what tells the register it is a delivery.
     *
     * TABLES OFF: THE CART ITSELF
     *
     * The tab mechanism does not exist without Tables. The tab bar is only drawn with
     * dinner_table_enable, postChangeMode() only switches carts with it, and
     * Sale_lib::get_dinner_table() is null without it. A tab created anyway would be an OPENED sale
     * nobody can reach. So the delivery is loaded into the register's own cart, which is how every
     * sale of such a business works: the cart lives in the session until it is completed, and only
     * the session knows it is a delivery (Sale_lib::get_presale_id()). Nothing is written before
     * completion, so a lost session costs the cart and nothing else.
     *
     * EITHER WAY, A CART IN PROGRESS IS NEVER THROWN AWAY
     *
     * Loading the delivery replaces the session cart. When that cart holds lines that are not saved
     * anywhere -- any sale without Tables, or on the Delivery/Take Away pseudo-tables -- the delivery
     * is refused until the cashier completes or suspends it. A saved tab can be left, as the tab bar
     * leaves it.
     *
     * @noinspection PhpUnused
     */
    public function postDeliverPresale(int $presale_id = 0): RedirectResponse
    {
        if (!Presales::is_enabled()) {
            return $this->_presale_refusal(lang('Presale_register.disabled'));
        }

        $employee_id = (int) $this->employee->get_logged_in_employee_info()->person_id;

        if (!$this->employee->has_grant('presales', $employee_id)) {
            return $this->_presale_refusal(lang('Presale_register.no_grant'));
        }

        // Owner's decision of 2026-10-07: no delivery outside a shift. Completing checks it again.
        if (model(Cashup::class)->get_open_cashup_id() === null) {
            return $this->_presale_refusal(lang('Presale_register.no_open_cashup'));
        }

        $presales = model(Presale::class);
        $summary = $presales->get_summary($presale_id, date('Y-m-d'));

        if ($summary === null) {
            return $this->_presale_refusal(lang('Presale_register.not_found'));
        }

        $number = $presales->number($presale_id);

        if ($summary['status'] !== Presale::STATUS_OPEN) {
            return $this->_presale_refusal(lang('Presale_register.not_open', [$number]));
        }

        // D11, on the server: never with a balance, whatever the screen that posted this showed.
        if ($summary['state'] !== Presale::STATE_PAID) {
            return $this->_presale_refusal(lang('Presale_register.balance_pending', [$number, to_currency($summary['balance'])]));
        }

        $current = $this->presale_register->presale_for($this->sale_lib);

        if ($current !== null && (int) $current['presale_id'] === $presale_id) {
            return redirect()->to('sales');
        }

        if (!$this->_register_cart_can_be_left()) {
            return $this->_presale_refusal(lang('Presale_register.register_busy'));
        }

        $opened = $this->config['dinner_table_enable']
            ? $this->_open_presale_tab($summary, $number, $employee_id)
            : $this->_load_presale_cart($summary);

        if ($opened !== true) {
            return $this->_presale_refusal(lang($opened));
        }

        return redirect()->to('sales');
    }

    /**
     * Back to the screen that sent the presale, saying why it did not reach the register.
     */
    private function _presale_refusal(string $message): RedirectResponse
    {
        return redirect()->back()->with('error', $message);
    }

    /**
     * Whether the cart on screen can be replaced without losing anything: it is empty, or it is a
     * table tab that autosave already keeps in the database.
     */
    private function _register_cart_can_be_left(): bool
    {
        if ($this->sale_lib->get_cart() === []) {
            return true;
        }

        return $this->config['dinner_table_enable']
            && (int) $this->sale_lib->get_dinner_table() > 2
            && $this->sale_lib->get_sale_id() > 0;
    }

    /**
     * Tables off: the delivery becomes the register's cart. True, or the language key of the reason.
     */
    private function _load_presale_cart(array $presale): bool|string
    {
        $this->sale_lib->clear_all();

        if (!$this->presale_register->load($this->sale_lib, $presale)) {
            $this->sale_lib->clear_all();

            return 'Presale_register.items_missing';
        }

        return true;
    }

    /**
     * Tables on: the delivery gets its own tab, or the tab it already has. True, or the language key
     * of the reason.
     */
    private function _open_presale_tab(array $presale, string $number, int $employee_id): bool|string
    {
        $presale_id = (int) $presale['presale_id'];
        $linked = $presale['sale_id'] === null ? null : (int) $presale['sale_id'];

        // Pressed twice, or from another till: the tab already exists. Go to it as the tab bar does;
        // _reload() puts the delivery back exactly as agreed if what was saved is not.
        if ($this->_go_to_presale_tab($presale_id, $linked)) {
            return true;
        }

        // The cart first, the tab after: a presale whose products can no longer be loaded must not
        // leave an empty tab behind.
        $this->sale_lib->clear_all();

        if (!$this->presale_register->load($this->sale_lib, $presale)) {
            $this->sale_lib->clear_all();

            return 'Presale_register.items_missing';
        }

        $location_id = (int) $presale['location_id'];
        $db = db_connect();

        if (!$db->transBegin()) {
            $this->sale_lib->clear_all();

            return 'Presale_register.open_failed';
        }

        try {
            $table_id = $this->dinner_table->create_at(mb_substr($number, 0, 30), $location_id, true);
            $sale_id = $table_id > 0 ? $this->sale->create_open_sale($employee_id, $table_id, $location_id) : 0;
            // Over no link, or over the stale one read above: a second till doing the same at the
            // same moment finds the row changed and is refused.
            $attached = $sale_id > 0 && $this->presale_register->attach($presale_id, $sale_id, $linked);

            // Each step checked for its return value and not only for an exception: DBDebug is off in
            // production, where a failed insert answers false instead of throwing.
            if (!$attached || !$db->transCommit()) {
                $db->transRollback();
                $this->sale_lib->clear_all();

                // The usual loser of the race: another till linked its tab a moment ago. Go there.
                $now = model(Presale::class)->get_info($presale_id);

                if ($now !== null && $now['sale_id'] !== null && $this->_go_to_presale_tab($presale_id, (int) $now['sale_id'])) {
                    return true;
                }

                return 'Presale_register.open_failed';
            }
        } catch (Throwable $e) {
            $db->transRollback();
            $this->sale_lib->clear_all();
            log_message('error', 'No se pudo abrir la entrega de la preventa ' . $presale_id . ': ' . $e->getMessage());

            return 'Presale_register.open_failed';
        }

        $this->sale_lib->set_dinner_table($table_id);
        $this->sale_lib->set_sale_id($sale_id);
        $this->_autosave_open_tab();

        return true;
    }

    /**
     * Loads the delivery's existing tab, when $sale_id is one: an OPENED sale. False otherwise.
     */
    private function _go_to_presale_tab(int $presale_id, ?int $sale_id): bool
    {
        if ($sale_id === null || !$this->sale->exists($sale_id) || $this->sale->get_sale_status($sale_id) !== OPENED) {
            return false;
        }

        $this->sale_lib->clear_all();
        $this->sale_lib->copy_entire_sale($sale_id);
        $this->sale_lib->set_presale_id($presale_id);

        return true;
    }

    /**
     * «Devolver a preventas»: takes the delivery off the register without delivering it -- the wrong
     * presale was sent, or the customer did not come. Its open tab, if it has one, is cancelled and
     * unlinked; the presale itself is not touched and stays open and paid, ready to be sent again.
     *
     * This is the delivery's own way out. postCancel() stays refused on a delivery because it deletes
     * whatever sale is on screen, and postSuspend() because a suspended sale rewrites its payments.
     *
     * @noinspection PhpUnused
     */
    public function postReleasePresale(): ResponseInterface|string
    {
        $presale = $this->presale_register->presale_for($this->sale_lib);

        if ($presale === null) {
            return $this->_reload();
        }

        $this->_drop_presale_delivery($presale, true);

        return $this->_reload(['success' => lang('Presale_register.released', [$this->presale_register->number((int) $presale['presale_id'])])]);
    }

    /**
     * The register's current cart is the delivery of a presale. Every action that would change what
     * was agreed asks this first and gets the redraw with the reason instead. Null -- go ahead -- for
     * every other cart, which is what keeps the register exactly as it was for everything else.
     */
    private function _refuse_on_presale_delivery(): ResponseInterface|string|null
    {
        if ($this->presale_register->presale_for($this->sale_lib) === null) {
            return null;
        }

        return $this->_reload(['error' => lang('Presale_register.locked')]);
    }

    /**
     * The register's current cart is a delivery and the action would replace the cart with another
     * sale (unsuspending one, opening a new table): the delivery is completed or released first.
     * Without Tables the delivery lives only in the session and would be thrown away without a word.
     */
    private function _refuse_while_presale_delivery(): ResponseInterface|string|null
    {
        if ($this->presale_register->presale_for($this->sale_lib) === null) {
            return null;
        }

        return $this->_reload(['error' => lang('Presale_register.delivery_in_progress')]);
    }

    /**
     * postEditItem() on a delivery: the only change there is the real weight of a line sold by weight,
     * at the agreed price (T18, D22). Price, discount, description and anything else posted are
     * ignored; any other line is refused. Null when the cart is not a delivery.
     */
    private function _edit_presale_delivery_line(string $line): ResponseInterface|string|null
    {
        $presale = $this->presale_register->presale_for($this->sale_lib);

        if ($presale === null) {
            return null;
        }

        $cart = $this->sale_lib->get_cart();

        if ($presale['status'] !== Presale::STATUS_OPEN || !isset($cart[$line]) || !Presale_register::is_adjustable_weight_line($cart[$line])) {
            return $this->_reload(['error' => lang('Presale_register.weight_only')]);
        }

        $quantity = $this->_parse_weight_quantity((string) $this->request->getPost('quantity'));

        if ($quantity === null || bccomp($quantity, '0', Item_quantity::quantity_scale()) <= 0) {
            return $this->_reload(['error' => Sale_lib::translate_or('Sales.weight_invalid', 'Enter the weight as a number greater than zero.')]);
        }

        $agreed = $cart[$line];

        $this->sale_lib->edit_item(
            $line,
            (string) ($agreed['description'] ?? ''),
            (string) ($agreed['serialnumber'] ?? ''),
            $quantity,
            (string) $agreed['discount'],
            (string) $agreed['discount_type'],
            (string) $agreed['price']
        );

        // The total changed, so whatever was tendered against the old one goes, as on any edit; the
        // presale payment is put back at once so the autosaved tab keeps it.
        $this->sale_lib->empty_payments();
        $this->presale_register->ensure_payment($this->sale_lib, (int) $presale['presale_id']);
        $this->_autosave_open_tab();

        return $this->_reload();
    }

    /**
     * Keeps a delivery the way it was agreed on every redraw, and drops it when the presale is no
     * longer open (cancelled, or delivered from another till). Called by _reload() before the cart is
     * read. Costs nothing for a cart that is not a delivery beyond Presale_register::presale_for().
     */
    private function _sync_presale_delivery(array &$data): void
    {
        $data['presale_delivery'] = null;

        $presale = $this->presale_register->presale_for($this->sale_lib);

        if ($presale === null) {
            return;
        }

        $presale_id = (int) $presale['presale_id'];
        $number = $this->presale_register->number($presale_id);

        if ($presale['status'] !== Presale::STATUS_OPEN) {
            $this->_drop_presale_delivery($presale);
            $this->_append_message($data, 'warning', lang('Presale_register.no_longer_open', [$number]));

            return;
        }

        // A tab brought back from the database goes through copy_entire_sale(), whose add_item() merges
        // two lines of the same product into one at the first line's price. Rebuilt from the presale,
        // keeping the weights the cashier already entered.
        if (!$this->presale_register->cart_matches($presale_id, $this->sale_lib->get_cart())) {
            if ($this->presale_register->restore($this->sale_lib, $presale, $this->sale_lib->get_sale_id())) {
                $this->_autosave_open_tab();
            }
        }

        $this->presale_register->ensure_delivery_state($this->sale_lib, $presale);

        $data['presale_delivery'] = [
            'presale_id' => $presale_id,
            'number'     => $number,
        ];
    }

    /**
     * Takes a delivery off this register. Its open sale is cancelled and unlinked only when the
     * presale was cancelled, or when the cashier releases a still open one ($release); a presale
     * delivered from another till owns that sale -- completed -- and this register just forgets it.
     */
    private function _drop_presale_delivery(array $presale, bool $release = false): void
    {
        $sale_id = $this->sale_lib->get_sale_id();
        $undelivered = $presale['status'] === Presale::STATUS_CANCELED || ($release && $presale['status'] === Presale::STATUS_OPEN);

        if ($undelivered && $sale_id > 0 && (int) ($presale['sale_id'] ?? 0) === $sale_id) {
            try {
                if ($this->sale->get_sale_status($sale_id) === OPENED) {
                    $dinner_table = $this->sale->get_dinner_table($sale_id);
                    $this->sale->delete($sale_id);

                    if ($dinner_table !== null && (int) $dinner_table > 2) {
                        $this->dinner_table->delete((int) $dinner_table);
                    }
                }
            } catch (Throwable $e) {
                log_message('critical', 'No se pudo cerrar la entrega de la preventa ' . $presale['presale_id'] . ': ' . $e->getMessage());
            }

            $this->presale_register->detach((int) $presale['presale_id'], $sale_id);
        }

        $this->sale_lib->clear_all();
    }

    /**
     * Completes a delivery: the sale and the presale's "delivered" in ONE transaction, so there is
     * never a sale without its delivery nor a delivery without its sale (§7.4).
     *
     * Sale::save_value() opens transactions of its own; CodeIgniter nests them, so only this
     * outermost one commits or rolls back. Presale::mark_delivered() locks the presale row and
     * refuses one that is no longer open and fully paid: two tills completing the same delivery at
     * once produce one sale, and the second rolls back everything it wrote, stock included.
     *
     * $facts is what postComplete() already read (Presale_register::delivery_facts()): nothing about
     * the presale is read again here except by mark_delivered(), under the row lock.
     *
     * @return int the sale id, or NEW_ENTRY when nothing was written
     */
    private function _save_presale_delivery(int $presale_id, array $facts, int $sale_id, array &$data, int $customer_id, int $employee_id, ?string $invoice_number, ?string $work_order_number, ?string $quote_number, int $sale_type, array &$tax_details): int
    {
        $db = db_connect();

        if (!$db->transBegin()) {
            $data['error'] = lang('Presale_register.delivery_failed');

            return NEW_ENTRY;
        }

        try {
            $saved = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);

            // The real weights, when they differ from the agreed ones, are recorded on the presale: a
            // lighter weight hands cash back across the counter, and that has to be readable later.
            // What went back and, when it was above the business's limit, who authorised it: the
            // cashier completing it, who postComplete() checked holds presales_manage.
            $adjusted = $this->presale_register->weight_adjustments($presale_id, $data['cart'], $facts['lines']);
            $recorded = true;

            if ($adjusted !== []) {
                $paid = (string) ($facts['summary']['paid'] ?? '0');
                $refund = Presale_register::weight_refund($paid, (string) $data['total']);
                $over_limit = Presale_register::weight_refund_over_limit(Presale_register::weight_refund_raw($paid, (string) $data['total']), (string) ($facts['summary']['total'] ?? '0'));

                $recorded = model(Presale_event::class)->log($presale_id, 'quantity_adjusted', $employee_id, [
                    'sale_id'       => $saved,
                    'lines'         => $adjusted,
                    'refund'        => $refund,
                    'authorized_by' => $over_limit ? $employee_id : null,
                ]);
            }

            if ($saved <= 0 || !model(Presale::class)->mark_delivered($presale_id, $saved, $employee_id) || !$recorded || !$db->transCommit()) {
                $db->transRollback();
                $data['error'] = lang('Presale_register.delivery_failed');

                return NEW_ENTRY;
            }

            return $saved;
        } catch (Throwable $e) {
            $db->transRollback();
            log_message('error', 'No se pudo completar la entrega de la preventa ' . $presale_id . ': ' . $e->getMessage());
            $data['error'] = lang('Presale_register.delivery_failed');

            return NEW_ENTRY;
        }
    }

    /**
     * Keeps the active tab in step with its order ticket, when it is one. Called by _reload() before
     * the cart is read, so what the cashier sees is always what will be charged.
     *
     * THE REGISTER PULLS. The waiter's phone never writes sales_items: this till's cart would
     * overwrite it on the next keystroke. Instead, the dishes the till has not brought in yet are
     * added to the CART here -- through the register's own add logic, see Order_ticket_register -- the
     * tab is autosaved, and only when that save succeeded are they stamped as billed. If the save did
     * not happen, the cart is put back exactly as it was: stamped-less dishes are pulled again on the
     * next render, and a cart that kept them would carry them twice.
     *
     * A ticket cancelled from a phone is dropped from this till instead: _autosave_open_tab() already
     * refuses to write it back as OPENED, and here the stale cart is cleared.
     *
     * Dishes the waiter changed after the till had them are NOT applied to the cart: the cashier may
     * already have adjusted it. They are listed on screen (D9) until the cashier acknowledges them.
     *
     * Nothing here can stop a sale: Order_ticket_register never throws, and a sale that is not a
     * ticket's -- nearly all of them -- costs one cached lookup.
     */
    private function _sync_order_ticket(array &$data): void
    {
        $ticket = $this->order_tickets->ticket_for_sale((int) $this->sale_lib->get_sale_id());

        if ($ticket === null) {
            return;
        }

        $name = (string) $ticket['name'];

        if ($this->order_tickets->is_cancelled($ticket)) {
            $this->sale_lib->clear_all();
            $this->_append_message($data, 'warning', lang('Order_tickets.register_cancelled', [$name]));

            return;
        }

        if (!$this->order_tickets->is_live($ticket)) {
            return;
        }

        $ticket_id = (int) $ticket['order_ticket_id'];
        $before    = $this->sale_lib->get_cart();
        $pulled    = $this->order_tickets->add_unbilled_to_cart($this->sale_lib, $ticket_id, $this->sale_lib->get_sale_location());

        if ($pulled['added'] !== []) {
            if ($this->_autosave_open_tab()) {
                $this->order_tickets->mark_billed($pulled['added']);
                $this->_append_message($data, 'success', lang('Order_tickets.register_pulled', [$name, count($pulled['added'])]));
            } else {
                $this->sale_lib->set_cart($before);
            }
        }

        if ($pulled['skipped'] > 0) {
            $this->_append_message($data, 'warning', lang('Order_tickets.register_skipped', [$name, $pulled['skipped']]));
        }

        $data['order_ticket_changes'] = [
            'name'  => $name,
            'lines' => $this->order_tickets->billing_changes($ticket_id),
        ];
    }

    /**
     * The register shows one warning and one success message per screen. A second message is added
     * to the first instead of replacing it, so an out-of-stock warning is not lost behind a ticket's.
     */
    private function _append_message(array &$data, string $key, string $message): void
    {
        $data[$key] = empty($data[$key]) ? $message : $data[$key] . ' ' . $message;
    }

    /**
     * The cashier saw the order ticket changes listed on the register and dealt with them.
     *
     * @noinspection PhpUnused
     */
    public function postAcknowledgeOrderTicket(): ResponseInterface|string
    {
        $ticket = $this->order_tickets->ticket_for_sale((int) $this->sale_lib->get_sale_id());

        if ($ticket !== null) {
            $this->order_tickets->acknowledge((int) $ticket['order_ticket_id']);
        }

        return $this->_reload();
    }

    // ---------------------------------------------------------------------------------------------
    // Sales agent (docs/Tecnico/agente-de-ventas.md §7)
    //
    // The seller dictates or types an order in the panel (sales/agent_panel.php); it is held outside
    // the cart until they approve it, and approving it posts here. The checks and the loading live in
    // Sales_agent_register; what needs this controller -- the tab's autosave, the session, the
    // redraw -- lives here. Nothing in this section may stop the register from charging: with the
    // agent off, without its tables or failing, the register renders and charges exactly as before.
    // ---------------------------------------------------------------------------------------------

    /**
     * The seller approved the agent's order (with the button or by voice): it goes into the account
     * on screen, whole or not at all. Posted by the panel as a classic form; answers with the
     * register.
     *
     * Reads from the POST: `order_id`, `approved_via` (`button` | `voice`; anything else is
     * `button`) and `request_token`, the single-use token of Order_ticket_request_guard. The register
     * does no Post/Redirect/Get, so an F5 after approving resends this form: the second arrival of
     * the same token loads nothing and only says it was already loaded.
     *
     * On a real table the order is autosaved into the open tab and gets its sale_id now; if that
     * save fails the cart is put back as it was (the pattern of _sync_order_ticket()). On Delivery,
     * Take Away or without tables the cart lives only in the session: the order id is kept under
     * Sales_agent_gate::SESSION_APPLIED_KEY and postComplete() links it to the sale.
     *
     * @noinspection PhpUnused
     */
    public function postAgentApply(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        try {
            $gate = $this->_sales_agent_gate();
            $employee_id = (int) $this->employee->get_logged_in_employee_info()->person_id;

            if (!$gate->can_use($employee_id)) {
                return $this->_reload(['error' => lang('Sales_agent.gate_' . $gate->status($employee_id))]);
            }

            $session_token_hash = $gate->session_token_hash();
        } catch (Throwable $e) {
            log_message('critical', 'Agente de ventas (postAgentApply): ' . $e->getMessage());

            return $this->_reload(['error' => lang('Sales_agent.gate_disabled')]);
        }

        $token = (string) $this->request->getPost(Order_ticket_request_guard::FIELD);

        if (!(new Order_ticket_request_guard())->claim($token === '' ? null : $token)) {
            // No token at all is a page drawn before the form had one; a used one is the F5.
            return $this->_reload($token === ''
                ? ['error' => lang('Sales_agent.apply_stale_form')]
                : ['warning' => lang('Sales_agent.apply_already_applied')]);
        }

        $order_id = (int) $this->request->getPost('order_id', FILTER_SANITIZE_NUMBER_INT);
        $approved_via = (string) $this->request->getPost('approved_via');

        [$discount, $discount_type] = $this->_effective_discount();
        $dinner_table = $this->sale_lib->get_dinner_table();

        $context = [
            'item_location'      => $this->sale_lib->get_sale_location(),
            'customer_id'        => $this->sale_lib->get_customer(),
            'discount'           => (string) $discount,
            'discount_type'      => (int) $discount_type,
            'dinner_table_id'    => $dinner_table,
            'mode'               => $this->sale_lib->get_mode(),
            'session_token_hash' => $session_token_hash,
            // The version of the order the panel showed (Sales_agent_orders::version_of()): apply()
            // loads it only if, once claimed, it still holds exactly that. Missing means `changed`.
            'order_version'      => substr((string) $this->request->getPost('order_version'), 0, 64),
        ];

        $before = $this->sale_lib->get_cart();
        $register = $this->_sales_agent_register();
        $result = $register->apply($this->sale_lib, $order_id, $context);

        if (!$result['ok']) {
            return $this->_reload(['error' => lang('Sales_agent.apply_' . $result['error'])]);
        }

        $sale_id = null;

        if ($this->config['dinner_table_enable'] && $dinner_table !== null && $dinner_table > 2) {
            try {
                $saved = $this->_autosave_open_tab();
            } catch (Throwable $e) {
                log_message('critical', 'Agente de ventas (postAgentApply, autosave, pedido ' . $order_id . '): ' . $e->getMessage());
                $saved = false;
            }

            if (!$saved) {
                // The tab in the database never got the order: neither does the cart on screen, and
                // the order is open again to approve (apply() left it claimed, `applying`).
                $this->sale_lib->set_cart($before);
                $register->release($order_id);

                return $this->_reload(['error' => lang('Sales_agent.apply_save_failed')]);
            }

            $sale_id = $this->sale_lib->get_sale_id();
        }

        $register->mark_applied($order_id, $approved_via, $sale_id);

        if ($sale_id === null) {
            $this->_remember_applied_agent_order($order_id);
        }

        $data = ['success' => lang('Sales_agent.apply_done')];

        if ($result['warnings'] !== []) {
            $data['warning'] = implode(' ', $result['warnings']);
        }

        return $this->_reload($data);
    }

    /**
     * Through Factories, not `new`, so a test can put a double in their place
     * (Factories::injectMock('libraries', Sales_agent_gate::class, $double)): "no tables" and "the
     * agent throws" cannot be produced otherwise on a database shared between test files.
     */
    private function _sales_agent_gate(): Sales_agent_gate
    {
        return Factories::libraries(Sales_agent_gate::class);
    }

    private function _sales_agent_register(): Sales_agent_register
    {
        return Factories::libraries(Sales_agent_register::class);
    }

    /**
     * An order loaded into a cart that has no sale yet. A list: the seller may load several orders
     * into the same account before charging it.
     */
    private function _remember_applied_agent_order(int $order_id): void
    {
        $applied = $this->session->get(Sales_agent_gate::SESSION_APPLIED_KEY);
        $applied = is_array($applied) ? array_values($applied) : [];

        if (!in_array($order_id, $applied, true)) {
            $applied[] = $order_id;
        }

        $this->session->set(Sales_agent_gate::SESSION_APPLIED_KEY, $applied);
    }

    /**
     * The cart that held the orders under SESSION_APPLIED_KEY has a sale now (it was completed, or
     * carried to a real table): each order gets that sale_id and the key is emptied. Never throws:
     * completing a sale cannot depend on it.
     *
     * AUDIT CAVEAT (known, left as is): the link says "this order was loaded into the cart that became
     * this sale", not "this sale contains the order's lines". The cashier may have removed or changed
     * those lines before completing, and the order is linked all the same. Whoever audits agent sales
     * must compare the order's lines with sales_items, not trust the link alone.
     */
    private function _link_applied_agent_orders(int $sale_id): void
    {
        try {
            $applied = $this->session->get(Sales_agent_gate::SESSION_APPLIED_KEY);

            if ($applied === null) {
                return;
            }

            $this->session->remove(Sales_agent_gate::SESSION_APPLIED_KEY);

            if ($sale_id <= 0) {
                return;
            }

            $register = $this->_sales_agent_register();

            foreach ((array) $applied as $order_id) {
                $register->link_sale((int) $order_id, $sale_id);
            }
        } catch (Throwable $e) {
            log_message('critical', 'Agente de ventas (link_sale, venta ' . $sale_id . '): ' . $e->getMessage());
        }
    }

    /**
     * What the register view needs to draw the agent's panel (contract §6). The panel is not drawn
     * unless `status` is `ready`; with `usable` false it is drawn switched off.
     *
     * NEVER THROWS and costs nothing beyond the gate when the agent is not ready for this employee:
     * a business that never turned it on pays one settings lookup. Any failure answers `disabled`,
     * and the register renders exactly as it did before the agent existed.
     *
     * @return array{status: string, usable: bool, voice: bool, state: ?array, apply_token: string}
     */
    private function _sales_agent_view_data(array $data): array
    {
        $off = ['status' => 'disabled', 'usable' => false, 'voice' => false, 'state' => null, 'apply_token' => ''];

        try {
            $gate = $this->_sales_agent_gate();
            $status = $gate->status((int) $this->employee->get_logged_in_employee_info()->person_id);

            if ($status !== 'ready') {
                return ['status' => $status] + $off;
            }

            return [
                'status'      => 'ready',
                // A return, a quote, a work order, an invoice or a presale delivery is not where an
                // order is loaded: the panel is shown switched off.
                'usable'      => ($data['mode'] ?? '') === 'sale' && ($data['presale_delivery'] ?? null) === null,
                'voice'       => $gate->has_voice(),
                'state'       => $this->_sales_agent_state($gate, $data),
                'apply_token' => (new Order_ticket_request_guard())->issue(),
            ];
        } catch (Throwable $e) {
            log_message('critical', 'Agente de ventas (_reload): ' . $e->getMessage());

            return $off;
        }
    }

    /**
     * The open order of this session, as the panel shows it (contract §5), or null.
     */
    private function _sales_agent_state(Sales_agent_gate $gate, array $data): ?array
    {
        // lane A: Sales_agent_orders is built in parallel (carril A). Until it is merged there is no
        // order to show; once it is, this branch is the only one taken.
        if (!class_exists(\App\Libraries\Sales_agent_orders::class)) {
            return null;
        }

        $orders = new \App\Libraries\Sales_agent_orders();
        $order = $orders->current($gate->session_token_hash());

        if ($order === null) {
            return null;
        }

        [$discount, $discount_type] = $this->_effective_discount();

        return $orders->state((int) $order['sales_agent_order_id'], [
            'item_location'   => (int) $data['stock_location'],
            'cart'            => $data['cart'],
            'customer_id'     => $this->sale_lib->get_customer(),
            'discount'        => (string) $discount,
            'discount_type'   => (int) $discount_type,
            'dinner_table_id' => $data['selected_table'],
        ]);
    }

    /**
     * @param array $data
     * @return void
     */
    private function _reload(array $data = []): ResponseInterface|string    // TODO: Hungarian notation
    {
        $sale_id = $this->session->get('sale_id');    // TODO: This variable is never used

        if ($sale_id == '') {
            $sale_id = NEW_ENTRY;
            $this->session->set('sale_id', NEW_ENTRY);
        }

        // Before the cart is read below: an order ticket's new dishes have to be IN the cart this
        // screen shows. See _sync_order_ticket().
        $this->_sync_order_ticket($data);

        // Same reason: a presale delivery is put back exactly as agreed before anything is read.
        $this->_sync_presale_delivery($data);

        $cash_rounding = $this->sale_lib->reset_cash_rounding();

        // cash_rounding indicates only that the site is configured for cash rounding
        $data['cash_rounding'] = $cash_rounding;

        $data['cart'] = $this->sale_lib->get_cart();
        $customer_info = $this->_load_customer_data($this->sale_lib->get_customer(), $data, true);

        // Said from the moment the till opens, not only when the cashier tries to charge (postComplete()
        // refuses it then). A name of its own: the renderer keeps view data for the whole request.
        $data['register_without_shift'] = model(Cashup::class)->get_open_cashup_id() === null;

        $data['modes'] = $this->sale_lib->get_register_mode_options();

        // A delivery is completed as a sale, nothing else (postChangeMode() enforces it).
        if ($data['presale_delivery'] !== null) {
            $data['modes'] = array_intersect_key($data['modes'], ['sale' => true]);
        }
        $data['mode'] = $this->sale_lib->get_mode();
        $data['selected_table'] = $this->sale_lib->get_dinner_table();
        $data['empty_tables'] = $this->sale_lib->get_empty_tables($data['selected_table']);
        $data['stock_locations'] = $this->stock_location->get_allowed_locations('sales');
        $data['stock_location'] = $this->sale_lib->get_sale_location();
        $data['tax_exclusive_subtotal'] = $this->sale_lib->get_subtotal(true, true);
        $tax_details = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code.
        $data['taxes'] = $tax_details[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->get_payments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);

        $data['item_count'] = $totals['item_count'];
        $data['total_units'] = $totals['total_units'];
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];

        // cash_mode indicates whether this sale is going to be processed using cash_rounding
        $cash_mode = $this->session->get('cash_mode');
        $data['cash_mode'] = $cash_mode;
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];    // TODO: Duplicated code.
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        if ($data['cash_mode'] && ($data['selected_payment_type'] == lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $data['comment'] = $this->sale_lib->get_comment();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();

        if ($customer_info && $this->config['customer_reward_enable']) {
            $data['payment_options'] = $this->sale->get_payment_options(true, true);
        } else {
            $data['payment_options'] = $this->sale->get_payment_options();
        }

        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['change_price'] = $this->employee->has_grant('sales_change_price', $this->employee->get_logged_in_employee_info()->person_id);

        // EL SERVIDOR DECIDE EL ESTADO DE CADA CASILLA DE PRECIO; el navegador solo lo pinta y
        // pregunta. Los precios del catálogo se releen frescos en cada recarga: así el candado
        // refleja lo que otra caja acaba de fijar, y no hace falta meter una clave nueva en el
        // carrito de sesión --que los carritos abiertos no tendrían--.
        $data['reprice_lines'] = [];

        $carrito = $data['cart'] ?? [];

        if ($carrito !== []) {
            $ids = [];

            foreach ($carrito as $linea) {
                $item_id = (int) ($linea['item_id'] ?? 0);

                if ($item_id > 0) {
                    $ids[$item_id] = true;
                }
            }

            $catalog_prices  = $this->item->get_unit_prices(array_keys($ids));
            $puede_repreciar = $data['items_module_allowed'] && $data['change_price'];

            foreach ($carrito as $key => $linea) {
                $data['reprice_lines'][$key] = [
                    'mode'          => $this->_reprice_state($linea, $catalog_prices, $puede_repreciar),
                    'catalog_price' => $catalog_prices[(int) ($linea['item_id'] ?? 0)] ?? null,
                ];
            }
        }

        $temp_invoice_number = $this->sale_lib->get_invoice_number();
        $invoice_format = $this->config['sales_invoice_format'];

        if ($temp_invoice_number == null || $temp_invoice_number == '') {
            $temp_invoice_number = $this->token_lib->render($invoice_format, [], false);
        }

        $data['invoice_number'] = $temp_invoice_number;

        // Como ARRANCA la casilla, y desde aqui la casilla y la sesion dicen lo mismo: lo que la
        // cajera marque lo sobreescribe y completar lo lee. Sembrarla en cada dibujo es lo que deja
        // afuera un «si» sobrante de otra venta -- el defecto que se arreglo el 2026-09-18.
        $data['print_after_sale'] = $this->sale_lib->is_print_after_sale();
        $this->sale_lib->set_print_after_sale($data['print_after_sale']);
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();

        $data['pos_mode'] = $data['mode'] == 'sale' || $data['mode'] == 'return';

        $data['quote_number'] = $this->sale_lib->get_quote_number();
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();
        $data['keyboardShortcuts'] = $this->sale_lib->getKeyShortcuts();

        // TODO: the if/else set below should be converted to a switch
        if ($this->sale_lib->get_mode() == 'sale_invoice') {    // TODO: Duplicated code.
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $data['open_tabs'] = $this->sale->get_all_opened();

        // Non-empty only while an item priced by the kilo is waiting for its
        // weight. It is what makes the weight field appear -- and the reason a
        // shop with no kilo-priced items never sees one.
        $data['weight_entry'] = $this->sale_lib->get_weight_entry();

        // Last, from what the screen is about to show. Never throws: see _sales_agent_view_data().
        $data['sales_agent'] = $this->_sales_agent_view_data($data);

        return view("sales/register", $data);
    }

    /**
     * Load the sales receipt for a sale. Used in app/Views/sales/form.php
     *
     * @param int $sale_id
     * @return string
     * @noinspection PhpUnused
     */
    public function getReceipt(int $sale_id): string
    {
        $data = $this->_load_sale_data($sale_id);
        $this->sale_lib->clear_all();

        return view('sales/receipt', $data);
    }

    /**
     * Loads the sales invoice for a sale. Used in app/Views/sales/form.php
     *
     * @param int $sale_id
     * @return string
     * @noinspection PhpUnused
     */
    public function getInvoice(int $sale_id): string
    {
        $data = $this->_load_sale_data($sale_id);
        $this->sale_lib->clear_all();

        return view('sales/' . $data['invoice_view'], $data);
    }

    /**
     * A saved quote's document again: the same page the register showed when it was made, with its
     * print and send buttons. Before this there was no way back to it once the cashier left that page.
     * Opened from the Suspended list.
     *
     * Only a quote: any other id answers with a message, not with somebody's receipt drawn as a quote.
     */
    public function getQuote(int $sale_id): string
    {
        if (! $this->is_saved_quote($sale_id)) {
            return view('sales/quote_not_found');
        }

        $data = $this->_load_sale_data($sale_id);
        $this->sale_lib->clear_all();
        $data['reprint'] = true;

        return view('sales/quote', $data);
    }

    /**
     * The quote as a PDF file to download -- the same document that is emailed (quote_email.php),
     * for a business that sends it by WhatsApp or has no mail server configured.
     */
    public function getQuotePdf(int $sale_id): ResponseInterface|string
    {
        if (! $this->is_saved_quote($sale_id)) {
            return view('sales/quote_not_found');
        }

        $data = $this->_load_sale_data($sale_id);
        $this->sale_lib->clear_all();

        $data['mimetype'] = $this->email_lib->getLogoMimeType();
        $data['img_tag']  = $this->email_lib->buildLogoImgTag();

        helper('dompdf');
        $pdf = create_pdf(view('sales/quote_email', $data));

        $name = lang('Sales.quote_document') . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $data['quote_number']) . '.pdf';

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->setBody($pdf);
    }

    private function is_saved_quote(int $sale_id): bool
    {
        $row = $this->sale->get_info($sale_id)->getRowArray();

        return is_array($row) && (int) $row['sale_type'] === SALE_TYPE_QUOTE;
    }

    /**
     * "Válida hasta": the quote's date plus quote_validity_days, or null when the business set 0.
     * Read with a default: a settings cache from before the migration has no key.
     */
    private function quote_valid_until(int $quoted_at): ?string
    {
        $days = (int) ($this->config['quote_validity_days'] ?? 15);

        return $days > 0 ? to_date(strtotime('+' . $days . ' days', $quoted_at)) : null;
    }

    /**
     * Edits an existing sale or work order. Used in app/Views/sales/form.php
     *
     * @param int $sale_id
     * @return string
     * @throws ReflectionException
     */
    public function getEdit(int $sale_id): string
    {
        $data = [];

        $sale_info = $this->sale->get_info($sale_id)->getRowArray();
        $data['selected_customer_id'] = $sale_info['customer_id'];
        $data['selected_customer_name'] = $sale_info['customer_name'];
        $employee_info = $this->employee->get_info($sale_info['employee_id']);
        $data['selected_employee_id'] = $sale_info['employee_id'];
        $data['selected_employee_name'] = $employee_info->first_name . ' ' . $employee_info->last_name;
        $data['sale_info'] = $sale_info;
        $balance_due = round($sale_info['amount_due'] - $sale_info['amount_tendered'] + $sale_info['cash_refund'], totals_decimals(), PHP_ROUND_HALF_UP);

        if (!$this->sale_lib->reset_cash_rounding() && $balance_due < 0) {
            $balance_due = 0;
        }

        $data['payments'] = [];

        foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->$property = $value;
            }
            $data['payments'][] = $payment;
        }

        $data['payment_type_new'] = PAYMENT_TYPE_UNASSIGNED;
        $data['payment_amount_new'] = $balance_due;

        $data['balance_due'] = $balance_due != 0;

        // Don't allow gift card to be a payment option in a sale transaction edit because it's a complex change
        $payment_options = $this->sale->get_payment_options(false);

        if ($this->sale_lib->reset_cash_rounding()) {
            $payment_options[lang('Sales.cash_adjustment')] = lang('Sales.cash_adjustment');
        }

        $data['payment_options'] = $payment_options;

        // Set up a slightly modified list of payment types for new payment entry
        $payment_options["--"] = lang('Common.none_selected_text');

        $data['new_payment_options'] = $payment_options;

        return view('sales/form', $data);
    }

    /**
     * @param int $sale_id
     * @return ResponseInterface
     * @throws ReflectionException
     */
    public function postDelete(int $sale_id = NEW_ENTRY, bool $update_inventory = true): ResponseInterface
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant = $this->employee->has_grant('sales_delete', $employee_id);

        if (!$has_grant) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            // Cancelling the sale that delivered a presale would hand the stock back and leave the
            // presale delivered and paid. All or nothing, like the grid shows it. Goods coming back
            // go through the register's Return mode (docs/Tecnico/venta-anticipada.md 8.4).
            $presale_block = $this->_presale_delivery_block((array)$sale_ids);

            if ($presale_block !== null) {
                return $this->response->setJSON(['success' => false, 'message' => $presale_block]);
            }

            if ($this->sale->delete_list($sale_ids, $employee_id, $update_inventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_deleted') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_deleted')]);
            }
        }
    }

    /**
     * @param int $sale_id
     * @param bool $update_inventory
     * @return ResponseInterface
     */
    public function restore(int $sale_id = NEW_ENTRY, bool $update_inventory = true): ResponseInterface
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant = $this->employee->has_grant('sales_delete', $employee_id);

        if (!$has_grant) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            // Restoring puts a sale back as SUSPENDED, and completing a suspended sale rewrites its
            // payments into the shift open at that moment: the 'presale' payment would land again
            // in a shift that never took that money. Same guard as postDelete().
            $presale_block = $this->_presale_delivery_block((array)$sale_ids);

            if ($presale_block !== null) {
                return $this->response->setJSON(['success' => false, 'message' => $presale_block]);
            }

            if ($this->sale->restore_list($sale_ids, $employee_id, $update_inventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_restored') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_restored')]);
            }
        }
    }

    /**
     * The refusal for a selection that holds a sale which delivered a presale, or null when none
     * does. Only asked when the presale tables exist; without them no sale can have delivered one.
     */
    private function _presale_delivery_block(array $sale_ids): ?string
    {
        if ($sale_ids === [] || !db_connect()->tableExists('presales')) {
            return null;
        }

        $presale = model(\App\Models\Presale::class);

        foreach ($sale_ids as $id) {
            $delivered = $presale->get_by_sale((int)$id);

            if ($delivered !== null) {
                return lang('Sales.presale_sale_cannot_delete', [
                    'POS ' . (int)$id,
                    esc($presale->number((int)$delivered['presale_id']))
                ]);
            }
        }

        return null;
    }

    /**
     * This saves the sale from the update sale view (sales/form).
     * It only updates the sales table and payments.
     * @param int $sale_id
     * @return ResponseInterface
     * @throws ReflectionException
     */
    public function postSave(int $sale_id = NEW_ENTRY): ResponseInterface
    {
        $newdate = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $inventory = model(Inventory::class);
        $date_formatter = parse_typed_datetime($newdate);

        // Before, ->format() on a false from date_create_from_format() was a 500.
        if ($date_formatter === false) {
            return $this->response->setJSON(['success' => false, 'message' => typed_date_error($newdate), 'id' => $sale_id]);
        }

        $sale_time = $date_formatter->format('Y-m-d H:i:s');

        $sale_data = [
            'sale_time'      => $sale_time,
            'customer_id'    => $this->request->getPost('customer_id') != '' ? $this->request->getPost('customer_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'employee_id'    => $this->request->getPost('employee_id') != '' ? $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment'        => $this->request->getPost('comment'),
            'invoice_number' => $this->request->getPost('invoice_number') != '' ? $this->request->getPost('invoice_number') : null
        ];

        // A sale that delivered a presale is paid with code 'presale' for what the customer paid in
        // instalments, money each instalment's shift already counted. Turning that row into cash
        // would count it twice, and turning any other row into 'presale' would take real money out
        // of a shift's income. The stored rows decide, not the form: a 'presale' row is written back
        // exactly as it is, and a payment id that is not this sale's is refused, because
        // Sale::update() writes by payment id alone. See docs/Tecnico/venta-anticipada.md 8.3.
        $stored_payments = [];

        foreach ($this->sale->get_sale_payments($sale_id)->getResultArray() as $stored_payment) {
            $stored_payments[(int)$stored_payment['payment_id']] = $stored_payment;
        }

        // In order to maintain tradition the only element that can change on prior payments is the payment type
        $amount_tendered = 0;
        $number_of_payments = $this->request->getPost('number_of_payments', FILTER_SANITIZE_NUMBER_INT);
        for ($i = 0; $i < $number_of_payments; ++$i) {
            $payment_id = $this->request->getPost("payment_id_$i", FILTER_SANITIZE_NUMBER_INT);
            // Read without FILTER_SANITIZE_FULL_SPECIAL_CHARS on purpose. PHP documents that filter as
        // htmlspecialchars() with ENT_QUOTES, but it calls php_escape_html_entities_ex() with all=1,
        // so accented labels came back as HTML entities: "Tarjeta de débito" was stored as
        // "Tarjeta de d&eacute;bito" and stopped matching the grid filters. Escaping belongs to the
        // output, which now handles it. See docs/Tecnico/errores-produccion-upstream.md section 5.
        $payment_type = $this->request->getPost("payment_type_$i");
            $payment_amount = parse_decimals($this->request->getPost("payment_amount_$i"));
            $refund_type = $this->request->getPost("refund_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $cash_refund = parse_decimals($this->request->getPost("refund_amount_$i"));

            $stored_payment = $stored_payments[(int)$payment_id] ?? null;

            if ($stored_payment === null) {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $sale_id]);
            }

            // A row kept as stored is counted below but not written back. Sale::update() works the
            // code out again from the label in the editor's language, so even an unchanged 'presale'
            // row would lose its code for an employee working in another language, and it deletes
            // every row whose amount is zero -- which is the change handed back on a sale paid by
            // card or by presale, the cash row with no tender and only a refund. Deleting it would
            // put that change back into the shift's expected cash.
            $keep_stored = false;

            if ($stored_payment['payment_type_code'] === 'presale') {
                if ($payment_type !== $stored_payment['payment_type'] && payment_type_code_from_label($payment_type) !== 'presale') {
                    return $this->response->setJSON(['success' => false, 'message' => lang('Sales.presale_payment_locked'), 'id' => $sale_id]);
                }

                $keep_stored = true;
            } elseif (
                payment_type_code_from_label($payment_type) === 'presale'
                || ($cash_refund > 0 && payment_type_code_from_label($refund_type) === 'presale')
            ) {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.presale_payment_not_allowed'), 'id' => $sale_id]);
            } elseif (bccomp((string)$stored_payment['payment_amount'], '0', 2) === 0 && bccomp((string)$stored_payment['cash_refund'], '0', 2) !== 0) {
                // A change-only row: no tender, only the change handed back. Read from the stored
                // row, not the form. The one thing the form can change is how that change was given
                // (the refund type); see docs/Tecnico/venta-anticipada.md 8.3.
                $payment_amount = (float)$stored_payment['payment_amount'];
                $cash_refund = (float)$stored_payment['cash_refund'];

                if (empty(strstr($refund_type, lang('Sales.cash'))) && $cash_refund > 0) {
                    // Given by another means: becomes a non-cash refund below, a negative row of
                    // that type, as it always did. Its amount is not zero, so Sale::update() writes
                    // it instead of deleting it, and the change leaves the shift's expected cash.
                } elseif ($payment_type !== $stored_payment['payment_type']
                    && (payment_type_code_from_label($payment_type) ?? '') !== (string)$stored_payment['payment_type_code']) {
                    // Retyping a row with no tender while the change stays cash means nothing, and
                    // Sale::update() would delete the row. Said, not swallowed.
                    return $this->response->setJSON(['success' => false, 'message' => lang('Sales.change_only_payment_type_locked'), 'id' => $sale_id]);
                } else {
                    $keep_stored = true;
                }
            }

            if ($keep_stored) {
                if (!$stored_payment['cash_adjustment']) {
                    $amount_tendered += $stored_payment['payment_amount'] - $stored_payment['cash_refund'];
                }

                continue;
            }

            $cash_adjustment = $payment_type == lang('Sales.cash_adjustment') ? CASH_ADJUSTMENT_TRUE : CASH_ADJUSTMENT_FALSE;

            if (!$cash_adjustment) {
                $amount_tendered += $payment_amount - $cash_refund;
            }

            // Non-cash positive refund amounts
            if (empty(strstr($refund_type, lang('Sales.cash'))) && $cash_refund > 0) {    // TODO: This if and the one below can be combined.
                // Change it to be a new negative payment (a "non-cash refund")
                $payment_type = $refund_type;
                $payment_amount = $payment_amount - $cash_refund;
                $cash_refund = 0.00;
            }

            $sale_data['payments'][] = [
                'payment_id'      => $payment_id,
                'payment_type'    => $payment_type,
                'payment_amount'  => $payment_amount,
                'cash_refund'     => $cash_refund,
                'cash_adjustment' => $cash_adjustment,
                'employee_id'     => $employee_id
            ];
        }

        $payment_id = NEW_ENTRY;
        $payment_amount_new = $this->request->getPost('payment_amount_new');
        // Read without FILTER_SANITIZE_FULL_SPECIAL_CHARS on purpose. PHP documents that filter as
        // htmlspecialchars() with ENT_QUOTES, but it calls php_escape_html_entities_ex() with all=1,
        // so accented labels came back as HTML entities: "Tarjeta de débito" was stored as
        // "Tarjeta de d&eacute;bito" and stopped matching the grid filters. Escaping belongs to the
        // output, which now handles it. See docs/Tecnico/errores-produccion-upstream.md section 5.
        $payment_type = $this->request->getPost('payment_type_new');

        if ($payment_type != PAYMENT_TYPE_UNASSIGNED && !empty($payment_amount_new) && payment_type_code_from_label($payment_type) === 'presale') {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.presale_payment_not_allowed'), 'id' => $sale_id]);
        }

        if ($payment_type != PAYMENT_TYPE_UNASSIGNED && !empty($payment_amount_new)) {
            $payment_amount = parse_decimals($payment_amount_new);
            $cash_refund = 0;
            if ($payment_type == lang('Sales.cash_adjustment')) {
                $cash_adjustment = CASH_ADJUSTMENT_TRUE;
            } else {
                $cash_adjustment = CASH_ADJUSTMENT_FALSE;
                $amount_tendered += $payment_amount;
                $sale_info = $this->sale->get_info($sale_id)->getRowArray();

                if ($amount_tendered > $sale_info['amount_due']) {
                    $cash_refund = $amount_tendered - $sale_info['amount_due'];
                }
            }

            $sale_data['payments'][] = [
                'payment_id'      => $payment_id,
                'payment_type'    => $payment_type,
                'payment_amount'  => $payment_amount,
                'cash_refund'     => $cash_refund,
                'cash_adjustment' => $cash_adjustment,
                'employee_id'     => $employee_id
            ];
        }

        $inventory->update('POS ' . $sale_id, ['trans_date' => $sale_time]);    // TODO: Reflection Exception
        if ($this->sale->update($sale_id, $sale_data)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Sales.successfully_updated'), 'id' => $sale_id]);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $sale_id]);
        }
    }

    /**
     * This is used to cancel a suspended pos sale, quote.
     * Completed sales (POS Sales or Invoiced Sales) can not be removed from the system
     * Work orders can be canceled but are not physically removed from the sales history.
     * Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postCancel(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $sale_id = $this->sale_lib->get_sale_id();
        if ($sale_id != NEW_ENTRY && $sale_id != '') {
            $sale_type = $this->sale_lib->get_sale_type();

            // Cancelling an order ticket's tab from the till cancels the ticket too; otherwise the
            // waiter's phone would keep showing an order that no longer exists. Never throws.
            $this->order_tickets->cancel_from_register((int) $sale_id, (int) $this->employee->get_logged_in_employee_info()->person_id);

            if ($this->config['dinner_table_enable']) {
                $dinner_table = $this->sale_lib->get_dinner_table();
                // Delete rather than release: each table is a disposable
                // per-visit tab, not a permanent fixture -- see postComplete()
                // and docs/Tecnico/ventas-en-paralelo-pestanas.md section 12.
                if ($dinner_table !== null && $dinner_table > 2) {
                    $this->dinner_table->delete($dinner_table);
                }
            }

            if ($sale_type == SALE_TYPE_WORK_ORDER) {
                $this->sale->update_sale_status($sale_id, CANCELED);
            } else {
                $this->sale->delete($sale_id);
                $this->session->set('sale_id', NEW_ENTRY);
            }
        } else {
            $this->sale_lib->remove_temp_items();
        }

        $this->sale_lib->clear_all();
        return $this->_reload();
    }

    /**
     * Discards the suspended sale. Used in app/Views/sales/quote.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getDiscardSuspendedSale(): ResponseInterface|string
    {
        $suspended_id = $this->sale_lib->get_suspended_id();
        $this->sale_lib->clear_all();
        $this->sale->delete_suspended_sale($suspended_id);
        return $this->_reload();
    }

    /**
     * Suspend the current sale.
     * If the current sale is already suspended then update the existing suspended sale otherwise create
     * it as a new suspended sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSuspend(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_on_presale_delivery()) !== null) {
            return $refused;
        }

        $sale_id = $this->sale_lib->get_sale_id();
        $dinner_table = $this->sale_lib->get_dinner_table();
        $cart = $this->sale_lib->get_cart();
        $payments = $this->sale_lib->get_payments();
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number = $this->sale_lib->get_quote_number();
        $sale_type = $this->sale_lib->get_sale_type();

        if ($sale_type == '') {
            $sale_type = SALE_TYPE_POS;
        }

        $comment = $this->sale_lib->get_comment();
        $sale_status = SUSPENDED;

        $data = [];
        $sales_taxes = [[], []];

        if ($this->sale->save_value($sale_id, $sale_status, $cart, $customer_id, $employee_id, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes) == '-1') {
            $data['error'] = lang('Sales.unsuccessfully_suspended_sale');
        } else {
            $data['success'] = lang('Sales.successfully_suspended_sale');
        }

        $this->sale_lib->clear_all();

        return $this->_reload($data);
    }

    /**
     * List suspended sales
     * @return string
     */
    public function getSuspended(): string
    {
        $data = [];
        $customer_id = $this->sale_lib->get_customer();
        $data['suspended_sales'] = $this->sale->get_all_suspended($customer_id);
        return view('sales/suspended', $data);
    }

    /**
     * Unsuspended sales are now left in the tables and are only removed
     * when they are intentionally cancelled. Used in app/Views/sales/suspended.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postUnsuspend(): ResponseInterface|string
    {
        if (($refused = $this->_refuse_while_presale_delivery()) !== null) {
            return $refused;
        }

        $sale_id = $this->request->getPost('suspended_sale_id', FILTER_SANITIZE_NUMBER_INT);
        $this->sale_lib->clear_all();

        if ($sale_id > 0) {
            $this->sale_lib->copy_entire_sale($sale_id);
        }

        // Set current register mode to reflect that of unsuspended order type
        $this->change_register_mode($this->sale_lib->get_sale_type());

        return $this->_reload();
    }

    /**
     * Show Keyboard shortcut modal. Used in app/Views/sales/register.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getSalesKeyboardHelp(): string
    {
        return view('sales/help', [
            'keyboardShortcuts' => $this->sale_lib->getKeyShortcuts()
        ]);
    }

    /**
     * Check the validity of an invoice number. Used in app/Views/sales/form.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postCheckInvoiceNumber(): ResponseInterface
    {
        $sale_id = $this->request->getPost('sale_id', FILTER_SANITIZE_NUMBER_INT);
        $invoice_number = $this->request->getPost('invoice_number');
        $exists = !empty($invoice_number) && $this->sale->check_invoice_number_exists($invoice_number, $sale_id);
        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * @param array $cart
     * @return array
     */
    public function get_filtered(array $cart): array
    {
        $filtered_cart = [];
        foreach ($cart as $id => $item) {
            if ($item['print_option'] == PRINT_ALL) // Always include
            {
                $filtered_cart[$id] = $item;
            } elseif ($item['print_option'] == PRINT_PRICED && $item['price'] != 0)  // Include only if the price is not zero
            {
                $filtered_cart[$id] = $item;
            }
            // print_option 2 is never included
        }

        return $filtered_cart;
    }

    /**
     * Update the item number in the register. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemNumber(): ResponseInterface
    {
        if ($this->presale_register->presale_for($this->sale_lib) !== null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Presale_register.locked')]);
        }

        $item_id = $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $item_number = $this->request->getPost('item_number');
        $this->item->update_item_number($item_id, $item_number);
        $cart = $this->sale_lib->get_cart();
        $x = $this->search_cart_for_item_id($item_id, $cart);
        if ($x !== null) {
            $cart[$x]['item_number'] = $item_number;
        }
        $this->sale_lib->set_cart($cart);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Change a given item name. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemName(): ResponseInterface
    {
        if ($this->presale_register->presale_for($this->sale_lib) !== null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Presale_register.locked')]);
        }

        $item_id = $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $name = $this->request->getPost('item_name');

        $this->item->update_item_name($item_id, $name);

        $cart = $this->sale_lib->get_cart();
        $x = $this->search_cart_for_item_id($item_id, $cart);

        if ($x !== null) {
            $cart[$x]['name'] = $name;
        }

        $this->sale_lib->set_cart($cart);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Update the given item description.  Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemDescription(): ResponseInterface
    {
        if ($this->presale_register->presale_for($this->sale_lib) !== null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Presale_register.locked')]);
        }

        $item_id = $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $description = $this->request->getPost('item_description');

        $this->item->update_item_description($item_id, $description);

        $cart = $this->sale_lib->get_cart();
        $x = $this->search_cart_for_item_id($item_id, $cart);

        if ($x !== null) {
            $cart[$x]['description'] = $description;
        }

        $this->sale_lib->set_cart($cart);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * @param int $search_item_id
     * @param array $shopping_cart
     * @return int|string|null
     */
    public function search_cart_for_item_id(int $search_item_id, array $shopping_cart): int|string|null
    {
        foreach ($shopping_cart as $key => $val) {
            if ($val['item_id'] === $search_item_id) {
                return $key;
            }
        }

        return null;
    }
}
