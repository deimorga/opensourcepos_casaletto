<?php

namespace App\Libraries;

use Normalizer;

/**
 * The simulated model: deterministic, no network, no key. Tests use it, and so does staging when
 * SALES_AGENT_AI_DRIVER=fake, so it has to behave plausibly in Spanish.
 *
 * It reads what the real model reads: the menu from the second system block and the new utterance
 * from the <dicho_ahora> tag of the user message (the tags Sales_agent_interpreter writes). It
 * understands:
 *  - several requests in one phrase, split on «y», commas, semicolons and line breaks;
 *  - a leading quantity, in digits ("2", "1.5") or as a word (un/una/uno ... diez);
 *  - words matched against the item names without caring about case or accents, plural «s»/«es»
 *    included: one item clearly ahead → add; a tie → ask_choice (at most 5); nothing → not_found;
 *  - «quita/quitar/quite/sin/elimina/borra <x>» → remove the order line whose name matches;
 *  - a bare number or ordinal («2», «la segunda») while a choice question is open → answer it with
 *    that candidate.
 * It does NOT understand set_quantity («que sean tres»), weights in words, «media docena», or an item
 * whose name itself contains «y» or a comma (the split cuts it in two).
 *
 * SALES_AGENT_FAKE_DELAY_MS makes it wait before answering (capped at 30 s), so infrastructure can see
 * a slow answer through the proxy and the panel waiting.
 */
class Ai_client_fake implements Ai_client_interface
{
    public const MAX_DELAY_MS   = 30000;
    public const MAX_CANDIDATES = 5;
    private const NUMBER_WORDS  = [
        'un'   => 1, 'una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5,
        'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10,
    ];
    private const ORDINALS = [
        'primera' => 1, 'primero' => 1, 'segunda' => 2, 'segundo' => 2, 'tercera' => 3, 'tercero' => 3,
        'cuarta'  => 4, 'cuarto' => 4, 'quinta' => 5, 'quinto' => 5,
    ];
    private const REMOVE_WORDS = ['quita', 'quitar', 'quite', 'quitale', 'sin', 'elimina', 'eliminar', 'borra', 'borrar'];
    private const STOP_WORDS   = [
        'a', 'al', 'con', 'de', 'del', 'el', 'en', 'la', 'las', 'lo', 'los', 'para', 'por', 'porfa',
        'favor', 'me', 'mas', 'y', 'e', 'o', 'otra', 'otro', 'tambien', 'dame', 'deme', 'quiero',
        'regalame', 'porfavor',
    ];

    public function complete(array $system, string $user, array $schema): array
    {
        $started = hrtime(true);
        $delay   = min(self::MAX_DELAY_MS, max(0, (int) env('SALES_AGENT_FAKE_DELAY_MS', '0')));

        if ($delay > 0) {
            usleep($delay * 1000);
        }

        $menu      = $this->parse_menu((string) ($system[1]['text'] ?? ''));
        $utterance = $this->between($user, Sales_agent_interpreter::TAG_UTTERANCE);
        $order     = $this->between($user, Sales_agent_interpreter::TAG_ORDER);

        $data = $this->interpret($menu, $this->parse_lines($order), $this->parse_choice_questions($order), $utterance);

        return [
            'data'          => $data,
            'stop_reason'   => 'end_turn',
            'model'         => 'fake',
            'input_tokens'  => 0,
            'cached_tokens' => 0,
            'output_tokens' => 0,
            'ms'            => (int) ((hrtime(true) - $started) / 1_000_000),
        ];
    }

    /**
     * @param list<array{item_id:int, name:string, words:list<string>}> $menu
     * @param list<array{line_id:int, name:string, words:list<string>}> $lines
     * @param list<array{question_id:int, candidates:list<int>}>        $questions
     */
    private function interpret(array $menu, array $lines, array $questions, string $utterance): array
    {
        $operations = [];
        $notes      = [];
        $whole      = $this->normalize($utterance);

        // «2» or «la segunda» while a choice is open answers it by position.
        $position = $this->position($whole);

        if ($position !== null && $questions !== []) {
            $question = $questions[0];

            if (isset($question['candidates'][$position - 1])) {
                return [
                    'operations' => [['op' => 'answer', 'question_id' => $question['question_id'], 'item_id' => $question['candidates'][$position - 1], 'quantity' => null]],
                    'message'    => '',
                ];
            }
        }

        // A decimal comma («1,5») is a number, not a separator.
        $utterance = (string) preg_replace('/(?<=\d),(?=\d)/u', '.', $utterance);

        foreach (preg_split('/\s*(?:,|;|\n|\by\b)\s*/iu', $utterance) ?: [] as $chunk) {
            $chunk = trim($chunk);

            if ($chunk === '') {
                continue;
            }

            $words = $this->words($chunk);

            if ($words === []) {
                continue;
            }

            if (in_array($words[0], self::REMOVE_WORDS, true)) {
                $target = $this->best($lines, array_slice($words, 1));

                if (count($target) === 1) {
                    $operations[] = ['op' => 'remove', 'line_id' => $target[0]['line_id']];
                } else {
                    $notes[] = 'No encontré «' . $chunk . '» en el pedido.';
                }

                continue;
            }

            $quantity = null;

            if (preg_match('/^\d+(?:\.\d+)?$/', $words[0]) === 1) {
                $quantity = array_shift($words);
            } elseif (isset(self::NUMBER_WORDS[$words[0]])) {
                $quantity = (string) self::NUMBER_WORDS[array_shift($words)];
            }

            $found = $this->best($menu, $words);

            if (count($found) === 1) {
                $operations[] = ['op' => 'add', 'item_id' => $found[0]['item_id'], 'quantity' => $quantity, 'heard' => $chunk];
            } elseif ($found !== []) {
                $operations[] = [
                    'op'                 => 'ask_choice',
                    'heard'              => $chunk,
                    'quantity'           => $quantity,
                    'candidate_item_ids' => array_column(array_slice($found, 0, self::MAX_CANDIDATES), 'item_id'),
                ];
            } else {
                $operations[] = ['op' => 'not_found', 'heard' => $chunk];
            }
        }

        return ['operations' => $operations, 'message' => implode(' ', $notes)];
    }

