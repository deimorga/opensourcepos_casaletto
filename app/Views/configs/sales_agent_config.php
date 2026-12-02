<?php
/**
 * Sales agent configuration.
 *
 * The business's switch, the daily message cap and the quantity above which a proposed line is
 * highlighted. The switch alone does not show the agent: the employee also needs the «Agente de
 * ventas» permission under Sales, and the server a model key. When the key is missing the tab says
 * so, instead of leaving an administrator wondering why the panel never appears.
 *
 * Every sales_agent_* setting is read with ?? on purpose, same reason as order_tickets_config.php: the
 * configuration screens are shared by every tenant, including one whose settings cache predates
 * 20261202020000_AddSalesAgentConfigKeys.
 *
 * See docs/Tecnico/agente-de-ventas.md section 9.
 *
 * @var array $config
 * @var bool  $sales_agent_has_ai
 */
?>

<?= form_open('config/saveSalesAgent/', ['id' => 'sales_agent_config_form', 'class' => 'form-horizontal']) ?>
    <div id="config_wrapper">
        <fieldset id="config_info">

            <ul id="sales_agent_error_message_box" class="error_message_box"></ul>

            <?php if (! ($sales_agent_has_ai ?? false)): ?>
                <div class="alert alert-warning" role="alert"><?= esc(lang('Config.sales_agent_no_ai')) ?></div>
            <?php endif; ?>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.sales_agent_enable'), 'sales_agent_enable', ['class' => 'control-label col-xs-2']) ?>
                <div class="col-xs-1">
                    <?= form_checkbox([
                        'name'    => 'sales_agent_enable',
                        'value'   => 'sales_agent_enable',
                        'id'      => 'sales_agent_enable',
                        'checked' => ($config['sales_agent_enable'] ?? '0') === '1',
                    ]) ?>
                </div>
                <div class="col-xs-6">
                    <span class="help-block"><?= esc(lang('Config.sales_agent_enable_help')) ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.sales_agent_daily_limit'), 'sales_agent_daily_limit', ['class' => 'control-label col-xs-2']) ?>
                <div class="col-xs-2">
                    <?= form_input([
                        'name'      => 'sales_agent_daily_limit',
                        'id'        => 'sales_agent_daily_limit',
                        'class'     => 'form-control input-sm',
                        'inputmode' => 'numeric',
                        'maxlength' => 6,
                        'value'     => (string) ($config['sales_agent_daily_limit'] ?? '300'),
                    ]) ?>
                </div>
                <div class="col-xs-6">
                    <span class="help-block"><?= esc(lang('Config.sales_agent_daily_limit_help')) ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.sales_agent_quantity_alert'), 'sales_agent_quantity_alert', ['class' => 'control-label col-xs-2']) ?>
                <div class="col-xs-2">
                    <?= form_input([
                        'name'      => 'sales_agent_quantity_alert',
                        'id'        => 'sales_agent_quantity_alert',
                        'class'     => 'form-control input-sm',
                        'inputmode' => 'numeric',
                        'maxlength' => 5,
                        'value'     => (string) ($config['sales_agent_quantity_alert'] ?? '20'),
                    ]) ?>
                </div>
                <div class="col-xs-6">
                    <span class="help-block"><?= esc(lang('Config.sales_agent_quantity_alert_help')) ?></span>
                </div>
            </div>

            <?= form_submit([
                'name'  => 'submit_sales_agent',
                'id'    => 'submit_sales_agent',
                'value' => lang('Common.submit'),
                'class' => 'btn btn-primary btn-sm pull-right',
            ]) ?>

        </fieldset>
    </div>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#sales_agent_config_form').validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        });
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: "#sales_agent_error_message_box"
        }));
    });
</script>
