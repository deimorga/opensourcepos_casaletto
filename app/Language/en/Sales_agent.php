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
    'controller_disabled'            => 'The sales agent is turned off for this business.',
    'controller_no_permission'       => 'You do not have permission to use the sales agent.',
    'controller_limit_reached'       => 'The agent reached the message limit for today. Carry on with the register; it will be available again tomorrow.',
    'controller_throttled'           => 'You are sending messages too often. Wait a moment and try again.',
    'controller_unavailable'         => 'The agent is not available right now; carry on with the register.',
    'controller_empty'               => 'Type or say the order before sending it.',
    'controller_too_long'            => 'The message is too long. Send the order in shorter parts.',
    'controller_bad_audio'           => 'The recording could not be read. Try again or type it.',
    'controller_wrong_mode'          => 'The agent only builds sales: switch the register to Sale to use it.',
    'controller_not_found'           => 'There is no open order on this register any more. Dictate or type a new one.',
    'controller_rejected'            => 'That change could not be made. Check the order.',
    'controller_bad_quantity'        => 'The quantity is not valid. Type it in numbers, for example 2 or 0.735.',
    'controller_not_understood'      => 'I could not make out «{0}».',
    'controller_not_understood_some' => 'I could not make out part of what was said.',

    // --- panel ---
    // {0} is replaced by the panel in the browser; these texts are read without arguments.
    'panel_title'            => 'Sales agent',
    'panel_unusable'         => 'The agent only builds sales: it is not available for returns, quotes, work orders, invoices or presale deliveries.',
    'panel_text_label'       => 'Order for the agent',
    'panel_text_placeholder' => 'Type the order and press Enter, for example: two classic burgers and a lemonade',
    'panel_send'             => 'Send',
    'panel_mic'              => 'Talk (F9)',
    'panel_mic_title'        => 'Hold this button or the F9 key while you talk, and let go when you finish.',
    'panel_recording'        => 'Listening… let go to send',
    'panel_level'            => 'Microphone level',
    'panel_too_short'        => 'That was too short: hold while you talk.',
    'panel_mic_unavailable'  => 'The microphone is not available or the browser did not allow it. You can type the order.',
    'panel_busy'             => 'Working…',
    'panel_heard'            => 'What I understood:',
    'panel_order_title'      => 'Proposed order',
    'panel_item'             => 'Item',
    'panel_price'            => 'Price',
    'panel_quantity'         => 'Quantity',
    'panel_quantity_of'      => 'Quantity of {0}',
    'panel_remove'           => 'Remove',
    'panel_remove_line'      => 'Remove {0} from the order',
    'panel_heard_line'       => 'Understood: {0}',
    'panel_unusual_quantity' => 'Unusual quantity: check it.',
    'panel_price_changed'    => 'The price changed: check it before approving.',
    'panel_choice'           => 'Which “{0}”?',
    'panel_weight'           => 'How much does {0} weigh?',
    'panel_weight_add'       => 'Add',
    'panel_skip'             => 'Skip',
    'panel_not_found'        => 'I did not find “{0}”.',
    'panel_dismiss'          => 'Dismiss',
    'panel_no_lines'         => 'There are no items in the order yet.',
    'panel_total'            => 'Order total:',
    'panel_approve'          => 'Approve',
    'panel_cancel'           => 'Cancel',
    'panel_other_account'    => 'This order was built for another account. Go back to that account to approve it, or cancel it.',
    'panel_cannot_approve'   => 'It cannot be approved yet: check the order.',
    'panel_session_lost'     => 'The session ended or the connection was lost: reload the page.',
    'panel_unavailable'      => 'The agent is not available; carry on with the register.',

    // --- voice ---
    'voice_too_long'  => 'The recording is too long. Hold the button for less time, or type it.',
    'voice_bad_audio' => 'The recording could not be read. Try again or type it.',
    'voice_empty'     => 'Nothing was understood; try again or type it.',

    // --- config ---
    // The configuration tab's texts live in Config.php (sales_agent_*), like the order tickets and
    // presales ones.
];