    /**
     * The entries with the most words in common with $words, or none when nothing matches. A tie is
     * a tie, even against an item whose whole name was said: «papas» asks between «Papas» and «Papas
     * criollas», as the real model is told to (never suppose).
     *
     * @param list<array{words:list<string>}> $entries
     * @param list<string>                    $words
     */
    private function best(array $entries, array $words): array
    {
        if ($words === []) {
            return [];
        }

        $top   = 0;
        $found = [];

        foreach ($entries as $entry) {
            $score = 0;

            foreach ($words as $word) {
                foreach ($entry['words'] as $name_word) {
                    if ($this->same_word($word, $name_word)) {
                        $score++;
                        break;
                    }
                }
            }

            if ($score === 0 || $score < $top) {
                continue;
            }

            if ($score > $top) {
                $top   = $score;
                $found = [];
            }

            $found[] = $entry;
        }

        return $found;
    }

    private function same_word(string $said, string $name): bool
    {
        if ($said === $name) {
            return true;
        }

        foreach (['s', 'es'] as $plural) {
            if ($said . $plural === $name || $name . $plural === $said) {
                return true;
            }
        }

        return false;
    }

    /**
     * A bare position: «2», «la 2», «la segunda», «el primero».
     */
    private function position(string $normalized): ?int
    {
        $words = array_values(array_diff(explode(' ', $normalized), ['la', 'el', 'lo', '']));

        if (count($words) !== 1) {
            return null;
        }

        if (preg_match('/^[1-9]$/', $words[0]) === 1) {
            return (int) $words[0];
        }

        return self::ORDINALS[$words[0]] ?? null;
    }

    /**
     * @return list<array{item_id:int, name:string, words:list<string>}>
     */
    private function parse_menu(string $block): array
    {
        $menu = [];

        foreach (explode("\n", $block) as $line) {
            $fields = explode('|', $line);

            if (count($fields) < 2 || preg_match('/^\d+$/', $fields[0]) !== 1) {
                continue;
            }

            $menu[] = ['item_id' => (int) $fields[0], 'name' => $fields[1], 'words' => $this->words($fields[1])];
        }

        return $menu;
    }

    /**
     * @return list<array{line_id:int, name:string, words:list<string>}>
     */
    private function parse_lines(string $order): array
    {
        preg_match_all('/^- line_id=(\d+) \| item_id=\d+ \| (.*) \| cantidad=.*$/mu', $order, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m): array => ['line_id' => (int) $m[1], 'name' => $m[2], 'words' => $this->words($m[2])], $matches);
    }

    /**
     * @return list<array{question_id:int, candidates:list<int>}>
     */
    private function parse_choice_questions(string $order): array
    {
        preg_match_all('/^- question_id=(\d+) \| choice \| .* \| candidatos=([\d,]+)$/mu', $order, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $m): array => ['question_id' => (int) $m[1], 'candidates' => array_map('intval', explode(',', $m[2]))], $matches);
    }

    private function between(string $text, string $tag): string
    {
        $open  = '<' . $tag . '>';
        $close = '</' . $tag . '>';
        $start = strpos($text, $open);
        $end   = strrpos($text, $close);

        if ($start === false || $end === false || $end < $start) {
            return '';
        }

        return trim(substr($text, $start + strlen($open), $end - $start - strlen($open)));
    }

    /**
     * The meaningful words of a text, normalized; numbers kept (they may be quantities).
     *
     * @return list<string>
     */
    private function words(string $text): array
    {
        $words = [];

        foreach (explode(' ', $this->normalize($text)) as $word) {
            if ($word !== '' && ! in_array($word, self::STOP_WORDS, true)) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * Lower case, no accents, letters, digits and the decimal point only, single spaces.
     */
    private function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $nfd  = class_exists(Normalizer::class) ? Normalizer::normalize($text, Normalizer::FORM_D) : false;

        if (is_string($nfd)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', $nfd);
        }

        $text = (string) preg_replace('/(?<=\d),(?=\d)/u', '.', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}.]+/u', ' ', $text);
        $text = (string) preg_replace('/(?<!\d)\.|\.(?!\d)/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
