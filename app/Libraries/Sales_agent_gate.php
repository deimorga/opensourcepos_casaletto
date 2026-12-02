<?php

namespace App\Libraries;

use App\Models\Employee;
use Config\OSPOS;
use Config\Services;
use Throwable;

/**
 * Every reason the sales agent may NOT be offered, answered in one place and never by throwing.
 *
 * The register calls this on its way to drawing the page, so a failure here must be a plain "no".
 * OBSERVAR NO PUEDE TUMBAR LO OBSERVADO: same rule as Order_ticket_register.
 *
 * The permission is checked with has_grant('sales') AND has_grant('sales_agent'), never with
 * Employee::has_module_grant(): that one resolves a module by prefix, and 'sales' is a prefix of
 * 'sales_agent' (and of every stock-location permission), so it would answer for the wrong thing.
 *
 * Two switches, both needed: the platform's (SALES_AGENT_TENANTS, which businesses may use the shared
 * model key at all) and the business's own (sales_agent_enable).
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md section 4.
 */
class Sales_agent_gate
{
    public const SESSION_TOKEN_KEY   = 'sales_agent_token';
    public const SESSION_APPLIED_KEY = 'sales_agent_applied';

    /**
     * The platform's ceiling on any business's daily limit, when SALES_AGENT_MAX_DAILY does not say
     * otherwise. Same number as the seeded daily limit.
     */
    public const DEFAULT_MAX_DAILY = 300;

    private ?bool $tablesPresent = null;

    /**
     * Whether the PLATFORM lets this business use the agent: SALES_AGENT_TENANTS is `*` (every
     * business) or a comma-separated list of schema names. Empty or unset is nobody.
     *
     * The model key is the platform's, one for every business, and its monthly spend cap is shared: a
     * business switching the agent on by itself could spend it for all the others. So the business's
     * own switch is not enough; the platform names who may use it. Never throws: a failure is "no".
     */
    public function is_tenant_allowed(): bool
    {
        try {
            $list = trim($this->env('SALES_AGENT_TENANTS'));

            if ($list === '') {
                return false;
            }

            $names = array_values(array_filter(array_map('trim', explode(',', $list)), static fn (string $name): bool => $name !== ''));

            if (in_array('*', $names, true)) {
                return true;
            }

            $schema = (string) db_connect()->getDatabase();

            // Compared exactly: schema names are case sensitive on the Linux server.
            return $schema !== '' && in_array($schema, $names, true);
        } catch (Throwable $e) {
            $this->log('is_tenant_allowed', $e);

            return false;
        }
    }

    /**
     * The platform's ceiling on the daily limit (SALES_AGENT_MAX_DAILY), whatever a business
     * configured. Anything that is not a whole number of at least 1 is the default.
     */
    public function daily_ceiling(): int
    {
        $value = trim($this->env('SALES_AGENT_MAX_DAILY'));

        if (preg_match('/^\d{1,9}$/', $value) !== 1 || (int) $value < 1) {
            return self::DEFAULT_MAX_DAILY;
        }

        return (int) $value;
    }

    /**
     * Messages per day this business may send: what it configured, never above the platform's
     * ceiling. A missing key is the seeded '300'.
     */
    public function daily_limit(): int
    {
        try {
            $configured = (int) (config(OSPOS::class)->settings['sales_agent_daily_limit'] ?? '300');
        } catch (Throwable $e) {
            $this->log('daily_limit', $e);
            $configured = self::DEFAULT_MAX_DAILY;
        }

        return max(0, min($configured, $this->daily_ceiling()));
    }

    /**
     * The business's switch. A missing key is off: the settings map is cached per tenant and can
     * predate the migration that seeds it.
     */
    public function is_enabled(): bool
    {
        try {
            return (string) (config(OSPOS::class)->settings['sales_agent_enable'] ?? '0') === '1';
        } catch (Throwable $e) {
            $this->log('is_enabled', $e);

            return false;
        }
    }

    /**
     * There is a key for the real model, or the driver is the simulated one (staging and tests).
     */
    public function has_ai(): bool
    {
        return trim($this->env('ANTHROPIC_API_KEY')) !== ''
            || strtolower(trim($this->env('SALES_AGENT_AI_DRIVER'))) === 'fake';
    }

    /**
     * There is a speech-to-text provider this install can actually use. Without one the panel simply
     * has no microphone.
     *
     * Asked of the same service the controller transcribes with, not of the environment: a driver
     * name this install does not know (or whose class is missing) gives no service, and a microphone
     * drawn for it would only ever answer "unavailable".
     */
    public function has_voice(): bool
    {
        try {
            return Services::sales_agent_speech_to_text() !== null;
        } catch (Throwable $e) {
            $this->log('has_voice', $e);

            return false;
        }
    }

    /**
     * Whether the schema has caught up with the code. Cached for the request; protected so a test can
     * answer "no tables" without dropping the real ones from a database shared between files.
     */
    protected function tables_present(): bool
    {
        if ($this->tablesPresent === null) {
            try {
                $db                  = db_connect();
                $this->tablesPresent = $db->tableExists('sales_agent_orders')
                    && $db->tableExists('sales_agent_order_lines')
                    && $db->tableExists('sales_agent_messages');
            } catch (Throwable $e) {
                $this->log('tables_present', $e);
                $this->tablesPresent = false;
            }
        }

        return $this->tablesPresent;
    }

    /**
     * Whether this employee can use the agent right now: everything the status needs, plus both
     * permissions.
     */
    public function can_use(int $person_id): bool
    {
        return $this->status($person_id) === 'ready';
    }

    /**
     * 'ready' | 'disabled' | 'no_permission' | 'no_ai' | 'no_tables'
     *
     * Order matters for what the seller is told: a business the platform has not enabled, or that
     * switched it off, says "disabled" whatever else is missing.
     */
    public function status(int $person_id): string
    {
        try {
            if (! $this->is_tenant_allowed() || ! $this->is_enabled()) {
                return 'disabled';
            }

            if (! $this->has_permission($person_id)) {
                return 'no_permission';
            }

            if (! $this->has_ai()) {
                return 'no_ai';
            }

            if (! $this->tables_present()) {
                return 'no_tables';
            }

            return 'ready';
        } catch (Throwable $e) {
            $this->log('status', $e);

            return 'disabled';
        }
    }

    /**
     * The token that ties a proposed order to this browser session, created if missing.
     *
     * Call it BEFORE Session::close(): afterwards a new token would not be saved, and the next request
     * would not find the order.
     */
    public function session_token(): string
    {
        $session = session();
        $token   = $session->get(self::SESSION_TOKEN_KEY);

        if (! is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $session->set(self::SESSION_TOKEN_KEY, $token);
        }

        return $token;
    }

    public function session_token_hash(): string
    {
        return hash('sha256', $this->session_token());
    }

    private function has_permission(int $person_id): bool
    {
        if ($person_id <= 0) {
            return false;
        }

        $employee = model(Employee::class);

        return $employee->has_grant('sales', $person_id) && $employee->has_grant('sales_agent', $person_id);
    }

    private function env(string $name): string
    {
        // The framework's helper, the same one Services uses to pick the drivers, so both always agree
        // on what the environment says.
        $value = env($name, '');

        return is_string($value) ? $value : '';
    }

    private function log(string $where, Throwable $e): void
    {
        log_message('critical', 'Agente de ventas (' . $where . '): ' . $e->getMessage());
    }
}
