<?php

namespace Tests\Views;

use App\Libraries\Order_ticket_request_guard;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The sales agent's panel on the register (app/Views/sales/agent_panel.php), rendered on its own with
 * the `$sales_agent` array of docs/Tecnico/agente-de-ventas-contratos.md section 6.
 *
 * The register itself is not rendered: it pulls in partial/header, the employee model and the menu, so
 * it needs a database and a logged-in session. What the register owes the panel -- one guarded include,
 * in the right place -- is read from its source, as RegisterWeightFieldTest does.
 *
 * @internal
 */
final class SalesAgentPanelViewTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['form', 'url']);
    }

    private function sales_agent(array $overrides = []): array
    {
        return array_merge([
            'status'      => 'ready',
            'usable'      => true,
            'voice'       => true,
            'state'       => null,
            'apply_token' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
        ], $overrides);
    }

    private function order_state(string $name = 'Hamburguesa clásica', bool $can_apply = true): array
    {
        return [
            'order_id'        => 12,
            'status'          => 'open',
            'dinner_table_id' => 5,
            'matches_account' => true,
            'lines'           => [[
                'line_id'            => 7,
                'item_id'            => 123,
                'name'               => $name,
                'quantity'           => '2',
                'quantity_display'   => '2',
                'unit_price'         => '18000.00',
                'unit_price_display' => '$18.000',
                'by_weight'          => false,
                'unit'               => '',
                'stock_warning'      => '',
                'unusual_quantity'   => false,
                'price_changed'      => false,
                'heard'              => 'dos clásicas',
            ]],
            'questions'     => [],
            'total'         => '36000.00',
            'total_display' => '$36.000',
            'can_apply'     => $can_apply,
            'version'       => str_repeat('ab', 32),
        ];
    }

    private function render(array $sales_agent): string
    {
        // Without the debug toolbar's view markers, which wrap every view when it is on.
        return preg_replace('/<!-- DEBUG-VIEW (START|ENDED) [^>]*-->\n?/', '', view('sales/agent_panel', ['sales_agent' => $sales_agent]));
    }

    /**
     * The JSON the server hands the panel's script, decoded back.
     */
    private function embedded_state(string $html): mixed
    {
        $this->assertSame(1, preg_match('/var initial_state = (.*);\n/', $html, $match), 'The initial state must be embedded on one line.');

        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * With the switch off, no permission, no model or no tables, the register is the one it was
     * before the agent existed: not a disabled panel, nothing.
     */
    public function testNothingIsDrawnUnlessTheGateSaysReady(): void
    {
        foreach (['disabled', 'no_permission', 'no_ai', 'no_tables', ''] as $status) {
            $this->assertSame('', trim($this->render($this->sales_agent(['status' => $status]))), "Status '{$status}' must draw nothing.");
        }
    }

    /**
     * A return, a quote, a work order, an invoice or a presale delivery: the panel is there, off, with
     * the reason, and nothing in it can send, record or approve.
     */
    public function testWhenNotUsableItIsDrawnOffWithOneLineAndNoControls(): void
    {
        $html = $this->render($this->sales_agent(['usable' => false, 'state' => $this->order_state()]));

        $this->assertStringContainsString('id="sales_agent_panel"', $html);
        $this->assertStringContainsString('id="sales_agent_unusable"', $html);
        $this->assertStringNotContainsString('id="sales_agent_text"', $html);
        $this->assertStringNotContainsString('id="sales_agent_mic"', $html);
        $this->assertStringNotContainsString('id="sales_agent_approve"', $html);
        $this->assertStringNotContainsString('sales_agent_apply_form', $html);
        $this->assertStringNotContainsString('<script', $html, 'No script: F9 must do nothing where the agent does not work.');
    }

    public function testTheMicrophoneIsOnlyDrawnWhenThereIsVoice(): void
    {
        $without = $this->render($this->sales_agent(['voice' => false]));
        $this->assertStringContainsString('id="sales_agent_text"', $without, 'Typing works without voice.');
        $this->assertStringNotContainsString('id="sales_agent_mic"', $without);
        $this->assertStringNotContainsString('id="sales_agent_level"', $without);
        $this->assertStringContainsString('var has_voice = false;', $without);

        $with = $this->render($this->sales_agent(['voice' => true]));
        $this->assertStringContainsString('id="sales_agent_mic"', $with);
        $this->assertStringContainsString('id="sales_agent_level"', $with, 'The level meter shows the seller the microphone hears.');
        $this->assertStringContainsString('id="sales_agent_mic_unavailable"', $with, 'A refused microphone is explained, not silent.');
    }

    /**
     * Approve is drawn off and only the state's can_apply turns it on: with can_apply false (an open
     * question, no lines, another account) nothing enables it.
     */
    public function testApproveStartsOffAndOnlyCanApplyTurnsItOn(): void
    {
        $html = $this->render($this->sales_agent(['state' => $this->order_state(can_apply: false)]));

        $this->assertMatchesRegularExpression('/<button[^>]*id="sales_agent_approve"[^>]*\sdisabled[\s>]/', $html);
        $this->assertFalse($this->embedded_state($html)['can_apply']);
        $this->assertStringContainsString('!(state && state.can_apply === true)', $html);
    }

    /**
     * Product names are typed by the business and "heard" repeats the seller's words. Neither can close
     * the script tag or break the string it sits in, and both arrive intact once parsed.
     */
    public function testBusinessTextIsEscapedInTheEmbeddedStateAndArrivesIntact(): void
    {
        $name                       = '</script><script>alert("x")</script> Pan de O\'Brien & "Co"';
        $state                      = $this->order_state($name);
        $state['lines'][0]['heard'] = '<img src=x onerror=alert(1)>';

        $html = $this->render($this->sales_agent(['state' => $state]));

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString("O'Brien", $html, 'The apostrophe is hex-escaped too.');
        $this->assertSame(1, substr_count($html, '</script>'), 'Only the panel\'s own script tag closes.');

        $decoded = $this->embedded_state($html);
        $this->assertSame($name, $decoded['lines'][0]['name']);
        $this->assertSame('<img src=x onerror=alert(1)>', $decoded['lines'][0]['heard']);
    }

    /**
     * Text that json_encode() cannot encode must not leave `var initial_state = ;`, which would stop
     * the whole panel. The register's own script is separate and unaffected either way.
     */
    public function testAnUnencodableNameStillLeavesValidScript(): void
    {
        $html = $this->render($this->sales_agent(['state' => $this->order_state("Caf\xE9")]));

        $this->assertIsArray($this->embedded_state($html));
    }

    /**
     * Nothing in the browser builds markup from data: everything goes in as text.
     */
    public function testTheScriptNeverInsertsDataAsHtml(): void
    {
        $html = $this->render($this->sales_agent(['state' => $this->order_state()]));

        $this->assertStringNotContainsString('.html(', $html);
        $this->assertStringNotContainsString('innerHTML', $html);
    }

    /**
     * Approving is a classic POST to sales/agentApply with the order, how it was approved, and the
     * single-use token under the name Order_ticket_request_guard claims.
     */
    public function testTheApplyFormPostsToAgentApplyWithTheSingleUseToken(): void
    {
        $html = $this->render($this->sales_agent(['state' => $this->order_state()]));

        $this->assertSame('request_token', Order_ticket_request_guard::FIELD);
        $this->assertSame(1, preg_match('/<form[^>]*id="sales_agent_apply_form"[^>]*>/', $html, $form));
        $this->assertStringContainsString('sales/agentApply"', $form[0]);
        $this->assertStringContainsString('method="post"', $form[0]);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="request_token" value="a1b2c3d4e5f60718293a4b5c6d7e8f90">/', $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="order_id"[^>]*value="12">/', $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="approved_via"[^>]*value="button">/', $html);
    }

    /**
     * The approval carries the version of the order as drawn, and the script rewrites it with every
     * state it draws and again on approving: the server loads only what the seller saw.
     */
    public function testTheApplyFormCarriesTheVersionOfTheOrderAsDrawn(): void
    {
        $html = $this->render($this->sales_agent(['state' => $this->order_state()]));

        $this->assertMatchesRegularExpression('/<input type="hidden" name="order_version"[^>]*value="' . str_repeat('ab', 32) . '">/', $html);
        $this->assertSame(2, substr_count($html, "$('#sales_agent_apply_order_version').val("), 'Set when a state is drawn and when approving.');

        $empty = $this->render($this->sales_agent());
        $this->assertMatchesRegularExpression('/<input type="hidden" name="order_version"[^>]*value="">/', $empty);
    }

    /**
     * register.php binds some handlers by field NAME across the whole page -- a change on any
     * [name="quantity"] submits the nearest cart form, for one. A panel field with one of those names
     * would post the cart behind the seller's back.
     */
    public function testNoFieldUsesANameTheRegisterBindsAcrossThePage(): void
    {
        $html = $this->render($this->sales_agent(['state' => $this->order_state()]));

        foreach (['price', 'quantity', 'discount', 'description', 'serialnumber', 'discounted_total', 'item_number', 'name', 'item_description', 'item', 'weight'] as $name) {
            $this->assertStringNotContainsString('name="' . $name . '"', $html, "A panel field must not be named '{$name}'.");
        }
    }

    /**
     * The voice rules of docs/Tecnico/agente-de-ventas.md 6.1 and 6.3, which a tidy-up would quietly
     * undo: a held F9 must not start a recording per auto-repeat, ESC inside the panel must not cancel
     * the sale, the microphone is released after every recording, and Enter only sends text from the
     * agent's own field.
     */
    public function testTheVoiceAndKeyboardRulesAreInPlace(): void
    {
        $html = $this->render($this->sales_agent());

        $this->assertStringContainsString('event.repeat', $html);
        $this->assertStringContainsString("event.key === 'F9'", $html);
        $this->assertStringContainsString('event.which === 27', $html);
        $this->assertStringContainsString('track.stop()', $html);
        $this->assertStringContainsString('echoCancellation: true, noiseSuppression: true, autoGainControl: true', $html);
        $this->assertStringContainsString("'audio/webm;codecs=opus'", $html);
        $this->assertStringContainsString('var MIN_MS = 400;', $html);
        $this->assertStringContainsString('var MAX_MS = 30000;', $html);
        $this->assertStringContainsString('csrf_form_base()', $html, 'The audio FormData carries the CSRF token by hand.');
        $this->assertStringNotContainsString('document.body.onkeyup =', $html, 'The panel must not replace the register\'s shortcuts.');
    }

    /**
     * Above the item search, outside the presale-delivery guard that hides it (so the panel can show
     * itself off during a delivery), and guarded so a register rendered without $sales_agent is
     * exactly the one it was.
     */
    public function testTheRegisterIncludesThePanelOnceInTheRightPlace(): void
    {
        $register = file_get_contents(APPPATH . 'Views/sales/register.php');
        $include  = "<?php if (!empty(\$sales_agent)) { echo view('sales/agent_panel', ['sales_agent' => \$sales_agent]); } ?>";

        $this->assertSame(1, substr_count($register, "view('sales/agent_panel'"));
        $this->assertStringContainsString($include, $register);

        $at     = strpos($register, $include);
        $guard  = strpos($register, '<?php if (!$is_presale_delivery) { ?>');
        $search = strpos($register, 'form_open("$controller_name/add"');

        $this->assertNotFalse($guard);
        $this->assertNotFalse($search);
        $this->assertLessThan($guard, $at, 'The panel goes before the presale-delivery guard, not inside it.');
        $this->assertLessThan($search, $guard);
    }
}
