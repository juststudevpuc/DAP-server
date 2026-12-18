<?php

namespace App\Services\AiAnalyze;

use App\Models\PolicyChunk;
use App\Models\Project;

class PolicyRetriever
{
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'that', 'this', 'from', 'into', 'your', 'you',
        'are', 'was', 'were', 'will', 'shall', 'should', 'must', 'can', 'could',
        'have', 'has', 'had', 'not', 'but', 'all', 'any', 'our', 'their', 'they',
        'them', 'its', 'it', 'is', 'be', 'been', 'being', 'to', 'of', 'in', 'on',
        'at', 'by', 'as', 'or', 'an', 'a', 'we', 'us', 'i', 'please', 'add', 'new',
    ];

    public function retrieve(?Project $project, string $query): PolicyRetrievalResult
    {
        $threshold = (float) config('services.ai_analyze.retrieval_confidence_threshold', 0.25);
        $limit = max(1, (int) config('services.ai_analyze.max_policy_chunks', 8));

        $chunks = PolicyChunk::query()
            ->where(function ($builder) use ($project): void {
                $builder->whereNull('project_id');

                if ($project instanceof Project) {
                    $builder->orWhere('project_id', $project->getKey());
                }
            })
            ->orderByDesc('id')
            ->get();

        if ($chunks->isEmpty()) {
            return new PolicyRetrievalResult([], 0.0, $threshold);
        }

        $queryTokens = $this->tokens($query);
        if ($queryTokens === []) {
            return new PolicyRetrievalResult([], 0.0, $threshold);
        }

        $queryTokenCount = count($queryTokens);
        $scored = [];

        foreach ($chunks as $chunk) {
            $haystack = implode(' ', array_filter([
                (string) $chunk->policy_id,
                (string) ($chunk->title ?? ''),
                (string) $chunk->content,
                implode(' ', array_map('strval', (array) ($chunk->keywords ?? []))),
            ]));

            $haystackTokens = array_flip($this->tokens($haystack));
            $matched = 0;
            foreach ($queryTokens as $token) {
                if (isset($haystackTokens[$token])) {
                    $matched++;
                }
            }

            if ($matched === 0) {
                continue;
            }

            $scored[] = [
                'score' => $matched / $queryTokenCount,
                'chunk' => [
                    'id' => $chunk->getKey(),
                    'policy_id' => (string) $chunk->policy_id,
                    'title' => $chunk->title,
                    'content' => (string) $chunk->content,
                    'version' => $chunk->version,
                ],
            ];
        }

        if ($scored === []) {
            return new PolicyRetrievalResult([], 0.0, $threshold);
        }

        usort($scored, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score']
                ?: strcmp($a['chunk']['policy_id'], $b['chunk']['policy_id']);
        });

        $confidence = round((float) $scored[0]['score'], 4);
        $top = array_slice($scored, 0, $limit);

        return new PolicyRetrievalResult(
            array_map(static fn (array $entry): array => $entry['chunk'], $top),
            $confidence,
            $threshold,
        );
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        preg_match_all('/[\p{L}\p{N}_-]+/u', $text, $matches);

        $tokens = [];
        foreach ($matches[0] ?? [] as $token) {
            if (mb_strlen($token) < 3 || in_array($token, self::STOPWORDS, true)) {
                continue;
            }

            // Use a short ASCII prefix as a lightweight stem so inflections such
            // as "encryption" and "encrypted" match the same policy token.
            if (preg_match('/^[a-z0-9_-]+$/', $token) === 1 && strlen($token) > 6) {
                $token = substr($token, 0, 6);
            }

            $tokens[$token] = true;
        }

        return array_keys($tokens);
    }
}
