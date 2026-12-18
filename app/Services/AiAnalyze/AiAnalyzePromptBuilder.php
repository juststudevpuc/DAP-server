<?php

namespace App\Services\AiAnalyze;

class AiAnalyzePromptBuilder
{
    public const TEMPLATE_PATH = 'src/ai/prompts/aiAnalyze.system.txt';

    /**
     * Replace the runtime placeholders in the Solve AI system prompt template.
     *
     * @param  array<int, array<string, mixed>>|string  $knowledgeChunks
     * @param  array<string, mixed>|string  $context
     */
    public static function buildSystemPrompt(
        string $userName,
        array|string $knowledgeChunks,
        array|string $context = [],
        string $companyName = 'CheckinMe',
    ): string {
        $template = file_get_contents(base_path(self::TEMPLATE_PATH));

        if ($template === false) {
            throw new \RuntimeException('Solve AI system prompt template could not be read.');
        }

        $replacements = [
            '{{USER_NAME}}' => $userName,
            '{{COMPANY_NAME}}' => $companyName,
            '{{KNOWLEDGE_CHUNKS}}' => self::encodeValue($knowledgeChunks),
            '{{CONTEXT}}' => self::encodeValue($context),
        ];

        // strtr performs a single pass, so placeholder-like text inside knowledge
        // content or context is never expanded again.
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
