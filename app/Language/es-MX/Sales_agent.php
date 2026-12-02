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

    // --- controller ---

    // --- panel ---

    // --- voice ---
    'voice_too_long'  => 'La grabación es demasiado larga. Mantenga el botón menos tiempo o escríbalo.',
    'voice_bad_audio' => 'No se pudo leer la grabación. Vuelva a intentarlo o escríbalo.',
    'voice_empty'     => 'No se entendió nada; vuelva a intentarlo o escríbalo.',

    // --- config ---
];
