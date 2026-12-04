<?php

namespace App\Services;

/**
 * What reads a customer's reply and decides the answer for the AI follow-up agent (SmsAiAgent). ClaudeSmsBrain asks
 * Claude; tests bind a fake.
 */
interface SmsAiBrain
{
    /**
     * @param  string  $system  the agent's standing instructions (the same every call, so it is cached)
     * @param  string  $context  this conversation: the customer, products, notes and texts so far
     * @param  array<string, mixed>  $schema  JSON schema of the decision
     * @return array{decision: array<string, mixed>, model: string, input_tokens: int, output_tokens: int}
     */
    public function decide(string $system, string $context, array $schema): array;
}
