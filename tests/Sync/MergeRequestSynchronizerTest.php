<?php

declare(strict_types=1);

namespace Rustine\Tests\Sync;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rustine\Apply\LockChange;
use Rustine\Apply\ToolingException;
use Rustine\Git\BranchPublisher;
use Rustine\Git\GitIdentity;
use Rustine\GitLab\MergeRequest;
use Rustine\I18n\TranslatorFactory;
use Rustine\Plan\GroupPlan;
use Rustine\Plan\PackageFixStatus;
use Rustine\Plan\SeverityGroup;
use Rustine\Progress\NullProgress;
use Rustine\Progress\Progress;
use Rustine\Report\MergeRequestRenderer;
use Rustine\Sync\MergeRequestSynchronizer;
use Rustine\Sync\NoteRenderer;
use Rustine\Sync\PlanAction;
use Rustine\Sync\PlanOutcome;
use Rustine\Sync\RunSummary;
use Rustine\Sync\SyncSettings;
use Rustine\Tests\Apply\Support\Fixtures;
use Rustine\Tests\Git\Support\GitSandbox;
use Rustine\Tests\Sync\Support\FakeGitLab;
use Rustine\Tests\Sync\Support\FakePlanApplier;
use Rustine\Trivy\Ecosystem;

final class MergeRequestSynchronizerTest extends TestCase
{
    private const string BRANCH = 'security/rustine-yarn-others';

    private GitSandbox $sandbox;

    private FakeGitLab $gitlab;

    private FakePlanApplier $applier;

