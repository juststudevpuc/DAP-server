<?php

namespace App\Services\AiAnalyze;

class PolicyRetrievalResult
{
    /**
     * @param  array<int, array<string, mixed>>  $chunks
     */
    public function __construct(
        public readonly array $chunks,
        public readonly float $confidence,
        public readonly float $threshold,
    ) {}

    public function hasPolicySupport(): bool
    {
        return $this->chunks !== [] && $this->confidence >= $this->threshold;
    }

    /**
     * @return array<int, array{policy_id: string, title: ?string, content: string, version: ?string}>
     */
    public function toPromptArray(): array
    {
        return array_map(static fn (array $chunk): array => [
            'policy_id' => (string) $chunk['policy_id'],
            'title' => $chunk['title'] ?? null,
            'content' => (string) $chunk['content'],
            'version' => $chunk['version'] ?? null,
        ], $this->chunks);
    }

    /**
     * @return array<int, string>
     */
    public function policyIds(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $chunk): string => (string) $chunk['policy_id'],
            $this->chunks
        )));
    }
}
