<?php

namespace App\Services;

use Anthropic\Client;
use RuntimeException;

/**
 * The AI follow-up agent's brain: one Claude call per reply (config/sms_ai.php: model, effort), answering in JSON
 * that fits the decision schema. The standing instructions are cached, so each call pays mostly for the conversation.
 */
class ClaudeSmsBrain implements SmsAiBrain
{
    public function decide(string $system, string $context, array $schema): array
    {
        $key = config('services.anthropic.key');
        if (! $key) {
            throw new RuntimeException('No Claude API key (ANTHROPIC_API_KEY).');
        }

        $model = (string) config('sms_ai.model');
        $message = (new Client(apiKey: $key))->messages->create(
            maxTokens: (int) config('sms_ai.max_tokens'),
            messages: [['role' => 'user', 'content' => $context]],
            model: $model,
            outputConfig: [
                'effort' => (string) config('sms_ai.effort'),
                'format' => ['type' => 'json_schema', 'schema' => $schema],
            ],
            system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
        );

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Claude declined to answer this reply.');
        }

        $decision = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $decision = json_decode($block->text, true);
                break;
            }
        }

        if (! is_array($decision)) {
            throw new RuntimeException('Claude\'s answer was not readable ('.$message->stopReason.').');
        }

        return [
            'decision' => $decision,
            'model' => $model,
            // Billed like full-price input: cache writes cost 1.25x, cache reads 0.1x.
            'input_tokens' => (int) round($message->usage->inputTokens + 1.25 * (int) $message->usage->cacheCreationInputTokens + 0.1 * (int) $message->usage->cacheReadInputTokens),
            'output_tokens' => $message->usage->outputTokens,
        ];
    }
}
