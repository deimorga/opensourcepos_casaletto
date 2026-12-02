<?php

namespace App\Database\Migrations;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Migration;

/**
 * Registers the `sales_agent` permission, a subpermission of the Sales module.
 *
 * NOTHING IS GRANTED HERE. The business turns the agent on and gives the permission by hand from
 * Employees. After a deploy, run `php spark platform:support-employee` so the support session gets it.
 *
 * It is always checked with has_grant('sales_agent') AND has_grant('sales'), never with
 * has_module_grant(): that one resolves by prefix and would let an employee holding only this
 * permission through to the whole Sales module. No new module is created: the label comes from
 * the key Sales.agent, which the employees form builds from the permission suffix.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md section 2.
 */
class Migration_AddSalesAgentPermission extends Migration
{
    public const MODULE     = 'sales';
    public const PERMISSION = 'sales_agent';

    /**
     * Perform a migration step.
     */
    public function up(): void
    {
        $permissions = $this->db->table('permissions');

        if ($permissions->where('permission_id', self::PERMISSION)->countAllResults() === 0) {
            $this->db->table('permissions')->insert([
                'permission_id' => self::PERMISSION,
                'module_id'     => self::MODULE,
            ]);
        }

        if (is_cli()) {
            CLI::write('AddSalesAgentPermission: permission "' . self::PERMISSION . '" registered under "' . self::MODULE . '".');
            CLI::write('  No grant was created on purpose.');
        }
    }

    /**
     * Revert a migration step. Grants made by hand go with the permission.
     */
    public function down(): void
    {
        $this->db->table('grants')->where('permission_id', self::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', self::PERMISSION)->delete();
    }
}
