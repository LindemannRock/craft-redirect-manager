<?php
/**
 * LindemannRock Redirect Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\redirectmanager\tests\Integration;

use Craft;
use craft\web\Response;
use lindemannrock\redirectmanager\controllers\AnalyticsController;
use lindemannrock\redirectmanager\controllers\ImportExportController;
use lindemannrock\redirectmanager\records\AnalyticsRecord;
use lindemannrock\redirectmanager\RedirectManager;
use lindemannrock\redirectmanager\tests\Support\StubConsoleRequest;
use lindemannrock\redirectmanager\tests\Support\StubCpUser;
use lindemannrock\redirectmanager\tests\TestCase;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/**
 * Pins analytics export scoping and the enriched bot/system metadata fields.
 *
 * @since 5.32.0
 */
final class AnalyticsExportDataTest extends TestCase
{
    public function testAnalyticsExportIncludesEnrichedRequestAndAgentFields(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record = $this->seedAnalyticsRecord($siteId);

        $rows = RedirectManager::$plugin->analytics->getExportData($siteId, [(int)$record->id]);

        self::assertCount(1, $rows);
        self::assertSame('system', $rows[0]['requestType']);
        self::assertSame('system', $rows[0]['trafficType']);
        self::assertSame('Yes', $rows[0]['isSystemAgent']);
        self::assertSame('Yes', $rows[0]['isRobot']);
        self::assertSame('system', $rows[0]['deviceType']);
        self::assertSame('CacheBot', $rows[0]['browser']);
        self::assertSame('1.0', $rows[0]['browserVersion']);
        self::assertSame('ServiceEngine', $rows[0]['browserEngine']);
        self::assertSame($this->analyticsTableHasColumn('language') ? 'en' : '', $rows[0]['language']);
        self::assertSame('Cache Manager', $rows[0]['botName']);
        self::assertSame('Service Agent', $rows[0]['botCategory']);
        self::assertSame('LindemannRock', $rows[0]['botProducerName']);
        self::assertSame('CacheManager/1.0', $rows[0]['userAgent']);
    }

    public function testWorkbooksKeepVersionsAndFlagsDistinctFromHitCounts(): void
    {
        $app = Craft::$app;
        $record = $this->seedAnalyticsRecord((int)$app->getSites()->getPrimarySite()->id);
        $rule = $this->seedRedirect(['hitCount' => 4, 'priority' => 7, 'enabled' => false]);
        $request = $app->getRequest();
        $response = $app->getResponse();
        $user = $app->getUser();
        try {
            $app->set('user', new StubCpUser(admin: true));
            $app->getSites()->refreshSites();
            $app->set('response', new Response());
            $app->set('request', new StubConsoleRequest([
                'format' => 'excel',
                'analyticIds' => json_encode([$record->id]),
                'redirectIds' => json_encode([$rule->id]),
            ]));
            $analytics = new AnalyticsController('analytics', RedirectManager::$plugin);
            $row = $this->workbookRow($analytics->actionExport()->content);
            self::assertSame($record->url, $row[0]);
            self::assertSame(4, $row[3]);
            self::assertSame('1.0', $row[12]);

            $rules = new ImportExportController('import-export', RedirectManager::$plugin);
            $row = $this->workbookRow($rules->actionExport()->content);
            self::assertSame($rule->sourceUrl, $row[0]);
            self::assertSame(7, $row[6]);
            self::assertSame('0', $row[7]);
            self::assertSame(4, $row[8]);
        } finally {
            $app->set('request', $request);
            $app->set('response', $response);
            $app->set('user', $user);
            $app->getSites()->refreshSites();
        }
    }

    private function workbookRow(string $bytes): array
    {
        $path = $this->createTrackedTempDirectory('redirects-') . '/export.xlsx';
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $book = (new Xlsx())->load($path);
        try {
            $rows = $book->getActiveSheet()->toArray(null, false, false);
            self::assertCount(2, $rows);
            return $rows[1];
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function testSelectedAnalyticsIdsDoNotBypassSiteScope(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record = $this->seedAnalyticsRecord($siteId);

        $rows = RedirectManager::$plugin->analytics->getExportData([], [(int)$record->id]);

        self::assertSame([], $rows);
    }

    private function seedAnalyticsRecord(int $siteId): AnalyticsRecord
    {
        $url = '/' . self::MARKER . 'analytics_export_' . substr(uniqid('', true), -8);

        $record = new AnalyticsRecord();
        $record->siteId = $siteId;
        $record->url = $url;
        $record->urlParsed = $url;
        $record->handled = false;
        $record->sourcePlugin = 'redirect-manager';
        $record->count = 4;
        $record->requestType = 'system';
        $record->trafficType = 'system';
        $record->isRobot = true;
        $record->isSystemAgent = true;
        $record->botName = 'Cache Manager';
        $record->botCategory = 'Service Agent';
        $record->botProducerName = 'LindemannRock';
        $record->deviceType = 'system';
        $record->browser = 'CacheBot';
        $record->browserVersion = '1.0';
        $record->browserEngine = 'ServiceEngine';
        if ($this->analyticsTableHasColumn('language')) {
            $record->language = 'en';
        }
        $record->userAgent = 'CacheManager/1.0';
        $record->lastHit = date('Y-m-d H:i:s');

        self::assertTrue($record->save(false));
        $this->seedDailyAnalyticsFromSummary($record);

        return $record;
    }

    private function analyticsTableHasColumn(string $column): bool
    {
        $columns = Craft::$app->getDb()->getTableSchema(AnalyticsRecord::tableName(), true)?->columnNames ?? [];

        return in_array($column, $columns, true);
    }
}
