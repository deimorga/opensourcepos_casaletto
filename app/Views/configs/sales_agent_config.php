<?php
/**
 * Sales agent configuration.
 *
 * The business's switch, the daily message cap, the quantity above which a proposed line is
 * highlighted and the days the message log is kept (Ley 1581: what a seller says can carry a
 * customer's data, and is not kept for ever). The switch alone does not show the agent: the employee also needs the «Agente de
 * ventas» permission under Sales, and the server a model key. When the key is missing the tab says
 * so, instead of leaving an administrator wondering why the panel never appears.
 *
 * Every sales_agent_* setting is read with ?? on purpose, same reason as order_tickets_config.php: the
 * configuration screens are shared by every tenant, including one whose settings cache predates
 * 20261202020000_AddSalesAgentConfigKeys.
 *
 * The platform decides two things a business cannot: whether this business may use the agent at all
 * (SALES_AGENT_TENANTS; when it may not, the tab says so, like the missing key) and the ceiling on the
 * daily cap (SALES_AGENT_MAX_DAILY; the input stops there, and a saved value above it is shown as the
 * ceiling, which is what applies).
 *
 * See docs/Tecnico/agente-de-ventas.md section 9.
 *
 * @var array $config
 * @var bool  $sales_agent_has_ai
 * @var bool  $sales_agent_tenant_allowed
 * @var int   $sales_agent_max_daily
 */
$max_daily   = max(1, (int) ($sales_agent_max_daily ?? 300));
$daily_limit = (string) ($config['sales_agent_daily_limit'] ?? '300');

if (ctype_digit($daily_limit) && (int) $daily_limit > $max_daily) {
    $daily_limit = (string) $max_daily;
}
?>

<?= form_open('config/saveSalesAgent/', ['id' => 'sales_agent_config_form', 'class' => 'form-horizontal']) ?>
    <div id="config_wrapper">
        <fieldset id="config_info">

            <ul id="sales_agent_error_message_box" class="error_message_box"></ul>

            <?php if (! ($sales_agent_has_ai ?? false)): ?>
                <div class="alert alert-warning" role="alert"><?= esc(lang('Config.sales_agent_no_ai')) ?></div>
            <?php endif; ?>

            <?php if (! ($sales_agent_tenant_allowed ?? false)): ?>
                <div class="alert alert-warning" role="alert"><?= esc(lang('Config.sales_agent_not_allowed')) ?></div>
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
                        'maxlength' => strlen((string) $max_daily),
                        'min'       => 1,
                        'max'       => $max_daily,
                        'value'     => $daily_limit,
                    ]) ?>
                </div>
                <div class="col-xs-6">
                    <span class="help-block"><?= esc(lang('Config.sales_agent_daily_limit_help')) ?>
                        <?= esc(lang('Config.sales_agent_daily_limit_ceiling', [(string) $max_daily])) ?></span>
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

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.sales_agent_retention_days'), 'sales_agent_retention_days', ['class' => 'control-label col-xs-2']) ?>
                <div class="col-xs-2">
                    <?= form_input([
                        'name'      => 'sales_agent_retention_days',
                        'id'        => 'sales_agent_retention_days',
                        'class'     => 'form-control input-sm',
                        'inputmode' => 'numeric',
                        'maxlength' => 4,
                        'min'       => 1,
                        'max'       => 3650,
                        'value'     => (string) ($config['sales_agent_retention_days'] ?? '90'),
                    ]) ?>
                </div>
                <div class="col-xs-6">
                    <span class="help-block"><?= esc(lang('Config.sales_agent_retention_days_help')) ?></span>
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
