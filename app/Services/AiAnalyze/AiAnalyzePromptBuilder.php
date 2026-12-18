<?php

namespace App\Services\AiAnalyze;

class AiAnalyzePromptBuilder
{
    public const TEMPLATE_PATH = 'src/ai/prompts/aiAnalyze.system.txt';

    /**
     * Replace the runtime placeholders in the AI Analyze system prompt template.
     *
     * @param  array<int, array<string, mixed>>|string  $policyChunks
     * @param  array<string, mixed>|string  $projectContext
     */
    public static function buildSystemPrompt(
        string $companyName,
        string|int $projectId,
        array|string $policyChunks,
        array|string $projectContext,
    ): string {
        $template = file_get_contents(base_path(self::TEMPLATE_PATH));

        if ($template === false) {
            throw new \RuntimeException('AI Analyze system prompt template could not be read.');
        }

        $replacements = [
            '{{COMPANY_NAME}}' => $companyName,
            '{{PROJECT_ID}}' => (string) $projectId,
            '{{RETRIEVED_POLICY_CHUNKS_WITH_IDS}}' => self::encodeValue($policyChunks),
            '{{PROJECT_CONTEXT}}' => self::encodeValue($projectContext),
        ];

        // strtr performs a single pass, so placeholder-like text inside policy
        // content or project context is never expanded again.
        return strtr($template, $replacements);
    }

    private static function encodeValue(array|string $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }
}
