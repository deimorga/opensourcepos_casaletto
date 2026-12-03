<?php
/**
 * The sales agent's panel on the register: the seller says or types an order, sees what was understood
 * and the proposed order, and approves it into the open account. Contract:
 * docs/Tecnico/agente-de-ventas-contratos.md sections 5 and 6; design: docs/Tecnico/agente-de-ventas.md
 * sections 6.1, 6.3, 7 and 8.
 *
 * @var array $sales_agent ['status' => string, 'usable' => bool, 'voice' => bool, 'state' => array|null, 'apply_token' => string]
 */

use App\Libraries\Order_ticket_request_guard;

// Not drawn at all unless the gate says ready: with the business switch off, no permission, no model
// or no tables, the register is exactly the one it was before the agent existed.
if (($sales_agent['status'] ?? '') === 'ready') {
    $agent_usable = ! empty($sales_agent['usable']);
    $agent_voice  = ! empty($sales_agent['voice']);
    $agent_state  = is_array($sales_agent['state'] ?? null) ? $sales_agent['state'] : null;

    // Everything that goes into the inline script. HEX_TAG/AMP/APOS/QUOT: a product name is written by
    // the business and "heard" echoes the seller's words, so neither can close the <script> tag or
    // break out of a string. A string json_encode() cannot encode must not leave a bare `var x = ;`
    // that kills the whole panel, hence the substitute flag and the 'null' fallback.
    $agent_json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
    $agent_json       = static function ($value) use ($agent_json_flags): string {
        $json = json_encode($value, $agent_json_flags);

        return $json === false ? 'null' : $json;
    };
    ?>
<div id="sales_agent_panel" class="panel panel-default" role="region" aria-labelledby="sales_agent_heading" data-usable="<?= $agent_usable ? '1' : '0' ?>">
    <div class="panel-heading">
        <span id="sales_agent_busy" class="pull-right hidden" role="status">
            <span class="glyphicon glyphicon-refresh sales-agent-spin" aria-hidden="true"></span>
            <?= esc(lang('Sales_agent.panel_busy')) ?>
        </span>
        <h2 class="panel-title" id="sales_agent_heading">
            <span class="glyphicon glyphicon-comment" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_title')) ?>
        </h2>
    </div>

    <?php if (! $agent_usable) { ?>
        <?php
        // Return, quote, work order, invoice or presale delivery: drawn, so the seller knows the agent
        // is still there, but with nothing that could send or approve anything.
        ?>
        <div class="panel-body text-muted" id="sales_agent_unusable">
            <span class="glyphicon glyphicon-ban-circle" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_unusable')) ?>
        </div>
    <?php } else { ?>
        <div class="panel-body">
            <label for="sales_agent_text" class="sr-only"><?= esc(lang('Sales_agent.panel_text_label')) ?></label>
            <div class="input-group input-group-sm">
                <input type="text" id="sales_agent_text" class="form-control" maxlength="500" autocomplete="off"
                    placeholder="<?= esc(lang('Sales_agent.panel_text_placeholder')) ?>">
                <span class="input-group-btn">
                    <button type="button" class="btn btn-primary" id="sales_agent_send">
                        <span class="glyphicon glyphicon-send" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_send')) ?>
                    </button>
                    <?php if ($agent_voice) { ?>
                        <button type="button" class="btn btn-default sales-agent-mic" id="sales_agent_mic" aria-pressed="false"
                            title="<?= esc(lang('Sales_agent.panel_mic_title')) ?>">
                            <span class="glyphicon glyphicon-record" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_mic')) ?>
                        </button>
                    <?php } ?>
                </span>
            </div>

            <?php if ($agent_voice) { ?>
                <div id="sales_agent_recording" class="sales-agent-recording hidden">
                    <span class="label label-danger">
                        <span class="glyphicon glyphicon-record" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_recording')) ?>
                    </span>
                    <div class="progress sales-agent-level">
                        <div class="progress-bar progress-bar-success" id="sales_agent_level" role="progressbar"
                            aria-label="<?= esc(lang('Sales_agent.panel_level')) ?>"
                            aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" style="width: 0%;"></div>
                    </div>
                </div>
                <p class="help-block hidden" id="sales_agent_mic_unavailable">
                    <span class="glyphicon glyphicon-info-sign" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_mic_unavailable')) ?>
                </p>
            <?php } ?>

            <div id="sales_agent_feedback" aria-live="polite">
                <p id="sales_agent_heard" class="sales-agent-heard hidden">
                    <strong><?= esc(lang('Sales_agent.panel_heard')) ?></strong>
                    <span id="sales_agent_heard_text"></span>
                </p>
                <div id="sales_agent_message" class="alert alert-info hidden"></div>
                <div id="sales_agent_error" class="alert alert-danger hidden" role="alert"></div>
            </div>

            <div id="sales_agent_order" class="hidden">
                <h3 class="sales-agent-order-title"><?= esc(lang('Sales_agent.panel_order_title')) ?></h3>

                <div id="sales_agent_other_account" class="alert alert-warning hidden" role="alert">
                    <span class="glyphicon glyphicon-warning-sign" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_other_account')) ?>
                    <span id="sales_agent_other_account_named" class="hidden"><?= esc(lang('Sales_agent.panel_other_account_name')) ?> <strong id="sales_agent_other_account_name"></strong></span>
                </div>

                <p id="sales_agent_no_lines" class="text-muted hidden"><?= esc(lang('Sales_agent.panel_no_lines')) ?></p>

                <table class="table table-striped table-condensed sales-agent-lines" id="sales_agent_lines">
                    <thead>
                        <tr>
                            <th class="sales-agent-col-remove"><span class="sr-only"><?= esc(lang('Sales_agent.panel_remove')) ?></span></th>
                            <th><?= esc(lang('Sales_agent.panel_item')) ?></th>
                            <th class="sales-agent-col-price"><?= esc(lang('Sales_agent.panel_price')) ?></th>
                            <th class="sales-agent-col-quantity"><?= esc(lang('Sales_agent.panel_quantity')) ?></th>
                        </tr>
                    </thead>
                    <tbody id="sales_agent_lines_body"></tbody>
                </table>

                <div id="sales_agent_questions"></div>

                <div class="sales-agent-footer clearfix">
                    <strong class="sales-agent-total">
                        <?= esc(lang('Sales_agent.panel_total')) ?> <span id="sales_agent_total"></span>
                    </strong>
                    <span class="pull-right">
                        <?php
                        // Enter never approves from anywhere else: the barcode scanner presses Enter after
                        // every read. On this button it does, as on any button.
        ?>
                        <button type="button" class="btn btn-sm btn-primary" id="sales_agent_approve" disabled>
                            <span class="glyphicon glyphicon-ok" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_approve')) ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-default" id="sales_agent_cancel">
                            <span class="glyphicon glyphicon-remove" aria-hidden="true">&nbsp;</span><?= esc(lang('Sales_agent.panel_cancel')) ?>
                        </button>
                    </span>
                </div>
            </div>

            <?php
            // Approving is a classic form like every other one on the register: the server answers with
            // the register's HTML (Sales::postAgentApply()). The single-use token stops an F5 after
            // approving from loading the order twice, because the register does not Post/Redirect/Get.
        ?>
            <?= form_open('sales/agentApply', ['id' => 'sales_agent_apply_form', 'class' => 'hidden']) ?>
                <input type="hidden" name="order_id" id="sales_agent_apply_order_id" value="<?= esc((string) ($agent_state['order_id'] ?? '')) ?>">
                <?php
                // The version of the order as drawn (Sales_agent_orders::version_of()); render_state()
                // rewrites it with every state it draws. The server loads the order only if it still
                // holds exactly this: a slow answer that added lines after the redraw is not loaded.
        ?>
                <input type="hidden" name="order_version" id="sales_agent_apply_order_version" value="<?= esc((string) ($agent_state['version'] ?? '')) ?>">
                <input type="hidden" name="approved_via" id="sales_agent_apply_via" value="button">
                <input type="hidden" name="<?= esc(Order_ticket_request_guard::FIELD) ?>" value="<?= esc((string) ($sales_agent['apply_token'] ?? '')) ?>">
            <?= form_close() ?>
        </div>
    <?php } ?>
</div>

<style type="text/css">
    #sales_agent_panel {
        margin-bottom: 5px;
    }

    #sales_agent_panel .panel-heading {
        padding: 6px 10px;
    }

    #sales_agent_panel .panel-body {
        padding: 0.7em;
    }

    #sales_agent_panel .panel-title {
        font-size: 14px;
    }

    #sales_agent_panel .sales-agent-order-title {
        font-size: 14px;
        font-weight: bold;
        margin: 10px 0 5px;
    }

    #sales_agent_panel .sales-agent-heard,
    #sales_agent_panel .alert {
        margin: 6px 0 0;
    }

    #sales_agent_panel .alert {
        padding: 6px 10px;
    }

    #sales_agent_panel .sales-agent-mic {
        touch-action: none;
        user-select: none;
        -webkit-user-select: none;
    }

    #sales_agent_panel .sales-agent-recording {
        margin-top: 6px;
    }

    #sales_agent_panel .sales-agent-level {
        display: inline-block;
        vertical-align: middle;
        width: 40%;
        height: 10px;
        margin: 0 0 0 8px;
    }

    #sales_agent_panel .sales-agent-lines {
        margin-bottom: 5px;
    }

    #sales_agent_panel .sales-agent-col-remove {
        width: 5%;
    }

    #sales_agent_panel .sales-agent-col-price {
        width: 15%;
    }

    #sales_agent_panel .sales-agent-col-quantity {
        width: 20%;
    }

    #sales_agent_panel .sales-agent-quantity {
        display: inline-block;
        width: 6em;
    }

    #sales_agent_panel .sales-agent-unit {
        margin-left: 4px;
    }

    #sales_agent_panel .sales-agent-question .btn {
        margin: 2px 4px 2px 0;
    }

    /* «Omitir» is a btn-link: the theme paints links green, unreadable on the question's blue. */
    #sales_agent_panel .sales-agent-question .btn-link {
        color: inherit;
        font-weight: bold;
        text-decoration: underline;
    }

    #sales_agent_panel .sales-agent-weight {
        display: inline-table;
        width: 12em;
        vertical-align: middle;
    }

    #sales_agent_panel .sales-agent-footer {
        margin-top: 6px;
        line-height: 30px;
    }

    .sales-agent-spin {
        animation: sales-agent-spin 1s linear infinite;
    }

    @keyframes sales-agent-spin {
        from { transform: rotate(0deg); }
        to { transform: rotate(360deg); }
    }
