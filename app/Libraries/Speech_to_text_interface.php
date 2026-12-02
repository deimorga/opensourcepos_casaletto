<?php

namespace App\Libraries;

/**
 * Turns a recording into text for the sales agent. Voice is optional: when no driver is configured,
 * Services::sales_agent_speech_to_text() answers null and the panel has no microphone.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md section 4.
 */
interface Speech_to_text_interface
{
    /**
     * @param list<string> $hints nombres de la carta, como vocabulario preferente
     *
     * @return array{text:string, provider:string, ms:int}
     *
     * @throws Speech_to_text_exception mensaje ya redactado
     */
    public function transcribe(string $audio_path, string $mime, string $language, array $hints): array;
}
