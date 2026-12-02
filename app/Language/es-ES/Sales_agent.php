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
    // Lo que ve el vendedor de cada operación descartada. {0} es lo que se escuchó; {1}, el tope de líneas.
    'orders_unnamed'                 => 'ese producto',
    'orders_rejected_unknown_item'   => 'No encontré «{0}» en la carta.',
    'orders_rejected_not_orderable'  => '«{0}» no se puede vender ahora.',
    'orders_rejected_bad_line'       => 'No encontré esa línea en el pedido: revise «{0}».',
    'orders_rejected_bad_question'   => 'Esa pregunta ya no está en el pedido: revise «{0}».',
    'orders_rejected_bad_quantity'   => 'No entendí la cantidad de «{0}».',
    'orders_rejected_too_many_lines' => 'El pedido ya tiene el máximo ({1}) y no cabe «{0}».',
    'orders_rejected_malformed'      => 'No pude interpretar «{0}».',
    'orders_rejected_not_open'       => 'Ese pedido ya no está abierto.',
    'orders_total_unavailable'       => 'No se pudo calcular el total: revise el pedido.',
    'orders_unusual_quantity'        => 'Cantidad poco común: revísela.',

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
    'apply_changed'           => 'El pedido ha cambiado mientras lo revisaba: mírelo de nuevo antes de aprobar.',
    'apply_add_failed'        => 'No se ha podido cargar el pedido: algún producto ya no se puede vender. La cuenta ha quedado como estaba.',
    'apply_save_failed'       => 'No se ha podido guardar la cuenta, así que el pedido no se ha cargado. Vuelva a intentarlo.',
    'apply_already_applied'   => 'Ese pedido ya se había cargado a la cuenta.',
    'apply_stale_form'        => 'La pantalla estaba desactualizada y el pedido no se ha cargado. Apruébelo otra vez.',

    // --- controller ---
    'controller_disabled'      => 'El agente de ventas está apagado para este negocio.',
    'controller_no_permission' => 'No tienes permiso para usar el agente de ventas.',
    'controller_limit_reached' => 'El agente ha llegado al tope de mensajes de hoy. Sigue por la caja; mañana vuelve a estar disponible.',
    'controller_throttled'     => 'Estás enviando mensajes muy seguido. Espera un momento y vuelve a intentarlo.',
    'controller_unavailable'   => 'El agente no está disponible en este momento; sigue por la caja.',
    'controller_empty'         => 'Escribe o di el pedido antes de enviarlo.',
    'controller_too_long'      => 'El mensaje es demasiado largo. Envía el pedido en partes más cortas.',
    'controller_bad_audio'     => 'No se pudo leer la grabación. Vuelve a intentarlo o escríbelo.',
    'controller_wrong_mode'    => 'El agente solo prepara ventas: cambia la caja a Venta para usarlo.',
    'controller_not_found'     => 'Ya no hay un pedido abierto en esta caja. Dicta o escribe uno nuevo.',
    'controller_not_open'      => 'El pedido se está cargando o ya no está abierto.',
    'controller_rejected'      => 'No se ha podido hacer ese cambio. Revisa el pedido.',
    'controller_bad_quantity'  => 'La cantidad no es válida. Escríbela con números, por ejemplo 2 o 0,735.',

    // --- panel ---
    // {0} lo reemplaza el panel en el navegador; estos textos se leen sin argumentos.
    'panel_title'              => 'Agente de ventas',
    'panel_unusable'           => 'El agente solo arma ventas: no está disponible en devoluciones, presupuestos, órdenes de trabajo, facturas ni entregas de preventa.',
    'panel_text_label'         => 'Pedido para el agente',
    'panel_text_placeholder'   => 'Escribe el pedido y pulsa Enter, por ejemplo: dos hamburguesas clásicas y una limonada',
    'panel_send'               => 'Enviar',
    'panel_mic'                => 'Hablar (F9)',
    'panel_mic_title'          => 'Mantén pulsado este botón o la tecla F9 mientras hablas, y suelta al terminar.',
    'panel_recording'          => 'Escuchando… suelta para enviar',
    'panel_level'              => 'Nivel del micrófono',
    'panel_too_short'          => 'Ha sido muy corto: mantén pulsado mientras hablas.',
    'panel_mic_unavailable'    => 'El micrófono no está disponible o el navegador no ha dado permiso para usarlo. Puedes escribir el pedido.',
    'panel_busy'               => 'Procesando…',
    'panel_heard'              => 'Lo que entendí:',
    'panel_order_title'        => 'Pedido propuesto',
    'panel_item'               => 'Producto',
    'panel_price'              => 'Precio',
    'panel_quantity'           => 'Cantidad',
    'panel_quantity_of'        => 'Cantidad de {0}',
    'panel_remove'             => 'Quitar',
    'panel_remove_line'        => 'Quitar {0} del pedido',
    'panel_heard_line'         => 'Se entendió: {0}',
    'panel_unusual_quantity'   => 'Cantidad poco habitual: revísala.',
    'panel_price_changed'      => 'El precio ha cambiado: revísalo antes de aprobar.',
    'panel_choice'             => '¿Cuál «{0}»?',
    'panel_weight'             => '¿Cuánto pesa {0}?',
    'panel_weight_add'         => 'Añadir',
    'panel_skip'               => 'Omitir',
    'panel_not_found'          => 'No encontré «{0}».',
    'panel_dismiss'            => 'Descartar',
    'panel_no_lines'           => 'Todavía no hay productos en el pedido.',
    'panel_total'              => 'Total del pedido:',
    'panel_approve'            => 'Aprobar',
    'panel_cancel'             => 'Cancelar',
    'panel_other_account'      => 'Este pedido se armó para otra cuenta. Vuelve a esa cuenta para aprobarlo, o cancélalo.',
    'panel_other_account_name' => 'Cuenta del pedido:',
    'panel_cannot_approve'     => 'Todavía no se puede aprobar: revisa el pedido.',
    'panel_session_lost'       => 'Se ha cerrado la sesión o se ha perdido la conexión: recarga la página.',
    'panel_unavailable'        => 'El agente no está disponible; sigue por la caja.',

    // --- voice ---
    'voice_too_long'  => 'La grabación es demasiado larga. Mantén el botón menos tiempo o escríbelo.',
    'voice_bad_audio' => 'No se pudo leer la grabación. Vuelve a intentarlo o escríbelo.',
    'voice_empty'     => 'No se entendió nada; vuelve a intentarlo o escríbelo.',

    // --- config ---
    // Los textos de la pestaña de Configuración están en Config.php (sales_agent_*), como los de
    // comandas y preventas.
];