</style>

    <?php if ($agent_usable) { ?>
<script type="text/javascript">
    // The agent's panel. Everything that comes from the server is put on the page with .text() or text
    // nodes, never as HTML: product names are typed by the business and "heard" repeats the seller's
    // words. Money and quantities arrive already formatted (*_display); nothing here formats or adds.
    (function() {
        var urls = {
            message: <?= $agent_json(site_url('sales_agent/message')) ?>,
            answer: <?= $agent_json(site_url('sales_agent/answer')) ?>,
            edit: <?= $agent_json(site_url('sales_agent/edit')) ?>,
            cancel: <?= $agent_json(site_url('sales_agent/cancel')) ?>
        };
        var texts = <?= $agent_json([
            'heard_line'       => lang('Sales_agent.panel_heard_line'),
            'quantity_of'      => lang('Sales_agent.panel_quantity_of'),
            'remove_line'      => lang('Sales_agent.panel_remove_line'),
            'unusual_quantity' => lang('Sales_agent.panel_unusual_quantity'),
            'price_changed'    => lang('Sales_agent.panel_price_changed'),
            'choice'           => lang('Sales_agent.panel_choice'),
            'weight'           => lang('Sales_agent.panel_weight'),
            'weight_add'       => lang('Sales_agent.panel_weight_add'),
            'skip'             => lang('Sales_agent.panel_skip'),
            'not_found'        => lang('Sales_agent.panel_not_found'),
            'dismiss'          => lang('Sales_agent.panel_dismiss'),
            'too_short'        => lang('Sales_agent.panel_too_short'),
            'cannot_approve'   => lang('Sales_agent.panel_cannot_approve'),
            'session_lost'     => lang('Sales_agent.panel_session_lost'),
            'unavailable'      => lang('Sales_agent.panel_unavailable'),
        ]) ?>;
        var has_voice = <?= $agent_json($agent_voice) ?>;
        // The open order of this session, drawn by the server on every redraw of the register, so the
        // panel survives the register's full-page reloads without browser storage.
        var state = null;
        var initial_state = <?= $agent_json($agent_state) ?>;

        // Push-to-talk limits (docs/Tecnico/agente-de-ventas.md 6.1): a tap shorter than MIN_MS is an
        // accident and sends nothing; MAX_MS stops and sends on its own.
        var MIN_MS = 400;
        var MAX_MS = 30000;
        // The server answers within its own 10 s + 15 s; past this the connection is what failed.
        var TIMEOUT_MS = 40000;

        var busy = false;
        var applying = false;
        var mic_ok = has_voice;
        var want_recording = false;
        var recording = null;

        var $panel = $('#sales_agent_panel');
        var $text = $('#sales_agent_text');

        function text_node(value) {
            return document.createTextNode(value === undefined || value === null ? '' : String(value));
        }

        function el(tag, classes, value) {
            var $e = $(document.createElement(tag));
            if (classes) {
                $e.attr('class', classes);
            }
            if (value !== undefined && value !== null) {
                $e.text(String(value));
            }
            return $e;
        }

        function glyph(name) {
            return el('span', 'glyphicon glyphicon-' + name).attr('aria-hidden', 'true');
        }

        // A function as replacement: a product name containing "$&" must come out as typed.
        function fill(template, value) {
            return String(template).replace('{0}', function() {
                return String(value === undefined || value === null ? '' : value);
            });
        }

        function show_heard(heard) {
            $('#sales_agent_heard_text').text(heard);
            $('#sales_agent_heard').toggleClass('hidden', heard === '');
        }

        function show_message(message) {
            $('#sales_agent_message').text(message || '').toggleClass('hidden', !message);
        }

        function show_error(message) {
            $('#sales_agent_error').text(message || '').toggleClass('hidden', !message);
        }

        function set_busy(value) {
            busy = value;
            update_controls();
        }

        function update_controls() {
            var locked = busy || applying;
            $('#sales_agent_busy').toggleClass('hidden', !locked);
            $panel.attr('aria-busy', locked ? 'true' : 'false');
            $('#sales_agent_text, #sales_agent_send').prop('disabled', locked);
            $('#sales_agent_mic').prop('disabled', locked && recording === null);
            $panel.find('.sales-agent-quantity, .sales-agent-remove, .sales-agent-answer').prop('disabled', locked);
            $('#sales_agent_approve').prop('disabled', locked || !(state && state.can_apply === true));
            $('#sales_agent_cancel').prop('disabled', locked || !state);
        }

        function render_lines(lines) {
            var $body = $('#sales_agent_lines_body').empty();

            $('#sales_agent_lines').toggleClass('hidden', lines.length === 0);
            $('#sales_agent_no_lines').toggleClass('hidden', lines.length !== 0);

            $.each(lines, function(index, line) {
                var $row = el('tr');
                if (line.unusual_quantity || line.price_changed) {
                    $row.addClass('warning');
                }

                var $remove = el('button', 'btn btn-link btn-xs sales-agent-remove')
                    .attr({type: 'button', 'data-line-id': line.line_id, title: fill(texts.remove_line, line.name)})
                    .append(glyph('trash'), el('span', 'sr-only', fill(texts.remove_line, line.name)));
                $row.append(el('td').append($remove));

                var $name = el('td', 'text-left').append(el('span', null, line.name));
                if (line.heard) {
                    $name.attr('title', fill(texts.heard_line, line.heard));
                }
                if (line.stock_warning) {
                    $name.append(el('br'), el('small', 'text-danger').append(glyph('warning-sign'), text_node(' ' + line.stock_warning)));
                }
                if (line.price_changed) {
                    $name.append(el('br'), el('small', 'text-warning').append(glyph('exclamation-sign'), text_node(' ' + texts.price_changed)));
                }
                $row.append($name);

                $row.append(el('td', null, line.unit_price_display));

                // What the field shows is what the server formatted; it is only posted back if the seller
                // changed it, so a display rounding can never overwrite a weight on its own.
                var $quantity = el('input', 'form-control input-sm sales-agent-quantity')
                    .attr({
                        type: 'text',
                        inputmode: 'decimal',
                        autocomplete: 'off',
                        'aria-label': fill(texts.quantity_of, line.name),
                        'data-line-id': line.line_id,
                        'data-original': line.quantity_display
                    })
                    .val(line.quantity_display);
                var $quantity_cell = el('td').append($quantity);
                if (line.unit) {
                    $quantity_cell.append(el('span', 'sales-agent-unit', line.unit));
                }
                if (line.unusual_quantity) {
                    $quantity_cell.append(el('div', 'small text-warning').append(glyph('warning-sign'), text_node(' ' + texts.unusual_quantity)));
                }
                $row.append($quantity_cell);

                $body.append($row);
            });
        }

        // contents: a list of nodes, never a string (jQuery would read a string as HTML).
        function answer_button(classes, contents, question_id, item_id) {
            return el('button', classes + ' sales-agent-answer')
                .attr({type: 'button', 'data-question-id': question_id, 'data-item-id': item_id === null ? '' : item_id})
                .append(contents);
        }

        function render_questions(questions) {
            var $box = $('#sales_agent_questions').empty();

            $.each(questions, function(index, question) {
                var $question;

                if (question.kind === 'choice') {
                    $question = el('div', 'alert alert-info sales-agent-question').attr('role', 'group');
                    $question.append(el('strong', null, fill(texts.choice, question.heard)), text_node(' '));
                    $.each(question.candidates || [], function(i, candidate) {
                        var $button = answer_button('btn btn-sm btn-default', [
                            text_node(candidate.name),
                            text_node(' '),
                            el('span', 'text-muted', candidate.unit_price_display)
                        ], question.question_id, candidate.item_id);
                        if (candidate.stock_warning) {
                            $button.attr('title', candidate.stock_warning)
                                .append([text_node(' '), glyph('warning-sign').addClass('text-danger'), el('span', 'sr-only', candidate.stock_warning)]);
                        }
                        $question.append($button);
                    });
                    $question.append(answer_button('btn btn-sm btn-link', [text_node(texts.skip)], question.question_id, null));
                } else if (question.kind === 'weight') {
                    var field_id = 'sales_agent_weight_' + question.question_id;
                    $question = el('div', 'alert alert-info sales-agent-question').attr('role', 'group');
                    $question.append(el('label', null, fill(texts.weight, question.name)).attr('for', field_id), text_node(' '));
                    var $group = el('div', 'input-group input-group-sm sales-agent-weight');
                    $group.append(el('input', 'form-control sales-agent-answer sales-agent-weight-input').attr({
                        type: 'text',
                        id: field_id,
                        inputmode: 'decimal',
                        autocomplete: 'off',
                        'data-question-id': question.question_id
                    }));
                    if (question.unit) {
                        $group.append(el('span', 'input-group-addon', question.unit));
                    }
                    $group.append(el('span', 'input-group-btn').append(
                        el('button', 'btn btn-primary sales-agent-answer sales-agent-weight-add', texts.weight_add)
                            .attr({type: 'button', 'data-question-id': question.question_id})
                    ));
                    $question.append($group, text_node(' '), answer_button('btn btn-sm btn-link', [text_node(texts.skip)], question.question_id, null));
                } else if (question.kind === 'not_found') {
                    // Not a blocker (the order can be approved with it), only a notice to dismiss:
                    // answered with no item and no quantity.
                    $question = el('div', 'alert alert-warning sales-agent-question');
                    $question.append(
                        answer_button('close', [el('span', null, '×').attr('aria-hidden', 'true')], question.question_id, null)
                            .attr('aria-label', texts.dismiss),
                        glyph('warning-sign'),
                        text_node(' ' + fill(texts.not_found, question.heard))
                    );
                } else {
                    return;
                }

                $box.append($question);
            });
        }

        function render_state(new_state) {
            state = (new_state && typeof new_state === 'object' && new_state.status === 'open') ? new_state : null;
            // What is approved is what was drawn last: the version travels with the approval.
            $('#sales_agent_apply_order_version').val(state !== null && typeof state.version === 'string' ? state.version : '');

            if (state === null) {
                $('#sales_agent_order').addClass('hidden');
                $('#sales_agent_lines_body, #sales_agent_questions').empty();
                $('#sales_agent_total').text('');
                update_controls();
                return;
            }

            $('#sales_agent_order').removeClass('hidden');
            $('#sales_agent_other_account').toggleClass('hidden', state.matches_account !== false);
            // The account's name as the tab bar shows it (Sales_agent_orders::state()), as text: it is
            // the business's own data, and an order ticket's name is typed by a waiter.
            var account_name = (typeof state.dinner_table_name === 'string') ? state.dinner_table_name : '';
            $('#sales_agent_other_account_name').text(account_name);
            $('#sales_agent_other_account_named').toggleClass('hidden', account_name === '');
            render_lines($.isArray(state.lines) ? state.lines : []);
            render_questions($.isArray(state.questions) ? state.questions : []);
            $('#sales_agent_total').text(state.total_display || '');
            update_controls();
        }

        // The controller always answers JSON. Anything else -- the login page after a redirect, a failed
        // CSRF check, a removed permission, a dropped connection -- means the seller must log in again,
        // not that the agent got something wrong (docs/Tecnico/agente-de-ventas.md 8.1).
        function handle_response(response) {
            if (!response || typeof response !== 'object' || typeof response.ok !== 'boolean') {
                show_error(texts.session_lost);
                return null;
            }

            if (!response.ok) {
                show_error(response.message || texts.unavailable);
                if (response.state) {
                    render_state(response.state);
                }
                return null;
            }

            show_error('');
            if (typeof response.heard === 'string' && response.heard !== '') {
                show_heard(response.heard);
            }
            show_message(typeof response.message === 'string' ? response.message : '');
            render_state(response.state);

            return response;
        }

        function post(url, data, done) {
            // One request at a time: each answer redraws the order the next one is based on.
            if (busy || applying) {
                return;
            }

            var options = {url: url, data: data, dataType: 'json', timeout: TIMEOUT_MS};

            if (data instanceof FormData) {
                // partial/header_js.php only adds the CSRF token to a string or a plain object, so a
                // FormData carries it by hand. 'method' rather than 'type' keeps that wrapper from
                // writing into the FormData object.
                var base = typeof csrf_form_base === 'function' ? csrf_form_base() : {};
                $.each(base, function(name, value) {
                    data.append(name, typeof value === 'function' ? value() : value);
                });
                options.method = 'POST';
                options.processData = false;
                options.contentType = false;
            } else {
                options.type = 'POST';
            }

            set_busy(true);

            $.ajax(options)
                .done(function(response) {
                    set_busy(false);
                    var result = handle_response(response);
                    if (done) {
                        done(result);
                    }
                })
                .fail(function(xhr) {
                    set_busy(false);
                    var json = xhr && xhr.responseJSON;
                    if (json && typeof json === 'object' && typeof json.ok === 'boolean') {
                        handle_response(json);
                    } else {
                        show_error(texts.session_lost);
                    }
                    if (done) {
                        done(null);
                    }
                });
        }

        function submit_apply(via) {
            if (busy || applying || !state || state.can_apply !== true) {
                return;
            }

            $('#sales_agent_apply_order_id').val(state.order_id);
            $('#sales_agent_apply_order_version').val(typeof state.version === 'string' ? state.version : '');
            $('#sales_agent_apply_via').val(via);
            // Everything stays off until the register comes back: a second click would only find the
            // token already claimed.
            applying = true;
            update_controls();
            $('#sales_agent_apply_form').submit();
        }

        function cancel_order() {
            if (busy || applying || !state) {
                return;
            }

            post(urls.cancel, {}, null);
        }

        // A spoken "aprobar" or "cancelar" (the whole utterance, docs/Tecnico/agente-de-ventas.md 6.3)
        // does what the button does, and only what the button could do at that moment.
        function after_message(response) {
            if (!response) {
                return;
            }

            if (response.command === 'approve') {
                if (state && state.can_apply === true) {
                    submit_apply('voice');
                } else {
                    show_message(texts.cannot_approve);
                }
            } else if (response.command === 'cancel') {
                cancel_order();
            }
        }

        function send_text() {
            var value = $.trim(String($text.val()));
            if (value === '' || busy || applying) {
                return;
            }

            post(urls.message, {text: value}, function(response) {
                // The text stays when it failed, so the seller can send it again.
                if (response) {
                    $text.val('');
                }
                $text.focus();
                after_message(response);
            });
        }

        // ---- Voice: push to talk ----

        function mic_unavailable() {
            mic_ok = false;
            $('#sales_agent_mic').addClass('hidden');
            $('#sales_agent_mic_unavailable').removeClass('hidden');
        }

        function release(stream) {
            $.each(stream.getTracks(), function(i, track) {
                track.stop();
            });
        }

        function pick_mime_type() {
            var candidates = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];

            if (typeof MediaRecorder.isTypeSupported !== 'function') {
                return '';
            }
            for (var i = 0; i < candidates.length; i++) {
                if (MediaRecorder.isTypeSupported(candidates[i])) {
                    return candidates[i];
                }
            }
            return '';
        }

        // The level meter: the seller sees that the microphone hears. Not money, so arithmetic is fine.
        function start_meter(current) {
            var Context = window.AudioContext || window.webkitAudioContext;
            if (!Context) {
                return;
            }

            try {
                current.context = new Context();
                var analyser = current.context.createAnalyser();
                analyser.fftSize = 512;
                current.context.createMediaStreamSource(current.stream).connect(analyser);
                var samples = new Uint8Array(analyser.fftSize);
                var $level = $('#sales_agent_level');

                var tick = function() {
                    analyser.getByteTimeDomainData(samples);
                    var sum = 0;
                    for (var i = 0; i < samples.length; i++) {
                        var sample = (samples[i] - 128) / 128;
                        sum += sample * sample;
                    }
                    var level = Math.min(100, Math.round(Math.sqrt(sum / samples.length) * 300));
                    $level.css('width', level + '%').attr('aria-valuenow', level);
                    current.frame = window.requestAnimationFrame(tick);
                };
                tick();
            } catch (error) {
                // No meter is not a reason to stop recording.
            }
        }

        function stop_meter(current) {
            if (current.frame) {
                window.cancelAnimationFrame(current.frame);
            }
            if (current.context && typeof current.context.close === 'function') {
                current.context.close();
            }
            $('#sales_agent_level').css('width', '0%').attr('aria-valuenow', 0);
        }

        function show_recording(on) {
            $('#sales_agent_recording').toggleClass('hidden', !on);
            $('#sales_agent_mic').toggleClass('active btn-danger', on).toggleClass('btn-default', !on).attr('aria-pressed', on ? 'true' : 'false');
        }

        function send_audio(blob, mime_type) {
            var extension = /mp4|m4a|aac/.test(mime_type) ? 'm4a' : (/ogg/.test(mime_type) ? 'ogg' : 'webm');
            var form = new FormData();
            form.append('audio', blob, 'order.' + extension);

            post(urls.message, form, after_message);
        }

        function finish_recording(current) {
            var duration = (current.stopped_at || Date.now()) - current.started_at;

            stop_meter(current);
            // No open microphone between recordings: the tracks are released every time.
            release(current.stream);
            recording = null;
            show_recording(false);
            update_controls();

            if (duration < MIN_MS) {
                show_message(texts.too_short);
                return;
            }

            var mime_type = current.recorder.mimeType || (current.chunks[0] && current.chunks[0].type) || 'audio/webm';
            var blob = new Blob(current.chunks, {type: mime_type});
            if (blob.size === 0) {
                show_message(texts.too_short);
                return;
            }

            send_audio(blob, mime_type);
        }

        function start_recording() {
            if (!mic_ok || busy || applying || want_recording || recording !== null) {
                return;
            }

            want_recording = true;
            show_error('');

            navigator.mediaDevices.getUserMedia({
                audio: {echoCancellation: true, noiseSuppression: true, autoGainControl: true}
            }).then(function(stream) {
                // Released before the microphone opened (the first time, the permission prompt is
                // answered with the button already up): nothing is recorded.
                if (!want_recording) {
                    release(stream);
                    show_message(texts.too_short);
                    return;
                }

                var mime_type = pick_mime_type();
                var options = {audioBitsPerSecond: 32000};
                if (mime_type) {
                    options.mimeType = mime_type;
                }

                var recorder;
                try {
                    recorder = new MediaRecorder(stream, options);
                } catch (error) {
                    try {
                        recorder = new MediaRecorder(stream);
                    } catch (second_error) {
                        release(stream);
                        want_recording = false;
                        mic_unavailable();
                        return;
                    }
                }

                var current = {stream: stream, recorder: recorder, chunks: [], started_at: Date.now(), stopped_at: 0, timer: null, context: null, frame: 0};
                recording = current;

                recorder.ondataavailable = function(event) {
                    if (event.data && event.data.size > 0) {
                        current.chunks.push(event.data);
                    }
                };
                recorder.onstop = function() {
                    finish_recording(current);
                };

                recorder.start();
                current.timer = window.setTimeout(stop_recording, MAX_MS);
                start_meter(current);
                show_recording(true);
            }, function() {
                // Denied, no microphone, or one another program holds. Text still works.
                want_recording = false;
                mic_unavailable();
            });
        }

        function stop_recording() {
            want_recording = false;

            var current = recording;
            if (current === null || current.stopped_at) {
                return;
            }

            window.clearTimeout(current.timer);
            current.stopped_at = Date.now();
            if (current.recorder.state !== 'inactive') {
                current.recorder.stop();
            } else {
                finish_recording(current);
            }
        }

        function is_f9(event) {
            return event.key === 'F9' || event.keyCode === 120;
        }

        $(function() {
            render_state(initial_state);

            $('#sales_agent_send').on('click', send_text);

            // Enter in the agent's own field sends the text and goes no further: the register's handlers
            // for its own fields never see it.
            $text.on('keydown keypress', function(event) {
                if ((event.key === 'Enter' || event.which === 13) && !(event.originalEvent && event.originalEvent.isComposing)) {
                    event.preventDefault();
                    event.stopPropagation();
                    if (event.type === 'keydown') {
                        send_text();
                    }
                }
            });

            // ESC (or whatever key the business set to cancel the sale) inside the panel must not reach
            // the register's document.body.onkeyup, which cancels the whole sale.
            $panel.on('keydown keyup', function(event) {
                var cancel_code = (typeof shortcutCodes !== 'undefined' && shortcutCodes) ? shortcutCodes.cancel : null;
                if (event.which === 27 || (cancel_code !== null && event.which === cancel_code)) {
                    event.stopPropagation();
                }
            });

            $('#sales_agent_approve').on('click', function() {
                submit_apply('button');
            });

            $('#sales_agent_cancel').on('click', cancel_order);

            $panel.on('change', '.sales-agent-quantity', function() {
                var $field = $(this);
                var original = String($field.attr('data-original'));
                var value = $.trim(String($field.val()));

                // Empty is not "remove": the trash icon is. Unchanged posts nothing.
                if (value === '' || value === original) {
                    $field.val(original);
                    return;
                }

                post(urls.edit, {line_id: $field.attr('data-line-id'), quantity: value}, null);
            });

            $panel.on('keydown', '.sales-agent-quantity', function(event) {
                if (event.which === 13) {
                    event.preventDefault();
                    event.stopPropagation();
                    $(this).blur();
                }
            });

            $panel.on('click', '.sales-agent-remove', function() {
                post(urls.edit, {line_id: $(this).attr('data-line-id'), quantity: '0'}, null);
            });

            // A candidate (item_id), or Omitir / the dismiss cross (neither): sales_agent/answer.
            $panel.on('click', 'button.sales-agent-answer:not(.sales-agent-weight-add)', function() {
                post(urls.answer, {question_id: $(this).attr('data-question-id'), item_id: String($(this).attr('data-item-id') || ''), quantity: ''}, null);
            });

            // A weight: the quantity as typed, in the item's unit; the server reads the number.
            var answer_weight = function($field) {
                var value = $.trim(String($field.val()));
                if (value !== '') {
                    post(urls.answer, {question_id: $field.attr('data-question-id'), item_id: '', quantity: value}, null);
                }
            };

            $panel.on('click', '.sales-agent-weight-add', function() {
                answer_weight($(this).closest('.sales-agent-weight').find('.sales-agent-weight-input'));
            });

            $panel.on('keydown', '.sales-agent-weight-input', function(event) {
                if (event.which === 13) {
                    event.preventDefault();
                    event.stopPropagation();
                    answer_weight($(this));
                }
            });

            if (!has_voice) {
                return;
            }

            if (!(window.isSecureContext !== false && navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder)) {
                mic_unavailable();
                return;
            }

            var $mic = $('#sales_agent_mic');

            $mic.on('pointerdown', function(event) {
                if (event.originalEvent.button !== 0) {
                    return;
                }
                event.preventDefault();
                try {
                    this.setPointerCapture(event.originalEvent.pointerId);
                } catch (error) {
                    // Without capture, leaving the button still stops below.
                }
                start_recording();
            });
            $mic.on('pointerup pointercancel lostpointercapture', stop_recording);
            $mic.on('contextmenu', function(event) {
                event.preventDefault();
            });
            // The push-to-talk button does its work on press and release, not on click.
            $mic.on('click', function(event) {
                event.preventDefault();
            });
            // Space or Enter held on the focused button, for whoever works by keyboard.
            $mic.on('keydown', function(event) {
                if (event.which === 32 || event.which === 13) {
                    event.preventDefault();
                    event.stopPropagation();
                    if (!event.originalEvent.repeat) {
                        start_recording();
                    }
                }
            });
            $mic.on('keyup', function(event) {
                if (event.which === 32 || event.which === 13) {
                    event.preventDefault();
                    event.stopPropagation();
                    stop_recording();
                }
            });

            // F9 anywhere on the register, held. ALT+1..9 are all taken by the register's shortcuts.
            // Captured on the way down so no other handler sees it; the auto-repeat of a held key is
            // ignored, or every repeat would try to start a new recording.
            document.addEventListener('keydown', function(event) {
                if (!is_f9(event)) {
                    return;
                }
                event.preventDefault();
                event.stopPropagation();
                if (event.repeat || $('.modal.in').length) {
                    return;
                }
                start_recording();
            }, true);
            document.addEventListener('keyup', function(event) {
                if (!is_f9(event)) {
                    return;
                }
                event.preventDefault();
                event.stopPropagation();
                stop_recording();
            }, true);

            // Switching window with F9 held never delivers its keyup: stop rather than record 30 s.
            $(window).on('blur', stop_recording);
            $(document).on('visibilitychange', function() {
                if (document.hidden) {
                    stop_recording();
                }
            });
        });
    })();
</script>
    <?php } ?>
<?php } ?>