    protected function setUp(): void
    {
        $this->sandbox = new GitSandbox();
        $this->gitlab = new FakeGitLab();
        $this->applier = new FakePlanApplier($this->sandbox->project);
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    #[Test]
    public function aFixOpensAMergeRequest(): void
    {
        $this->gitlab->users = ['alice' => 11];

        $outcome = $this->sync(
            settings: new SyncSettings(
                'main',
                ['security'],
                'severity::{severity}',
                ['alice', 'ghost'],
                ['alice'],
            ),
        );

        $this->assertSame(PlanAction::Created, $outcome->action);
        $this->assertSame('https://gitlab.example.com/mr/1', $outcome->mergeRequestUrl);
        $this->assertSame("lock v2\n", $this->sandbox->remoteFile(self::BRANCH, 'yarn.lock'));
        $created = $this->gitlab->lastCreated;
        $this->assertSame(self::BRANCH, $created?->sourceBranch);
        $this->assertSame('main', $created->targetBranch);
        $this->assertSame(['security', 'severity::medium'], $created->labels);
        $this->assertSame([11], $created->assigneeIds);
        $this->assertSame([11], $created->reviewerIds);
        $this->assertStringContainsString('GitLab user "ghost" not found', implode("\n", $outcome->messages));
        $this->assertSame(
            'main',
            trim($this->sandbox->exec(['git', 'branch', '--show-current'])),
            'the working tree is back where it was',
        );
    }

    #[Test]
    public function itTellsWhatItDoesWhileItWorks(): void
    {
        $progress = new class implements Progress {
            /** @var list<string> */
            public array $steps = [];

            public function step(string $message): void
            {
                $this->steps[] = $message;
            }
        };

        $this->sync(progress: $progress);

        $this->assertSame(
            [
                'Looking for an open merge request',
                'Fetching the default branch and the state of security/rustine-yarn-others',
                'Starting from the default branch',
                'Committing the fixes',
                'Opening the merge request',
            ],
            $progress->steps,
        );
    }

    #[Test]
    public function aSecondRunWithTheSameFixChangesNothing(): void
    {
        $this->sync();
        $pushed = $this->sandbox->remoteSha(self::BRANCH);
        $this->gitlab->writes = [];

        $outcome = $this->sync(settings: $this->forced());

        $this->assertSame(PlanAction::Unchanged, $outcome->action);
        $this->assertSame([], $this->gitlab->writes);
        $this->assertSame($pushed, $this->sandbox->remoteSha(self::BRANCH));
    }

    #[Test]
    public function aDifferentFixForcePushesRefreshesAndLeavesANote(): void
    {
        $this->sync();
        $this->applier->lock = "lock v3\n";

        $outcome = $this->sync(plan: Fixtures::plan(Fixtures::fix(target: '4.26.0')));

        $this->assertSame(PlanAction::Updated, $outcome->action);
        $this->assertSame("lock v3\n", $this->sandbox->remoteFile(self::BRANCH, 'yarn.lock'));
        $this->assertSame(['update 1', 'note 1'], array_slice($this->gitlab->writes, -2));
        $this->assertStringContainsString('rebuilt by a new Rustine run', $this->gitlab->notes[1][0]);
    }

    #[Test]
    public function theDefaultBranchMovingOnDoesNotRebuildTheBranchForTheSameFixes(): void
    {
        $this->sync();
        $pushed = $this->sandbox->remoteSha(self::BRANCH);
        $this->defaultBranchMovesOn();
        $this->gitlab->writes = [];

        $outcome = $this->sync(settings: $this->forced());

        $this->assertSame(PlanAction::Unchanged, $outcome->action);
        $this->assertSame([], $this->gitlab->writes, 'no note, no update');
        $this->assertSame($pushed, $this->sandbox->remoteSha(self::BRANCH), 'no force-push');
    }

    #[Test]
    public function aKeptBranchKeepsTheDescriptionThatDescribesIt(): void
    {
        $this->applier->lockChanges = [new LockChange('lodash', ['4.17.20'], ['4.17.21'])];
        $this->sync();
        $description = $this->gitlab->open[1]->description;
        $this->assertStringContainsString('`lodash`', $description);

        /*
         * The default branch moves on and the refresh now moves another package: the branch is kept, so is its
         * description.
         */
        $this->defaultBranchMovesOn();
        $this->applier->lockChanges = [new LockChange('left-pad', ['1.2.0'], ['1.3.0'])];
        $this->gitlab->writes = [];

        $outcome = $this->sync(settings: $this->forced());

        $this->assertSame(PlanAction::Unchanged, $outcome->action);
        $this->assertSame([], $this->gitlab->writes);
        $this->assertSame($description, $this->gitlab->open[1]->description);
    }

    #[Test]
    public function aMergeRequestInConflictIsRebuiltEvenForTheSameFixes(): void
    {
        $this->sync();
        $this->defaultBranchMovesOn();
        $mr = $this->gitlab->open[1];
        $this->gitlab->open[1] = new MergeRequest(
            $mr->iid,
            $mr->title,
            $mr->description,
            $mr->webUrl,
            $mr->sourceBranch,
            $mr->labels,
            true,
        );
        $pushed = $this->sandbox->remoteSha(self::BRANCH);

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Updated, $outcome->action);
        $this->assertNotSame($pushed, $this->sandbox->remoteSha(self::BRANCH));
    }

    #[Test]
    public function aMergeRequestWithoutFingerprintIsRebuilt(): void
    {
        $this->sync();
        $this->defaultBranchMovesOn();
        $mr = $this->gitlab->open[1];
        $this->gitlab->open[1] = new MergeRequest(
            $mr->iid,
            $mr->title,
            'Edited by hand',
            $mr->webUrl,
            $mr->sourceBranch,
            $mr->labels,
        );

        $this->assertSame(PlanAction::Updated, $this->sync()->action);
    }

