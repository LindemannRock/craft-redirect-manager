<?php
/**
 * Redirect Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\redirectmanager\tests\Integration;

use Craft;
use craft\db\Query;
use craft\helpers\FileHelper;
use lindemannrock\redirectmanager\jobs\CreateBackupJob;
use lindemannrock\redirectmanager\records\RedirectRecord;
use lindemannrock\redirectmanager\services\ScheduledBackupScheduler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Exercises database reservations in independent workers of the disposable Craft project.
 *
 * @since 5.43.0
 */
final class ScheduledBackupReplayTest extends TestCase
{
    #[DataProvider('workerBoundaries')]
    public function testReplayRecoversPublicationAndSchedulesTheFollowingOccurrence(string $boundary, bool $emptyOnReplay = false): void
    {
        $jobs = (new Query())->from('{{%queue}}')->where(['like', 'job', ScheduledBackupScheduler::RECURRING_OWNER]);
        self::assertFalse($jobs->exists());
        $directory = Craft::getAlias('@storage') . '/backup-replay-' . bin2hex(random_bytes(8));
        $workers = [];
        $redirect = new RedirectRecord([
            'sourceUrl' => '/owned-replay', 'sourceUrlParsed' => '/owned-replay', 'destinationUrl' => '/first',
            'matchType' => 'exact', 'redirectSrcMatch' => 'pathonly', 'statusCode' => 301, 'creationType' => 'manual',
        ]);
        try {
            self::assertTrue($redirect->save(false));
            foreach ([$boundary, 'replay', 'next'] as $mode) {
                $input = new InputStream();
                $worker = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Project/backup-worker.php', $directory, $mode]);
                $workers[] = [$worker, $input];
                $worker->setInput($input);
                $worker->start();
                $this->awaitOutput($worker, "ready\n");
            }

            // Deliver an overdue daily occurrence. Its successor comes from the production scheduler.
            $job = new CreateBackupJob([
                'reason' => 'scheduled',
                'reschedule' => true,
                'recurringOwner' => ScheduledBackupScheduler::RECURRING_OWNER,
                'schedule' => 'daily',
                'targetTimestamp' => (new \DateTimeImmutable('yesterday midnight'))->getTimestamp(),
                'nextRunTime' => 'yesterday',
            ]);
            $id = Craft::$app->getQueue()->push($job);
            [$first, $firstInput] = $workers[0];
            [$replay, $replayInput] = $workers[1];
            [$next, $nextInput] = $workers[2];
            $firstInput->write("$id\n");
            if ($boundary === 'overlap') {
                $this->awaitOutput($first, "published\n");
            } else {
                self::assertSame(75, $first->wait(), $first->getErrorOutput());
            }

            $snapshot = $this->snapshots($directory, $boundary === 'before-publication' ? [] : ['/first']);
            self::assertSame($boundary === 'after-successor' ? 1 : 0, (int)(clone $jobs)->andWhere(['timeUpdated' => null])->count());
            if ($emptyOnReplay) {
                self::assertCount($boundary === 'before-publication' ? 1 : 0, glob($directory . '/scheduled/.*.staging-*', GLOB_ONLYDIR));
                self::assertSame(1, $redirect->delete());
                self::assertFalse(RedirectRecord::find()->exists());
            } else {
                $redirect->destinationUrl = '/second';
                self::assertTrue($redirect->save(false));
            }
            $replayInput->write("$id\n");
            if ($boundary === 'overlap') {
                $this->awaitOutput($replay, "reserved $id 2\n");
                $firstInput->write("continue\n");
                self::assertSame(0, $first->wait(), $first->getErrorOutput());
            }
            self::assertSame(0, $replay->wait(), $replay->getErrorOutput());
            self::assertStringContainsString("reserved $id 2\n", $replay->getOutput());
            $destinations = $boundary === 'before-publication' ? [] : ['/first'];
            if ($destinations === [] && !$emptyOnReplay) {
                $destinations[] = '/second';
            }
            $after = $this->snapshots($directory, $destinations);
            if ($snapshot !== []) {
                self::assertSame($snapshot, $after);
            }
            self::assertSame([], glob($directory . '/scheduled/.*.staging-*'));
            $pending = $jobs->all();
            self::assertCount(1, $pending);
            self::assertNull($pending[0]['timeUpdated']);
            self::assertSame(0, (int)$pending[0]['fail']);
            $nextJob = Craft::$app->getQueue()->serializer->unserialize($pending[0]['job']);
            self::assertInstanceOf(CreateBackupJob::class, $nextJob);
            self::assertGreaterThan($job->targetTimestamp, $nextJob->targetTimestamp);

            $nextInput->write($pending[0]['id'] . "\n");
            self::assertSame(0, $next->wait(), $next->getErrorOutput());
            if (!$emptyOnReplay) {
                $destinations[] = '/second';
            }
            $this->snapshots($directory, $destinations);
            self::assertSame(1, (int)(clone $jobs)->andWhere(['fail' => false, 'timeUpdated' => null])->count());
        } finally {
            foreach ($workers as [$worker, $input]) {
                $worker->stop(0);
                $input->close();
            }
            // This disposable database had no recurring backup rows at entry.
            Craft::$app->getDb()->createCommand()->delete('{{%queue}}', ['id' => $jobs->select('id')->column()])->execute();
            if (!$redirect->isNewRecord) {
                $redirect->delete();
            }
            FileHelper::removeDirectory($directory);
        }
    }

    public static function workerBoundaries(): iterable
    {
        foreach (['before-publication', 'after-publication', 'after-successor', 'overlap'] as $boundary) {
            yield $boundary => [$boundary];
        }
        yield 'last redirect deleted before publication replay' => ['before-publication', true];
        yield 'last redirect deleted after publication' => ['after-publication', true];
    }

    private function awaitOutput(Process $worker, string $message): void
    {
        self::assertTrue($worker->waitUntil(static fn(string $type, string $output): bool => str_contains($output, $message)), $worker->getErrorOutput());
    }

    /** @param list<string> $destinations @return array<string, string> */
    private function snapshots(string $directory, array $destinations): array
    {
        $backups = glob($directory . '/scheduled/*', GLOB_ONLYDIR);
        self::assertCount(count($destinations), $backups);
        $hashes = [];
        foreach ($backups as $index => $backup) {
            self::assertSame([$backup . '/metadata.json', $backup . '/redirects.json'], glob($backup . '/*'));
            $metadata = (string)file_get_contents($backup . '/metadata.json');
            $contents = (string)file_get_contents($backup . '/redirects.json');
            $details = json_decode($metadata, true, flags: JSON_THROW_ON_ERROR);
            $rows = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['/owned-replay' => $destinations[$index]], array_column($rows, 'destinationUrl', 'sourceUrl'));
            self::assertSame(1, $details['redirectCount']);
            self::assertSame('scheduled', $details['reason']);
            self::assertSame(hash('sha256', $contents), $details['checksum']);
            $hashes[$backup] = hash('sha256', $metadata . $contents);
        }
        return $hashes;
    }
}
