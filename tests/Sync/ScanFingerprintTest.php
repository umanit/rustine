<?php

declare(strict_types=1);

namespace Rustine\Tests\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rustine\Plan\PackageFix;
use Rustine\Sync\ScanFingerprint;
use Rustine\Tests\Apply\Support\Fixtures;
use Rustine\Trivy\Severity;

final class ScanFingerprintTest extends TestCase
{
    #[Test]
    public function theOrderOfTheFixesAndOfTheCvesHasNoEffect(): void
    {
        $a = Fixtures::fix('a');
        $b = Fixtures::fix('b');

        $this->assertSame(
            ScanFingerprint::of(Fixtures::plan($a, $b), 'x'),
            ScanFingerprint::of(Fixtures::plan($b, $a), 'x'),
        );
        $this->assertSame(
            ScanFingerprint::of(Fixtures::plan($this->withIds($a, ['CVE-1', 'CVE-2'])), 'x'),
            ScanFingerprint::of(Fixtures::plan($this->withIds($a, ['CVE-2', 'CVE-1'])), 'x'),
        );
    }

    #[Test]
    public function theSeverityOfAnIndividualCveHasNoEffectButTheHighestOneDoes(): void
    {
        $base = ScanFingerprint::of(Fixtures::plan(Fixtures::fix('a'), Fixtures::fix('b')), 'x');
        $lower = $this->withSeverity(Fixtures::fix('a'), Severity::Low);

        $this->assertSame($base, ScanFingerprint::of(Fixtures::plan($lower, Fixtures::fix('b')), 'x'));
        $this->assertNotSame(
            $base,
            ScanFingerprint::of(
                Fixtures::plan($this->withSeverity(Fixtures::fix('a'), Severity::Critical), Fixtures::fix('b')),
                'x',
            ),
        );
    }

    #[Test]
    public function aDifferentTargetOrContextGivesADifferentHash(): void
    {
        $plan = Fixtures::plan(Fixtures::fix());

        $this->assertNotSame(
            ScanFingerprint::of($plan, 'x'),
            ScanFingerprint::of(Fixtures::plan(Fixtures::fix(target: '4.26.0')), 'x'),
        );
        $this->assertNotSame(ScanFingerprint::of($plan, 'x'), ScanFingerprint::of($plan, 'y'));
    }

    #[Test]
    public function theDigestFollowsTheSettingsThatMatterAndTheVersion(): void
    {
        $base = ScanFingerprint::digest('1.0.0', ['verify' => 'final', 'locale' => 'en']);

        $this->assertSame($base, ScanFingerprint::digest('1.0.0', ['locale' => 'en', 'verify' => 'final']));
        $this->assertNotSame($base, ScanFingerprint::digest('1.0.1', ['verify' => 'final', 'locale' => 'en']));
        $this->assertNotSame($base, ScanFingerprint::digest('1.0.0', ['verify' => 'each', 'locale' => 'en']));
        $this->assertNotSame($base, ScanFingerprint::digest('1.0.0', ['verify' => 'final', 'locale' => 'fr']));
    }

    /**
     * @param list<string> $ids
     */
    private function withIds(PackageFix $fix, array $ids): PackageFix
    {
        return new PackageFix(
            $fix->ecosystem,
            $fix->packageName,
            $fix->installedVersion,
            $fix->status,
            $fix->targetVersion,
            $fix->severity,
            $fix->group,
            $fix->dependencyKind,
            $fix->dependencyChain,
            $fix->vulnerabilities,
            $ids,
            $fix->majorBumpIds,
            $fix->withoutFixIds,
        );
    }

    private function withSeverity(PackageFix $fix, Severity $severity): PackageFix
    {
        return new PackageFix(
            $fix->ecosystem,
            $fix->packageName,
            $fix->installedVersion,
            $fix->status,
            $fix->targetVersion,
            $severity,
            $fix->group,
            $fix->dependencyKind,
            $fix->dependencyChain,
            $fix->vulnerabilities,
            $fix->fixedIds,
            $fix->majorBumpIds,
            $fix->withoutFixIds,
        );
    }
}
