<?php
/**
 * Redirect Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\queue\Queue;
use lindemannrock\redirectmanager\RedirectManager;
use lindemannrock\redirectmanager\services\BackupService;
use yii\queue\ExecEvent;

require dirname(__DIR__, 2) . '/bootstrap.php';

[, $directory, $boundary] = $argv;
$plugin = RedirectManager::getInstance();
$plugin->getSettings()->backupSchedule = 'daily';
$plugin->getSettings()->backupPath = '@storage/' . basename($directory);
$plugin->set('backup', new class($boundary) extends BackupService {
    public function __construct(private readonly string $boundary)
    {
        parent::__construct();
    }

    protected function moveLocalDirectory(string $source, string $destination): bool
    {
        if ($this->boundary === 'before-publication') {
            exit(75);
        }
        $published = parent::moveLocalDirectory($source, $destination);
        if ($this->boundary === 'after-publication') {
            exit(75);
        }
        if ($this->boundary === 'overlap') {
            echo "published\n";
            flush();
            fgets(STDIN);
        }
        return $published;
    }
});

$queue = Craft::$app->getQueue();
if (!$queue instanceof Queue) {
    throw new RuntimeException('A Craft database queue is required.');
}
$queue->on(Queue::EVENT_BEFORE_EXEC, static function(ExecEvent $event): void {
    echo "reserved {$event->id} {$event->attempt}\n";
    flush();
});
$queue->on(Queue::EVENT_AFTER_EXEC, static function(ExecEvent $event) use ($boundary): void {
    if ($event->error !== null) {
        throw $event->error;
    }
    if ($boundary === 'after-successor') {
        exit(75);
    }
});

// Bootstrap each worker before admission so bootstrap reconciliation cannot supply the successor.
echo "ready\n";
flush();
$id = trim((string)fgets(STDIN));
$row = (new Query())->from('{{%queue}}')->where(['id' => $id])->one();
if (!$row) {
    throw new RuntimeException('Missing scheduled queue row.');
}
$clock = max(time(), (int)$row['timePushed'] + (int)$row['delay'], (int)$row['timeUpdated'] + (int)$row['ttr'] + 2);
DateTimeHelper::pause(new DateTime('@' . $clock));
exit($queue->executeJob($id) ? 0 : 1);
