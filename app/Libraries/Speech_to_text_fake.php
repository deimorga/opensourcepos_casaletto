<?php

namespace App\Libraries;

/**
 * Simulated speech to text, for staging and tests. No network, no audio is read.
 *
 * Because it cannot understand a recording, it answers by convention:
 *  - if SALES_AGENT_FAKE_TRANSCRIPT is set, that text, verbatim. It lets the owner try exact-word
 *    approval in staging («aprobar», «cancelar») or any phrase for the interpreter;
 *  - otherwise a fixed Spanish phrase built from the first two menu names in $hints:
 *    «dos <hint1> y una <hint2>» (just «dos <hint1>» with one hint);
 *  - with no hints and no env transcript, '' (the controller then answers `empty`).
 *
 * SALES_AGENT_FAKE_DELAY_MS (integer, default 0, capped at 30000) makes it wait before answering, to
 * see the panel waiting and to measure a slow response through the proxy.
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md sections 3 and 4.
 */
class Speech_to_text_fake implements Speech_to_text_interface
{
    private const MAX_DELAY_MS = 30000;

    public function transcribe(string $audio_path, string $mime, string $language, array $hints): array
    {
        $start = microtime(true);

        $delay = min(self::MAX_DELAY_MS, max(0, (int) env('SALES_AGENT_FAKE_DELAY_MS', 0)));
        if ($delay > 0) {
            usleep($delay * 1000);
        }

        $forced = env('SALES_AGENT_FAKE_TRANSCRIPT', null);

        if ($forced !== null && $forced !== false && trim((string) $forced) !== '') {
            $text = (string) $forced;
        } else {
            $text = $this->phrase_from_hints($hints);
        }

        return [
            'text'     => $text,
            'provider' => 'fake',
            'ms'       => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * @param list<string> $hints
     */
    private function phrase_from_hints(array $hints): string
    {
        $names = array_values(array_filter(array_map(static fn ($h): string => trim((string) $h), $hints), static fn (string $h): bool => $h !== ''));

        if ($names === []) {
            return '';
        }

        if (count($names) === 1) {
            return 'dos ' . $names[0];
        }

        return 'dos ' . $names[0] . ' y una ' . $names[1];
    }
}