    #[Test]
    public function outOfDateTextsAreRefreshedWithoutANote(): void
    {
        $this->sync();
        $this->gitlab->open[1] = new MergeRequest(
            1,
            'Edited title',
            'Edited by hand',
            'https://gitlab.example.com/mr/1',
            self::BRANCH,
            ['security', 'severity::high'],
        );
        $this->gitlab->writes = [];

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Refreshed, $outcome->action);
        $this->assertSame(['update 1'], $this->gitlab->writes);
        $this->assertSame(
            ['security', 'severity::medium'],
            $this->gitlab->open[1]->labels,
            'the stale severity label is swapped',
        );
        $this->assertSame($outcome->content?->title, $this->gitlab->open[1]->title);
    }

    #[Test]
    public function whenNothingWorksAnymoreTheOpenMergeRequestIsClosed(): void
    {
        $this->sync();
        $this->applier->succeed = false;

        $outcome = $this->sync(settings: $this->forced());

        $this->assertSame(PlanAction::Closed, $outcome->action);
        $this->assertSame([], $this->gitlab->open);
        $this->assertStringContainsString('closing this merge request', $this->gitlab->notes[1][0]);
        $this->assertTrue($outcome->needsManualAction(), 'the failed package is flagged for a human');
    }

    #[Test]
    public function aCleanScanClosesTheOpenMergeRequestOfTheGroup(): void
    {
        $this->gitlab->addExisting(self::BRANCH);

        $outcome = $this->sync(plan: new GroupPlan(Ecosystem::Yarn, SeverityGroup::Others, []));

        $this->assertSame(PlanAction::Closed, $outcome->action);
        $this->assertSame(['note 1', 'close 1'], $this->gitlab->writes);
        $this->assertFalse($outcome->needsManualAction());
        $this->assertSame(0, $this->applier->calls);
    }

    #[Test]
    public function aCleanScanWithoutMergeRequestDoesNothing(): void
    {
        $outcome = $this->sync(plan: new GroupPlan(Ecosystem::Yarn, SeverityGroup::Others, []));

        $this->assertSame(PlanAction::Clear, $outcome->action);
        $this->assertSame([], $this->gitlab->writes);
        $this->assertFalse($outcome->needsManualAction());
        $this->assertNull($this->sandbox->remoteSha(self::BRANCH));
    }

    #[Test]
    public function aGroupWithNothingFixableTouchesNeitherGitNorGitLab(): void
    {
        $plan = Fixtures::plan(Fixtures::fix(status: PackageFixStatus::MajorBumpRequired));

        $outcome = $this->sync(plan: $plan);

        $this->assertSame(PlanAction::NoFix, $outcome->action);
        $this->assertSame(0, $this->applier->calls);
        $this->assertSame([], $this->gitlab->writes);
        $this->assertNull($this->sandbox->remoteSha(self::BRANCH));
    }

    #[Test]
    public function aGroupWithNothingFixableClosesItsOpenMergeRequest(): void
    {
        $this->gitlab->addExisting(self::BRANCH);

        $outcome = $this->sync(plan: Fixtures::plan(Fixtures::fix(status: PackageFixStatus::NoFixAvailable)));

        $this->assertSame(PlanAction::Closed, $outcome->action);
        $this->assertSame(['note 1', 'close 1'], $this->gitlab->writes);
    }

    #[Test]
    public function aMergeRequestClosedByHandIsNotOpenedAgainForTheSameFixes(): void
    {
        $this->sync();
        $this->gitlab->closeByHand(1);
        $this->gitlab->writes = [];

        $outcome = $this->sync();

        $this->assertSame(PlanAction::SkippedClosed, $outcome->action);
        $this->assertFalse($outcome->needsManualAction());
        $this->assertSame([], $this->gitlab->writes);
        $this->assertStringContainsString('closed less than 30 days ago', $outcome->messages[0]);
    }

    #[Test]
    public function aMergeRequestClosedByHandIsOpenedAgainForDifferentFixes(): void
    {
        $this->sync();
        $this->gitlab->closeByHand(1);

        $outcome = $this->sync(plan: Fixtures::plan(Fixtures::fix(target: '4.26.0')));

        $this->assertSame(PlanAction::Created, $outcome->action);
    }

    #[Test]
    public function aGraceOfZeroDaysOpensANewMergeRequestAlways(): void
    {
        $this->sync();
        $this->gitlab->closeByHand(1);

        $outcome = $this->sync(settings: new SyncSettings('main', closedGraceDays: 0));

        $this->assertSame(PlanAction::Created, $outcome->action);
    }

    #[Test]
    public function aMergeRequestThatRustineClosedItselfDoesNotCountAsRefused(): void
    {
        $this->sync();
        // Nothing fixable anymore: Rustine closes it with its own note.
        $this->sync(plan: Fixtures::plan(Fixtures::fix(status: PackageFixStatus::NoFixAvailable)));
        $this->assertArrayHasKey(1, $this->gitlab->closed);

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Created, $outcome->action);
    }

    #[Test]
    public function theLimitOnlyPreventsNewMergeRequests(): void
    {
        $this->gitlab->addExisting('security/rustine-composer-others');
        $settings = new SyncSettings('main', ['security'], maxOpenMergeRequests: 1);

        $skipped = $this->sync(settings: $settings);

        $this->assertSame(PlanAction::SkippedLimit, $skipped->action);
        $this->assertTrue($skipped->needsManualAction());
        $this->assertSame(0, $this->applier->calls);
        $this->assertNull($this->sandbox->remoteSha(self::BRANCH));

        // Once the branch has its merge request, the limit no longer applies to it.
        $this->sync();
        $updated = $this->sync($settings);
        $this->assertContains($updated->action, [PlanAction::Created, PlanAction::SkippedUnchanged]);
    }

    #[Test]
    public function theLimitDoesNotBlockUpdatingAnExistingMergeRequest(): void
    {
        $this->sync();
        $this->applier->lock = "lock v3\n";

        $outcome = $this->sync(
            settings: new SyncSettings('main', ['security'], maxOpenMergeRequests: 1),
            plan: Fixtures::plan(Fixtures::fix(target: '4.26.0')),
        );

        $this->assertSame(PlanAction::Updated, $outcome->action);
    }

    #[Test]
    public function aBranchWithForeignCommitsIsLeftAloneAndTheNoteIsPostedOnce(): void
    {
        $this->sync();
        $other = $this->sandbox->otherClone();
        $this->sandbox->exec(['git', 'checkout', '--quiet', self::BRANCH], $other);
        file_put_contents($other . '/README.md', "human\n");
        $this->sandbox->exec(['git', 'commit', '--quiet', '-am', 'manual'], $other);
        $this->sandbox->exec(['git', 'push', '--quiet', 'origin', self::BRANCH], $other);

        $theirs = $this->sandbox->remoteSha(self::BRANCH);
        $this->applier->calls = 0;

        $first = $this->sync();
        $second = $this->sync();

        $this->assertSame(PlanAction::SkippedForeign, $first->action);
        $this->assertSame(PlanAction::SkippedForeign, $second->action);
        $this->assertTrue($first->needsManualAction());
        $this->assertSame($theirs, $this->sandbox->remoteSha(self::BRANCH));
        $this->assertSame(0, $this->applier->calls);
        $this->assertCount(1, $this->gitlab->notes[1], 'the same remark is not repeated');
        $this->assertStringContainsString('did not create', $this->gitlab->notes[1][0]);
    }

    #[Test]
    public function aFailedConsistencyCheckPushesNothing(): void
    {
        $this->applier->finalCheckError = 'lockfile would be modified';

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Failed, $outcome->action);
        $this->assertTrue($outcome->isFailure());
        $this->assertStringContainsString('lockfile would be modified', $outcome->messages[0]);
        $this->assertNull($this->sandbox->remoteSha(self::BRANCH));
        $this->assertSame("# lock v1\n", file_get_contents($this->sandbox->project . '/yarn.lock'));
        $this->assertSame('main', trim($this->sandbox->exec(['git', 'branch', '--show-current'])));
    }

    #[Test]
    public function aGitLabErrorIsReportedAndTheWorkingTreeRestored(): void
    {
        $this->gitlab->failOnCreate = true;

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Failed, $outcome->action);
        $this->assertStringContainsString('HTTP 500', $outcome->messages[0]);
        $this->assertSame('main', trim($this->sandbox->exec(['git', 'branch', '--show-current'])));
    }

    #[Test]
    public function aProjectErrorIsReportedAndTheWorkingTreeRestored(): void
    {
        $this->applier->throw = new ToolingException('Yarn is not available');

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Failed, $outcome->action);
        $this->assertSame('Yarn is not available', $outcome->messages[0]);
        $this->assertSame("# lock v1\n", file_get_contents($this->sandbox->project . '/yarn.lock'));
        $this->assertSame('main', trim($this->sandbox->exec(['git', 'branch', '--show-current'])));
        $this->assertNull($this->sandbox->remoteSha(self::BRANCH));
    }

    #[Test]
    public function textsAreWrittenInTheRequestedLanguage(): void
    {
        $outcome = $this->sync(locale: 'fr');

        $this->assertSame(
            'Sécurité : corriger les dépendances Yarn (sévérité moyenne, basse et inconnue)',
            $this->gitlab->lastCreated?->title,
        );
        $this->assertSame(PlanAction::Created, $outcome->action);
    }

    #[Test]
    public function anOpenMergeRequestFromTheSameScanIsLeftAloneWithoutReplayingAnything(): void
    {
        $this->sync();
        $pushed = $this->sandbox->remoteSha(self::BRANCH);
        $this->gitlab->writes = [];
        $this->applier->calls = 0;
        $steps = new class implements Progress {
            /** @var list<string> */
            public array $steps = [];

            public function step(string $message): void
            {
                $this->steps[] = $message;
            }
        };

        $outcome = $this->sync(progress: $steps);

        $this->assertSame(PlanAction::SkippedUnchanged, $outcome->action);
        $this->assertSame(0, $this->applier->calls);
        $this->assertSame([], $this->gitlab->writes);
        $this->assertNotContains('Starting from the default branch', $steps->steps);
        $this->assertSame($pushed, $this->sandbox->remoteSha(self::BRANCH));
        $this->assertSame($this->gitlab->open[1]->description, $outcome->content?->description);
        $this->assertFalse($outcome->needsManualAction());
    }

    #[Test]
    public function theAttentionItemsOfTheMergeRequestStillTriggerTheManualActionExitCode(): void
    {
        $this->sync();
        $this->gitlab->amend(1, $this->withMarker($this->gitlab->open[1]->description, 2, 0));

        $outcome = $this->sync();

        $this->assertSame(PlanAction::SkippedUnchanged, $outcome->action);
        $this->assertTrue($outcome->needsManualAction());
        $this->assertSame(RunSummary::EXIT_MANUAL_ACTION, new RunSummary([$outcome])->exitCode());
    }

    #[Test]
    public function aFailedFixIsRetriedAtTheNextRun(): void
    {
        $this->applier->succeed = false;
        $this->gitlab->addExisting(self::BRANCH);
        $this->sync(settings: $this->forced());
        $this->assertSame([], $this->gitlab->open, 'every fix failed: the merge request is closed');

        $this->applier->succeed = true;
        $this->sync();
        $this->applier->calls = 0;
        $this->gitlab->amend(2, $this->withMarker($this->gitlab->descriptionOf(2), 1, 1));

        $outcome = $this->sync();

        $this->assertSame(1, $this->applier->calls);
        $this->assertNotSame(PlanAction::SkippedUnchanged, $outcome->action);
    }

    #[Test]
    public function aDifferentScanIsReplayed(): void
    {
        $this->sync();
        $this->applier->calls = 0;

        $outcome = $this->sync(settings: new SyncSettings('main', configDigest: 'another'));

        $this->assertSame(1, $this->applier->calls);
        $this->assertNotSame(PlanAction::SkippedUnchanged, $outcome->action);
    }

    #[Test]
    public function aMergeRequestInConflictOrBeingCheckedIsNotSkipped(): void
    {
        foreach ([[true, null], [false, 'checking']] as [$conflicts, $status]) {
            $this->setUp();
            $this->sync();
            $this->gitlab->amend(1, hasConflicts: $conflicts, mergeStatus: $status);
            $this->applier->calls = 0;

            $outcome = $this->sync();

            $this->assertSame(1, $this->applier->calls);
            $this->assertNotSame(PlanAction::SkippedUnchanged, $outcome->action);
            $this->tearDown();
        }
    }

    #[Test]
    public function aMissingBranchOrAForeignOneIsNotSkipped(): void
    {
        $this->sync();
        $this->sandbox->exec(['git', 'push', '--quiet', 'origin', '--delete', self::BRANCH]);
        $this->applier->calls = 0;

        $outcome = $this->sync();

        $this->assertSame(1, $this->applier->calls, 'the branch is gone: rebuilt');
        $this->assertNotSame(PlanAction::SkippedUnchanged, $outcome->action);
    }

    #[Test]
    public function aMergeRequestWithoutScanLineIsRefreshedOnceWithoutANote(): void
    {
        $this->sync();
        $description = $this->gitlab->open[1]->description;
        $legacy = (string) preg_replace('/<!-- rustine:v1 scan=[^>]*-->\n/', '', $description);
        $this->assertNotSame($description, $legacy);
        $this->gitlab->amend(1, $legacy);
        $this->gitlab->writes = [];

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Refreshed, $outcome->action);
        $this->assertSame(['update 1'], $this->gitlab->writes);
        $this->assertNotNull(MergeRequestRenderer::scanMarkerOf($this->gitlab->open[1]->description));

        $this->gitlab->writes = [];
        $this->assertSame(PlanAction::SkippedUnchanged, $this->sync()->action);
        $this->assertSame([], $this->gitlab->writes);
    }

    #[Test]
    public function aNewScanWithTheSameResultUpdatesTheScanLineOfAKeptBranch(): void
    {
        $this->sync();

        $outcome = $this->sync(settings: new SyncSettings('main', configDigest: 'another'));

        $this->assertSame(PlanAction::Refreshed, $outcome->action);
        $this->assertSame([], $this->gitlab->notes);

        $this->assertSame(PlanAction::SkippedUnchanged, $this->sync(settings: new SyncSettings(
            'main',
            configDigest: 'another',
        ))->action);
    }

    #[Test]
    public function aLabelRemovedByHandIsPutBackWithoutReplaying(): void
    {
        $this->sync();
        $this->gitlab->amend(1, labels: []);
        $this->applier->calls = 0;
        $this->gitlab->writes = [];

        $outcome = $this->sync();

        $this->assertSame(PlanAction::Refreshed, $outcome->action);
        $this->assertSame(0, $this->applier->calls);
        $this->assertSame(['update 1'], $this->gitlab->writes);
        $this->assertSame(['security', 'severity::medium'], $this->gitlab->open[1]->labels);
    }

    #[Test]
    public function aMergeRequestClosedByHandFromTheSameScanIsNotReplayed(): void
    {
        $this->sync();
        $this->gitlab->closeByHand(1);
        $this->applier->calls = 0;

        $outcome = $this->sync();

        $this->assertSame(PlanAction::SkippedClosed, $outcome->action);
        $this->assertSame(0, $this->applier->calls);
    }

    #[Test]
    public function forceReplaysEverything(): void
    {
        $this->sync();
        $this->applier->calls = 0;

        $this->sync(settings: $this->forced());

        $this->assertSame(1, $this->applier->calls);

        $this->gitlab->closeByHand(1);
        $this->applier->calls = 0;

        $outcome = $this->sync(settings: $this->forced());

        $this->assertSame(1, $this->applier->calls, 'a merge request closed by hand is replayed too');
        $this->assertSame(PlanAction::SkippedClosed, $outcome->action, 'the same fixes are still refused');
    }

    private function withMarker(string $description, int $attention, int $failed): string
    {
        $scan = MergeRequestRenderer::scanMarkerOf($description)['scan'] ?? '';

        return MergeRequestRenderer::withScanMarker($description, $scan, $attention, $failed);
    }

    private function forced(): SyncSettings
    {
        return new SyncSettings('main', force: true);
    }

    private function defaultBranchMovesOn(): void
    {
        $other = $this->sandbox->otherClone();
        file_put_contents($other . '/CHANGELOG.md', "moved on\n");
        $this->sandbox->exec(['git', 'add', '.'], $other);
        $this->sandbox->exec(['git', 'commit', '--quiet', '-m', 'feat: something else'], $other);
        $this->sandbox->exec(['git', 'push', '--quiet', 'origin', 'HEAD:main'], $other);
    }

    private function sync(
        ?SyncSettings $settings = null,
        ?GroupPlan $plan = null,
        string $locale = 'en',
        ?Progress $progress = null,
    ): PlanOutcome {
        $translator = new TranslatorFactory()->create($locale);
        $synchronizer = new MergeRequestSynchronizer(
            $this->gitlab,
            new BranchPublisher($this->sandbox->git(), 'main', new GitIdentity('Rustine Bot', 'bot@example.com')),
            $this->applier,
            new MergeRequestRenderer($translator, 'test'),
            new NoteRenderer($translator),
            $settings ?? new SyncSettings('main'),
            $progress ?? new NullProgress(),
        );

        return $synchronizer->sync($plan ?? Fixtures::plan(Fixtures::fix()), Fixtures::report());
    }
}
