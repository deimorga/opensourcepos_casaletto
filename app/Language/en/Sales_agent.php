<?php

/**
 * Sales agent.
 *
 * Each lane of the build adds its keys inside its own block, marked with a comment; keys start with
 * the block name. See docs/Tecnico/agente-de-ventas-contratos.md section 7.
 */

return [
    // --- gate ---
    'gate_disabled'      => 'The sales agent is turned off for this business.',
    'gate_no_permission' => 'You do not have permission to use the sales agent.',
    'gate_no_ai'         => 'The sales agent has no language model configured.',
    'gate_no_tables'     => 'The sales agent is not ready yet: the system is still being updated.',

    // --- orders ---

    // --- apply ---

    // --- controller ---

    // --- panel ---

    // --- voice ---

    // --- config ---
];
