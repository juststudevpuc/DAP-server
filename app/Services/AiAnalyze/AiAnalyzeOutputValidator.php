<?php

namespace App\Services\AiAnalyze;

use App\Exceptions\AiAnalyzeException;

class AiAnalyzeOutputValidator
{
    public const MODE_DISCUSS = 'discuss';

    public const MODE_ANALYZE = 'analyze_required';

    public const MODE_REQUIREMENT = 'generate_requirement';

    public const MODE_GENERATE = 'generate_prompt';

    public const MODES = [
        self::MODE_DISCUSS,
        self::MODE_ANALYZE,
        self::MODE_REQUIREMENT,
        self::MODE_GENERATE,
    ];

    private const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    private const PRIORITIES = ['low', 'medium', 'high', 'critical'];

    /**
     * Strictly validate and normalize the decoded LLM output.
     *
     * @param  array<int, string>  $allowedKnowledgeIds
     * @return array<string, mixed>
     */
    public function validate(string $mode, mixed $data, array $allowedKnowledgeIds = []): array
    {
        if (! is_array($data) || array_is_list($data)) {
            $this->fail();
        }

        $status = $data['status'] ?? null;
        if ($status === 'out_of_scope') {
            $this->assertKeys($data, ['status', 'message'], ['status', 'message']);
            if (! is_string($data['message']) || trim($data['message']) === '') {
                $this->fail();
            }

            return ['status' => 'out_of_scope', 'message' => $data['message']];
        }

        if ($status !== 'ok') {
            $this->fail();
        }

        return match ($mode) {
            self::MODE_DISCUSS => $this->validateDiscuss($data, $allowedKnowledgeIds),
            self::MODE_REQUIREMENT => $this->validateRequirement($data, $allowedKnowledgeIds),
            self::MODE_GENERATE => $this->validateGeneratePrompt($data, $allowedKnowledgeIds),
            default => $this->validateAnalyzeReport($data, $allowedKnowledgeIds),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $allowedKnowledgeIds
     * @return array<string, mixed>
     */
    private function validateDiscuss(array $data, array $allowedKnowledgeIds): array
    {
        $this->assertKeys(
            $data,
            ['status', 'answer'],
            ['status', 'answer', 'summary', 'clarifications', 'knowledge_ids'],
        );

        $this->assertNonEmptyString($data['answer']);

        $result = [
            'status' => 'ok',
            'answer' => $data['answer'],
            'clarifications' => [],
            'knowledge_ids' => [],
        ];

        if (array_key_exists('summary', $data)) {
            $this->assertNonEmptyString($data['summary']);
            $result['summary'] = $data['summary'];
        }

        if (array_key_exists('clarifications', $data)) {
            $this->assertStringList($data['clarifications'], nonEmpty: false);
            $result['clarifications'] = array_values($data['clarifications']);
        }

        if (array_key_exists('knowledge_ids', $data)) {
            $this->assertKnowledgeIds($data['knowledge_ids'], $allowedKnowledgeIds);
            $result['knowledge_ids'] = array_values($data['knowledge_ids']);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $allowedKnowledgeIds
     * @return array<string, mixed>
     */
    private function validateRequirement(array $data, array $allowedKnowledgeIds): array
    {
        $this->assertKeys(
            $data,
            ['status', 'summary', 'requirement', 'next_actions', 'text'],
            ['status', 'summary', 'requirement', 'next_actions', 'text'],
        );

        $this->assertNonEmptyString($data['summary']);
        $this->assertNonEmptyString($data['text']);
        $this->assertList($data['next_actions']);

        $requirement = $data['requirement'] ?? null;
        if (! is_array($requirement) || array_is_list($requirement)) {
            $this->fail();
        }

        $this->assertKeys(
            $requirement,
            [
                'title',
                'background',
                'objective',
                'scope',
                'functional_requirements',
                'non_functional_requirements',
                'acceptance_criteria',
                'assumptions',
                'open_questions',
                'priority',
                'knowledge_ids',
            ],
            [
                'title',
                'background',
                'objective',
                'scope',
                'functional_requirements',
                'non_functional_requirements',
                'acceptance_criteria',
                'assumptions',
                'open_questions',
                'priority',
                'knowledge_ids',
            ],
        );

        $this->assertNonEmptyString($requirement['title']);
        $this->assertNonEmptyString($requirement['background']);
        $this->assertNonEmptyString($requirement['objective']);
        $this->assertStringList($requirement['scope'], nonEmpty: true);
        $this->assertStringList($requirement['functional_requirements'], nonEmpty: true);
        $this->assertStringList($requirement['non_functional_requirements'], nonEmpty: false);
        $this->assertStringList($requirement['acceptance_criteria'], nonEmpty: true);
        $this->assertStringList($requirement['assumptions'], nonEmpty: false);
        $this->assertStringList($requirement['open_questions'], nonEmpty: false);

        if (! is_string($requirement['priority']) || ! in_array($requirement['priority'], self::PRIORITIES, true)) {
            $this->fail();
        }

        $this->assertKnowledgeIds($requirement['knowledge_ids'], $allowedKnowledgeIds);

        $nextActions = [];
        foreach ($data['next_actions'] as $action) {
            if (! is_array($action) || array_is_list($action)) {
                $this->fail();
            }
            $this->assertKeys($action, ['label', 'follow_up_prompt'], ['label', 'follow_up_prompt']);
            $this->assertNonEmptyString($action['label']);
            $this->assertNonEmptyString($action['follow_up_prompt']);
            $nextActions[] = [
                'label' => $action['label'],
                'follow_up_prompt' => $action['follow_up_prompt'],
            ];
        }

        return [
            'status' => 'ok',
            'summary' => $data['summary'],
            'requirement' => [
                'title' => $requirement['title'],
                'background' => $requirement['background'],
                'objective' => $requirement['objective'],
                'scope' => array_values($requirement['scope']),
                'functional_requirements' => array_values($requirement['functional_requirements']),
                'non_functional_requirements' => array_values($requirement['non_functional_requirements']),
                'acceptance_criteria' => array_values($requirement['acceptance_criteria']),
                'assumptions' => array_values($requirement['assumptions']),
                'open_questions' => array_values($requirement['open_questions']),
                'priority' => $requirement['priority'],
                'knowledge_ids' => array_values($requirement['knowledge_ids']),
            ],
            'next_actions' => $nextActions,
            'text' => $data['text'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $allowedPolicyIds
     * @return array<string, mixed>
     */
    private function validateAnalyzeReport(array $data, array $allowedPolicyIds): array
    {
        $this->assertKeys(
            $data,
            ['status', 'summary', 'issues', 'text'],
            ['status', 'summary', 'issues', 'observations', 'text'],
        );

        $this->assertNonEmptyString($data['summary'] ?? null);
        $this->assertNonEmptyString($data['text'] ?? null);
        $this->assertList($data['issues'] ?? null);

        $seenIds = [];
        $issues = [];
        foreach ($data['issues'] as $issue) {
            if (! is_array($issue) || array_is_list($issue)) {
                $this->fail();
            }
            $this->assertKeys(
                $issue,
                ['id', 'title', 'severity', 'policy_ids', 'affected', 'root_cause', 'solution', 'fix_snippet'],
                ['id', 'title', 'severity', 'policy_ids', 'affected', 'root_cause', 'solution', 'fix_snippet'],
            );

            $this->assertNonEmptyString($issue['id']);
            if (isset($seenIds[$issue['id']])) {
                $this->fail();
            }
            $seenIds[$issue['id']] = true;

            $this->assertNonEmptyString($issue['title']);
            if (! is_string($issue['severity']) || ! in_array($issue['severity'], self::SEVERITIES, true)) {
                $this->fail();
            }
            $this->assertNonEmptyString($issue['root_cause']);
            $this->assertNonEmptyString($issue['solution']);
            if (! is_string($issue['fix_snippet'])) {
                $this->fail();
            }

            $this->assertPolicyIds($issue['policy_ids'], $allowedPolicyIds);
            $this->assertStringList($issue['affected'], nonEmpty: true);

            $issues[] = [
                'id' => $issue['id'],
                'title' => $issue['title'],
                'severity' => $issue['severity'],
                'policy_ids' => array_values($issue['policy_ids']),
                'affected' => array_values($issue['affected']),
                'root_cause' => $issue['root_cause'],
                'solution' => $issue['solution'],
                'fix_snippet' => $issue['fix_snippet'],
            ];
        }

        $result = [
            'status' => 'ok',
            'summary' => $data['summary'],
            'issues' => $issues,
        ];

        if (array_key_exists('observations', $data)) {
            $this->assertStringList($data['observations'], nonEmpty: false);
            $result['observations'] = array_values($data['observations']);
        }

        $result['text'] = $data['text'];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $allowedPolicyIds
     * @return array<string, mixed>
     */
    private function validateGeneratePrompt(array $data, array $allowedPolicyIds): array
    {
        $this->assertKeys(
            $data,
            ['status', 'summary', 'prompt', 'next_actions', 'text'],
            ['status', 'summary', 'prompt', 'next_actions', 'text'],
        );

        $this->assertNonEmptyString($data['summary']);
        $this->assertNonEmptyString($data['text']);
        $this->assertList($data['next_actions']);
        if ($data['next_actions'] === []) {
            $this->fail();
        }

        $prompt = $data['prompt'] ?? null;
        if (! is_array($prompt) || array_is_list($prompt)) {
            $this->fail();
        }
        $this->assertKeys(
            $prompt,
            ['role', 'policy_lock', 'context', 'instructions', 'edge_cases', 'forbidden', 'acceptance_criteria', 'output_format'],
            ['role', 'policy_lock', 'context', 'instructions', 'edge_cases', 'forbidden', 'acceptance_criteria', 'output_format'],
        );

        $this->assertNonEmptyString($prompt['role']);
        $this->assertNonEmptyString($prompt['context']);
        $this->assertNonEmptyString($prompt['output_format']);
        $this->assertStringList($prompt['instructions'], nonEmpty: true);
        $this->assertStringList($prompt['edge_cases'], nonEmpty: false);
        $this->assertStringList($prompt['forbidden'], nonEmpty: false);
        $this->assertStringList($prompt['acceptance_criteria'], nonEmpty: true);
        $this->assertList($prompt['policy_lock']);
        if ($prompt['policy_lock'] === []) {
            $this->fail();
        }

        $policyLock = [];
        foreach ($prompt['policy_lock'] as $item) {
            if (! is_array($item) || array_is_list($item)) {
                $this->fail();
            }
            $this->assertKeys($item, ['policy_id', 'rule'], ['policy_id', 'rule']);
            $this->assertPolicyIds([$item['policy_id']], $allowedPolicyIds);
            $this->assertNonEmptyString($item['rule']);
            $policyLock[] = ['policy_id' => $item['policy_id'], 'rule' => $item['rule']];
        }

        $nextActions = [];
        foreach ($data['next_actions'] as $action) {
            if (! is_array($action) || array_is_list($action)) {
                $this->fail();
            }
            $this->assertKeys($action, ['label', 'follow_up_prompt'], ['label', 'follow_up_prompt']);
            $this->assertNonEmptyString($action['label']);
            $this->assertNonEmptyString($action['follow_up_prompt']);
            $nextActions[] = [
                'label' => $action['label'],
                'follow_up_prompt' => $action['follow_up_prompt'],
            ];
        }

        return [
            'status' => 'ok',
            'summary' => $data['summary'],
            'prompt' => [
                'role' => $prompt['role'],
                'policy_lock' => $policyLock,
                'context' => $prompt['context'],
                'instructions' => array_values($prompt['instructions']),
                'edge_cases' => array_values($prompt['edge_cases']),
                'forbidden' => array_values($prompt['forbidden']),
                'acceptance_criteria' => array_values($prompt['acceptance_criteria']),
                'output_format' => $prompt['output_format'],
            ],
            'next_actions' => $nextActions,
            'text' => $data['text'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $required
     * @param  array<int, string>  $allowed
     */
    private function assertKeys(array $data, array $required, array $allowed): void
    {
        foreach ($required as $key) {
            if (! array_key_exists($key, $data)) {
                $this->fail();
            }
        }

        foreach (array_keys($data) as $key) {
            if (! is_string($key) || ! in_array($key, $allowed, true)) {
                $this->fail();
            }
        }
    }

    /**
     * @param  array<int, string>  $allowedPolicyIds
     */
    private function assertPolicyIds(mixed $value, array $allowedPolicyIds): void
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            $this->fail();
        }

        foreach ($value as $policyId) {
            if (! is_string($policyId) || trim($policyId) === '') {
                $this->fail();
            }
            if (! in_array($policyId, $allowedPolicyIds, true)) {
                $this->fail();
            }
        }
    }

    /**
     * @param  array<int, string>  $allowedKnowledgeIds
     */
    private function assertKnowledgeIds(mixed $value, array $allowedKnowledgeIds): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->fail();
        }

        foreach ($value as $knowledgeId) {
            if (! is_string($knowledgeId) || trim($knowledgeId) === '') {
                $this->fail();
            }
            if (! in_array($knowledgeId, $allowedKnowledgeIds, true)) {
                $this->fail();
            }
        }
    }

    private function assertNonEmptyString(mixed $value): void
    {
        if (! is_string($value) || trim($value) === '') {
            $this->fail();
        }
    }

    private function assertList(mixed $value): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->fail();
        }
    }

    private function assertStringList(mixed $value, bool $nonEmpty): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->fail();
        }

        if ($nonEmpty && $value === []) {
            $this->fail();
        }

        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                $this->fail();
            }
        }
    }

    private function fail(): never
    {
        throw new AiAnalyzeException(
            'AI returned invalid JSON output.',
            422,
            'invalid_output'
        );
    }
}
