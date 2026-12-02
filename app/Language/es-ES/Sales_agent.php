<?php

/**
 * Agente de ventas.
 *
 * Cada carril de la construcción agrega sus claves dentro de su bloque, marcado con un comentario; las
 * claves empiezan por el nombre del bloque. Ver docs/Tecnico/agente-de-ventas-contratos.md sección 7.
 */

return [
    // --- gate ---
    'gate_disabled'      => 'El agente de ventas está apagado para este negocio.',
    'gate_no_permission' => 'No tiene permiso para usar el agente de ventas.',
    'gate_no_ai'         => 'El agente de ventas no tiene un modelo de lenguaje configurado.',
    'gate_no_tables'     => 'El agente de ventas todavía no está listo: el sistema se está actualizando.',

    // --- orders ---

    // --- apply ---
    'apply_done'              => 'Pedido cargado a la cuenta.',
    'apply_not_found'         => 'Ese pedido ya no existe. Dícteselo de nuevo al agente.',
    'apply_not_open'          => 'Ese pedido ya se había cargado o se canceló.',
    'apply_expired'           => 'El pedido ha caducado porque pasó mucho tiempo sin usarlo. Dícteselo de nuevo al agente.',
    'apply_pending_questions' => 'Responda las preguntas del pedido antes de cargarlo.',
    'apply_empty'             => 'El pedido no tiene productos.',
    'apply_wrong_mode'        => 'El agente solo carga pedidos en modo venta.',
    'apply_wrong_account'     => 'Ese pedido se preparó para otra cuenta. Vuelva a esa cuenta para cargarlo, o cancélelo.',
    'apply_price_changed'     => 'Ha cambiado el precio de algún producto. Revise el pedido con los precios nuevos y apruébelo otra vez.',
    'apply_add_failed'        => 'No se ha podido cargar el pedido: algún producto ya no se puede vender. La cuenta ha quedado como estaba.',
    'apply_save_failed'       => 'No se ha podido guardar la cuenta, así que el pedido no se ha cargado. Vuelva a intentarlo.',
    'apply_already_applied'   => 'Ese pedido ya se había cargado a la cuenta.',
    'apply_stale_form'        => 'La pantalla estaba desactualizada y el pedido no se ha cargado. Apruébelo otra vez.',

    // --- controller ---

    // --- panel ---

    // --- voice ---
    'voice_too_long'  => 'La grabación es demasiado larga. Mantén el botón menos tiempo o escríbelo.',
    'voice_bad_audio' => 'No se pudo leer la grabación. Vuelve a intentarlo o escríbelo.',
    'voice_empty'     => 'No se entendió nada; vuelve a intentarlo o escríbelo.',

    // --- config ---
];
