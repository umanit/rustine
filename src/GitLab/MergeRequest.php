<?php

declare(strict_types=1);

namespace Rustine\GitLab;

final readonly class MergeRequest
{
    /**
     * @param list<string> $labels
     */
    public function __construct(
        public int $iid,
        public string $title,
        public string $description,
        public string $webUrl,
        public string $sourceBranch,
        public array $labels,
        public bool $hasConflicts = false,
        public ?string $mergeStatus = null,
    ) {
    }

    /**
     * GitLab computes conflicts asynchronously: while it does, `hasConflicts` cannot be trusted.
     */
    public function isMergeStatusPending(): bool
    {
        return \in_array($this->mergeStatus, ['checking', 'unchecked', 'preparing'], true);
    }
}
