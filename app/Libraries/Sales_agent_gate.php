<?php

namespace App\Libraries;

use App\Models\Employee;
use Config\OSPOS;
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
 * See docs/Tecnico/agente-de-ventas-contratos.md section 4.
 */
class Sales_agent_gate
{
    public const SESSION_TOKEN_KEY   = 'sales_agent_token';
    public const SESSION_APPLIED_KEY = 'sales_agent_applied';

    private ?bool $tablesPresent = null;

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
     * A speech-to-text driver is configured. Without one the panel simply has no microphone.
     */
    public function has_voice(): bool
    {
        return trim($this->env('SALES_AGENT_STT_DRIVER')) !== '';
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
     * Order matters for what the seller is told: a business that switched it off says "disabled"
     * whatever else is missing.
     */
    public function status(int $person_id): string
    {
        try {
            if (! $this->is_enabled()) {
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
