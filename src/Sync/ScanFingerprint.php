<?php

declare(strict_types=1);

namespace Rustine\Sync;

use Rustine\Plan\GroupPlan;
use Rustine\Plan\PackageFix;
use Rustine\Trivy\Severity;

/**
 * Hash of what a run starts from: the plan of a group (before anything is applied) and the settings that shape the
 * result or the texts of the merge request. Two runs with the same hash would do the same work, so the second one can
 * be skipped when the open merge request carries the hash of the first.
 */
final class ScanFingerprint
{
    private const int LENGTH = 16;

    /**
     * Hash of the settings that influence the result or the texts of a merge request.
     *
     * @param array<string, bool|int|string|list<string>|null> $settings
     */
    public static function digest(string $rustineVersion, array $settings): string
    {
        ksort($settings);

        return self::hash($rustineVersion . "\n" . json_encode($settings, \JSON_THROW_ON_ERROR));
    }

    /**
     * Severity and titles of the CVEs are left out on purpose: Trivy re-rates them without changing the fix. Only the
     * highest severity of the group is kept, because it decides the label of the merge request.
     */
    public static function of(GroupPlan $plan, string $digest): string
    {
        $highest = null;
        $lines = [];

        foreach ($plan->fixes as $fix) {
            $highest = $highest instanceof Severity ? Severity::max($highest, $fix->severity) : $fix->severity;
            $lines[] = self::line($fix);
        }

        sort($lines);

        return self::hash($digest . "\n" . ($highest->value ?? '') . "\n" . implode("\n", $lines));
    }

    private static function line(PackageFix $fix): string
    {
        $fixed = $fix->fixedIds;
        sort($fixed);
        $withoutFix = $fix->withoutFixIds;
        sort($withoutFix);
        $majors = [];

        foreach ($fix->majorBumpIds as $id => $version) {
            $majors[] = $id . '=' . $version;
        }

        sort($majors);

        return implode('|', [
            $fix->ecosystem->value,
            $fix->packageName,
            $fix->installedVersion,
            $fix->status->value,
            $fix->targetVersion ?? '',
            $fix->dependencyKind->value,
            implode(',', $fixed),
            implode(',', $majors),
            implode(',', $withoutFix),
        ]);
    }

    private static function hash(string $data): string
    {
        return substr(hash('sha256', $data), 0, self::LENGTH);
    }
}
