<?php

namespace App\Services\AiAnalyze;

use App\Exceptions\AiAnalyzeException;
use App\Models\Project;
use App\Models\User;

class ProjectAccessService
{
    public function canAccess(User $user, Project $project): bool
    {
        if ((int) $project->owner_id === (int) $user->getKey()) {
            return true;
        }

        return $project->members()
            ->where('users.id', $user->getKey())
            ->exists();
    }

    /**
     * @throws AiAnalyzeException
     */
    public function ensureAccess(User $user, Project $project): void
    {
        if (! $this->canAccess($user, $project)) {
            throw new AiAnalyzeException(
                'You do not have access to this project.',
                403,
                'project_forbidden'
            );
        }
    }
}
