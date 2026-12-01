<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

/**
 * Собирает поток провайдера из готового текста ответа — в том же формате, что приходит от AITunnel.
 */
final class Sse
{
    /**
     * @param list<string|array{name: string, arguments: string}> $tools вызовы модели после текста
     */
    public static function of(string $text, int $pieceLength = 9, array $tools = []): string
    {
        $chunk = static fn (string $content, ?string $finish, array $extra = []): string => 'data: '.json_encode([
            'id' => 'chat-test', 'object' => 'chat.completion.chunk', 'created' => 1794821939, 'model' => 'test-model',
            'choices' => [['index' => 0, 'delta' => ['content' => $content, 'role' => 'assistant'], 'finish_reason' => $finish]],
        ] + $extra, \JSON_UNESCAPED_UNICODE)."\n\n";

        $out = '';
        foreach (mb_str_split($text, $pieceLength) as $piece) {
            $out .= $chunk($piece, null);
        }
        foreach ($tools as $index => $tool) {
            $name = \is_string($tool) ? $tool : $tool['name'];
            $arguments = \is_string($tool) ? '{}' : $tool['arguments'];
            // Вызов приходит частями, как у провайдера: сначала имя, потом аргументы.
            foreach ([['id' => 'call_'.$index, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '']], ['function' => ['arguments' => $arguments]]] as $part) {
                $out .= 'data: '.json_encode([
                    'id' => 'chat-test', 'object' => 'chat.completion.chunk', 'created' => 1794821939, 'model' => 'test-model',
                    'choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => $index] + $part]], 'finish_reason' => null]],
                ], \JSON_UNESCAPED_UNICODE)."\n\n";
            }
        }
        $out .= $chunk('', [] === $tools ? 'stop' : 'tool_calls', ['usage' => [
            'prompt_tokens' => 120, 'completion_tokens' => 40, 'total_tokens' => 160,
            'prompt_tokens_details' => ['cached_tokens' => 0], 'completion_tokens_details' => ['reasoning_tokens' => 0],
            'cost' => 0.01, 'cost_rub' => 0.01,
        ]]);

        return $out."data: [DONE]\n\n";
    }
}
