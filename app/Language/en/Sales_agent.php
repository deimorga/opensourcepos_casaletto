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
    // What the seller sees for each discarded operation. {0} is what was heard; {1}, the line limit.
    'orders_unnamed'                 => 'that product',
    'orders_rejected_unknown_item'   => 'I could not find “{0}” on the menu.',
    'orders_rejected_not_orderable'  => '“{0}” cannot be sold right now.',
    'orders_rejected_bad_line'       => 'I could not find that line in the order: check “{0}”.',
    'orders_rejected_bad_question'   => 'That question is no longer in the order: check “{0}”.',
    'orders_rejected_bad_quantity'   => 'I did not understand the quantity of “{0}”.',
    'orders_rejected_too_many_lines' => 'The order already has the maximum ({1}) and “{0}” does not fit.',
    'orders_rejected_malformed'      => 'I could not interpret “{0}”.',
    'orders_rejected_not_open'       => 'That order is no longer open.',
    'orders_total_unavailable'       => 'The total could not be worked out: check the order.',
    'orders_unusual_quantity'        => 'Unusual quantity: please check it.',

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
    'apply_changed'           => 'The order changed while you were reviewing it: look at it again before approving.',
    'apply_add_failed'        => 'The order could not be loaded: a product can no longer be sold. The account is as it was.',
    'apply_save_failed'       => 'The account could not be saved, so the order was not loaded. Try again.',
    'apply_already_applied'   => 'That order had already been loaded into the account.',
    'apply_stale_form'        => 'The screen was out of date and the order was not loaded. Approve it again.',

    // --- controller ---
    'controller_disabled'      => 'The sales agent is turned off for this business.',
    'controller_no_permission' => 'You do not have permission to use the sales agent.',
    'controller_limit_reached' => 'The agent reached the message limit for today. Carry on with the register; it will be available again tomorrow.',
    'controller_throttled'     => 'You are sending messages too often. Wait a moment and try again.',
    'controller_unavailable'   => 'The agent is not available right now; carry on with the register.',
    'controller_empty'         => 'Type or say the order before sending it.',
    'controller_too_long'      => 'The message is too long. Send the order in shorter parts.',
    'controller_bad_audio'     => 'The recording could not be read. Try again or type it.',
    'controller_wrong_mode'    => 'The agent only builds sales: switch the register to Sale to use it.',
    'controller_not_found'     => 'There is no open order on this register any more. Dictate or type a new one.',
    'controller_not_open'      => 'The order is being loaded or is no longer open.',
    'controller_rejected'      => 'That change could not be made. Check the order.',
    'controller_bad_quantity'  => 'The quantity is not valid. Type it in numbers, for example 2 or 0.735.',

    // --- panel ---
    // {0} is replaced by the panel in the browser; these texts are read without arguments.
    'panel_title'              => 'Sales agent',
    'panel_unusable'           => 'The agent only builds sales: it is not available for returns, quotes, work orders, invoices or presale deliveries.',
    'panel_text_label'         => 'Order for the agent',
    'panel_text_placeholder'   => 'Type the order and press Enter, for example: two classic burgers and a lemonade',
    'panel_send'               => 'Send',
    'panel_mic'                => 'Talk (F9)',
    'panel_mic_title'          => 'Hold this button or the F9 key while you talk, and let go when you finish.',
    'panel_recording'          => 'Listening… let go to send',
    'panel_level'              => 'Microphone level',
    'panel_too_short'          => 'That was too short: hold while you talk.',
    'panel_mic_unavailable'    => 'The microphone is not available or the browser did not allow it. You can type the order.',
    'panel_busy'               => 'Working…',
    'panel_heard'              => 'What I understood:',
    'panel_order_title'        => 'Proposed order',
    'panel_item'               => 'Item',
    'panel_price'              => 'Price',
    'panel_quantity'           => 'Quantity',
    'panel_quantity_of'        => 'Quantity of {0}',
    'panel_remove'             => 'Remove',
    'panel_remove_line'        => 'Remove {0} from the order',
    'panel_heard_line'         => 'Understood: {0}',
    'panel_unusual_quantity'   => 'Unusual quantity: check it.',
    'panel_price_changed'      => 'The price changed: check it before approving.',
    'panel_choice'             => 'Which “{0}”?',
    'panel_weight'             => 'How much does {0} weigh?',
    'panel_weight_add'         => 'Add',
    'panel_skip'               => 'Skip',
    'panel_not_found'          => 'I did not find “{0}”.',
    'panel_dismiss'            => 'Dismiss',
    'panel_no_lines'           => 'There are no items in the order yet.',
    'panel_total'              => 'Order total:',
    'panel_approve'            => 'Approve',
    'panel_cancel'             => 'Cancel',
    'panel_other_account'      => 'This order was built for another account. Go back to that account to approve it, or cancel it.',
    'panel_other_account_name' => 'Order account:',
    'panel_cannot_approve'     => 'It cannot be approved yet: check the order.',
    'panel_session_lost'       => 'The session ended or the connection was lost: reload the page.',
    'panel_unavailable'        => 'The agent is not available; carry on with the register.',

    // --- voice ---
    'voice_too_long'  => 'The recording is too long. Hold the button for less time, or type it.',
    'voice_bad_audio' => 'The recording could not be read. Try again or type it.',
    'voice_empty'     => 'Nothing was understood; try again or type it.',

    // --- config ---
    // The configuration tab's texts live in Config.php (sales_agent_*), like the order tickets and
    // presales ones.
];
