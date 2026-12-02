<?php

namespace App\Libraries;

/**
 * The language model behind the sales agent, as the interpreter sees it: one call, one structured
 * answer. The real client (Ai_client_claude) and the simulated one (Ai_client_fake) implement it;
 * tests inject their own through Services::injectMock('sales_agent_ai_client', ...).
 *
 * See docs/Tecnico/agente-de-ventas-contratos.md section 4.
 */
interface Ai_client_interface
{
    /**
     * Una llamada, una respuesta estructurada.
     *
     * @param list<array{text:string, cache:bool}> $system bloques de sistema, en orden
     * @param array                                $schema esquema JSON de la salida
     *
     * @return array{data:?array, stop_reason:string, model:string, input_tokens:int, cached_tokens:int, output_tokens:int, ms:int}
     *                                                                                                                              data es null cuando stop_reason no es 'end_turn'
     *
     * @throws Ai_client_exception red, autenticación, tiempo agotado; el mensaje ya viene redactado
     */
    public function complete(array $system, string $user, array $schema): array;
}
