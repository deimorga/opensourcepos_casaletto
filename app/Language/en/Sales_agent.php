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
    'apply_done'              => 'Order loaded into the account.',
    'apply_not_found'         => 'That order no longer exists. Dictate it to the agent again.',
    'apply_not_open'          => 'That order was already loaded or was cancelled.',
    'apply_expired'           => 'The order expired after too long without use. Dictate it to the agent again.',
    'apply_pending_questions' => 'Answer the order\'s questions before loading it.',
    'apply_empty'             => 'The order has no products.',
    'apply_wrong_mode'        => 'The agent only loads orders in sale mode.',
    'apply_wrong_account'     => 'That order was taken for another account. Go back to that account to load it, or cancel it.',
    'apply_price_changed'     => 'A product\'s price changed. Check the order with the new prices and approve it again.',
    'apply_add_failed'        => 'The order could not be loaded: a product can no longer be sold. The account is as it was.',
    'apply_save_failed'       => 'The account could not be saved, so the order was not loaded. Try again.',
    'apply_already_applied'   => 'That order had already been loaded into the account.',
    'apply_stale_form'        => 'The screen was out of date and the order was not loaded. Approve it again.',

    // --- controller ---

    // --- panel ---

    // --- voice ---
    'voice_too_long'  => 'The recording is too long. Hold the button for less time, or type it.',
    'voice_bad_audio' => 'The recording could not be read. Try again or type it.',
    'voice_empty'     => 'Nothing was understood; try again or type it.',

    // --- config ---
];
