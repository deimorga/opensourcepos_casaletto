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
    'apply_expired'           => 'El pedido venció porque pasó mucho tiempo sin usarlo. Dícteselo de nuevo al agente.',
    'apply_pending_questions' => 'Responda las preguntas del pedido antes de cargarlo.',
    'apply_empty'             => 'El pedido no tiene productos.',
    'apply_wrong_mode'        => 'El agente solo carga pedidos en modo venta.',
    'apply_wrong_account'     => 'Ese pedido se armó para otra cuenta. Vuelva a esa cuenta para cargarlo, o cancélelo.',
    'apply_price_changed'     => 'Cambió el precio de algún producto. Revise el pedido con los precios nuevos y apruébelo otra vez.',
    'apply_changed'           => 'El pedido cambió mientras lo revisaba: mírelo de nuevo antes de aprobar.',
    'apply_add_failed'        => 'No se pudo cargar el pedido: algún producto ya no se puede vender. La cuenta quedó como estaba.',
    'apply_save_failed'       => 'No se pudo guardar la cuenta, así que el pedido no se cargó. Vuelva a intentarlo.',
    'apply_already_applied'   => 'Ese pedido ya se había cargado a la cuenta.',
    'apply_stale_form'        => 'La pantalla estaba desactualizada y el pedido no se cargó. Apruébelo otra vez.',

    // --- controller ---
    'controller_disabled'      => 'El agente de ventas está apagado para este negocio.',
    'controller_no_permission' => 'No tiene permiso para usar el agente de ventas.',
    'controller_limit_reached' => 'El agente llegó al tope de mensajes de hoy. Siga por la caja; mañana vuelve a estar disponible.',
    'controller_throttled'     => 'Está enviando mensajes muy seguido. Espere un momento y vuelva a intentarlo.',
    'controller_unavailable'   => 'El agente no está disponible en este momento; siga por la caja.',
    'controller_empty'         => 'Escriba o diga el pedido antes de enviarlo.',
    'controller_too_long'      => 'El mensaje es demasiado largo. Envíe el pedido en partes más cortas.',
    'controller_bad_audio'     => 'No se pudo leer la grabación. Vuelva a intentarlo o escríbalo.',
    'controller_wrong_mode'    => 'El agente solo arma ventas: cambie la caja a Venta para usarlo.',
    'controller_not_found'     => 'Ya no hay un pedido abierto en esta caja. Dicte o escriba uno nuevo.',
    'controller_not_open'      => 'El pedido se está cargando o ya no está abierto.',
    'controller_rejected'      => 'No se pudo hacer ese cambio. Revise el pedido.',
    'controller_bad_quantity'  => 'La cantidad no es válida. Escríbala con números, por ejemplo 2 o 0,735.',

    // --- panel ---
    // {0} lo reemplaza el panel en el navegador; estos textos se leen sin argumentos.
    'panel_title'              => 'Agente de ventas',
    'panel_unusable'           => 'El agente solo arma ventas: no está disponible en devoluciones, cotizaciones, órdenes de trabajo, facturas ni entregas de preventa.',
    'panel_text_label'         => 'Pedido para el agente',
    'panel_text_placeholder'   => 'Escriba el pedido y oprima Enter, por ejemplo: dos hamburguesas clásicas y una limonada',
    'panel_send'               => 'Enviar',
    'panel_mic'                => 'Hablar (F9)',
    'panel_mic_title'          => 'Mantenga presionado este botón o la tecla F9 mientras habla, y suelte al terminar.',
    'panel_recording'          => 'Escuchando… suelte para enviar',
    'panel_level'              => 'Nivel del micrófono',
    'panel_too_short'          => 'Fue muy corto: mantenga presionado mientras habla.',
    'panel_mic_unavailable'    => 'El micrófono no está disponible o el navegador no dio permiso para usarlo. Puede escribir el pedido.',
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
    'panel_unusual_quantity'   => 'Cantidad poco común: revísela.',
    'panel_price_changed'      => 'El precio cambió: revíselo antes de aprobar.',
    'panel_choice'             => '¿Cuál «{0}»?',
    'panel_weight'             => '¿Cuánto pesa {0}?',
    'panel_weight_add'         => 'Agregar',
    'panel_skip'               => 'Omitir',
    'panel_not_found'          => 'No encontré «{0}».',
    'panel_dismiss'            => 'Descartar',
    'panel_no_lines'           => 'Todavía no hay productos en el pedido.',
    'panel_total'              => 'Total del pedido:',
    'panel_approve'            => 'Aprobar',
    'panel_cancel'             => 'Cancelar',
    'panel_other_account'      => 'Este pedido se armó para otra cuenta. Vuelva a esa cuenta para aprobarlo, o cancélelo.',
    'panel_other_account_name' => 'Cuenta del pedido:',
    'panel_cannot_approve'     => 'Todavía no se puede aprobar: revise el pedido.',
    'panel_session_lost'       => 'Se cerró la sesión o se perdió la conexión: recargue la página.',
    'panel_unavailable'        => 'El agente no está disponible; siga por la caja.',

    // --- voice ---
    'voice_too_long'  => 'La grabación es demasiado larga. Mantenga el botón menos tiempo o escríbalo.',
    'voice_bad_audio' => 'No se pudo leer la grabación. Vuelva a intentarlo o escríbalo.',
    'voice_empty'     => 'No se entendió nada; vuelva a intentarlo o escríbalo.',

    // --- config ---
    // Los textos de la pestaña de Configuración están en Config.php (sales_agent_*), como los de
    // comandas y preventas.
];
