<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/config.php';

final class AutomaticCategoryTest extends TestCase
{
    private ?ApiSandbox $sandbox = null;

    protected function setUp(): void
    {
        $this->sandbox = new ApiSandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox?->close();
    }

    private function fixtureConfig(): array
    {
        $now = (new DateTimeImmutable('2026-12-15T23:59:00+00:00'))->getTimestamp();
        $config = jukeboxDefaultConfig();
        $config['queueEnabled'] = true;
        $config['backgroundSequence'] = 'Background';
        $config['categories']['enabled'] = true;
        $config['categories']['items'] = [['id' => 'cat-manual', 'name' => 'Most Popular']];
        $config['categories']['assignments'] = [['sequence' => 'A', 'categoryIds' => ['cat-manual']]];
        $config['categories']['automatic'] = array_fill_keys(array_keys($config['categories']['automatic']), true);
        $config['ui']['showMostPopular'] = false;
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'Background', 'Disabled'] as $order => $id) {
            $row = ['sequence' => $id, 'title' => $id, 'enabled' => $id !== 'Disabled', 'order' => $order, 'artwork' => ''];
            if ($id === 'C') $row['categoryAddedAt'] = $now - 3600;
            if ($id === 'D') $row['categoryAddedAt'] = $now - 8 * 86400;
            if ($id === 'E') $row['categoryAddedAt'] = $now + 86400;
            $config['sequences'][] = $row;
        }
        return $config;
    }

    private function catalogue(): array
    {
        $response = $this->sandbox->request('sequences');
        self::assertSame(200, $response['status'], $this->sandbox->apiLog());
        self::assertTrue($response['body']['success']);
        return $response['body'];
    }

    private function members(array $response, string $id): array
    {
        return array_column(array_filter($response['sequences'],
            static fn ($song) => in_array($id, $song['categoryIds'], true)), 'id');
    }

    public function testAutomaticTabsUseOnlyEligibleConfirmedSongsAndStableTies(): void
    {
        $this->sandbox->setClock('2026-12-15T23:59:00+00:00');
        $this->sandbox->config($this->fixtureConfig());
        $counts = ['A' => 4, 'B' => 6, 'C' => 9, 'D' => 5, 'E' => 4, 'F' => 4,
            'G' => 0, 'Background' => 100, 'Disabled' => 100];
        $this->sandbox->legacyStats(['totalPlays' => array_sum($counts), 'sequences' => $counts,
            'daily' => ['2026-12-15' => ['totalPlays' => 5, 'sequences' => ['B' => 2, 'C' => 3]]]]);
        $data = $this->catalogue();
        self::assertSame(['A', 'B', 'C', 'D', 'E'], $this->members($data, 'auto-most-popular'));
        self::assertSame(['B', 'C'], $this->members($data, 'auto-trending-today'));
        self::assertSame(['C'], $this->members($data, 'auto-recently-added'));
        self::assertSame(['A', 'D', 'E', 'F', 'G', 'H'], $this->members($data, 'auto-not-played-today'));
        self::assertSame(['A'], $this->members($data, 'cat-manual'));
        self::assertSame(['cat-manual', 'auto-most-popular', 'auto-trending-today', 'auto-recently-added', 'auto-not-played-today'],
            array_column($data['categories']['items'], 'id'));
        self::assertSame('Most Popular (Auto)', $data['categories']['items'][1]['name']);
        self::assertSame('C', array_column(array_filter($data['sequences'], static fn ($song) => $song['mostPopular']), 'id')[0]);
        self::assertSame([], $this->sandbox->requests());
    }

    public function testTodayCategoriesRollOverAtLocalMidnight(): void
    {
        $this->sandbox->setClock('2026-12-15T23:59:00+00:00');
        $this->sandbox->config($this->fixtureConfig());
        $this->sandbox->legacyStats(['totalPlays' => 1, 'sequences' => ['A' => 1],
            'daily' => ['2026-12-15' => ['totalPlays' => 1, 'sequences' => ['A' => 1]]]]);
        self::assertSame(['A'], $this->members($this->catalogue(), 'auto-trending-today'));
        $this->sandbox->setClock('2026-12-16T00:00:01+00:00');
        $data = $this->catalogue();
        self::assertSame([], $this->members($data, 'auto-trending-today'));
        self::assertSame(['A','B','C','D','E','F','G','H'], $this->members($data, 'auto-not-played-today'));
        self::assertSame(['A'], $this->members($data, 'auto-most-popular'));
    }

    public function testStatisticsFailureDoesNotInventUnplayedSongs(): void
    {
        $this->sandbox->setClock('2026-12-15T23:59:00+00:00');
        $this->sandbox->config($this->fixtureConfig());
        $this->sandbox->legacyStats(['sequences' => 'invalid']);
        $data = $this->catalogue();
        foreach (['auto-most-popular','auto-trending-today','auto-not-played-today'] as $id) {
            self::assertSame([], $this->members($data, $id));
        }
        self::assertSame(['A'], $this->members($data, 'cat-manual'));
        self::assertSame(['C'], $this->members($data, 'auto-recently-added'));
    }

    public function testDisablingCategoriesDoesNotAttachAutomaticMemberships(): void
    {
        $config = $this->fixtureConfig();
        $config['categories']['enabled'] = false;
        $this->sandbox->config($config);
        $this->sandbox->legacyStats(['totalPlays'=>1, 'sequences'=>['A'=>1], 'daily'=>[]]);
        $data = $this->catalogue();
        self::assertSame(['cat-manual'], array_column($data['categories']['items'], 'id'));
        self::assertSame([], $this->members($data, 'auto-most-popular'));
    }

    public function testRecentlySelectableDatesAreRecordedServerSideAndPreservedOnSave(): void
    {
        $this->sandbox->setClock('2026-12-15T23:59:00+00:00');
        $config = $this->fixtureConfig();
        $this->sandbox->config($config);
        // Existing selectable songs have no fabricated timestamp; enabled
        // songs and a newly configured song receive a server-owned date.
        $config['sequences'][9]['enabled'] = true;
        $config['sequences'][] = ['sequence'=>'New', 'title'=>'New', 'enabled'=>true, 'order'=>10, 'artwork'=>'', 'categoryAddedAt'=>1];
        self::assertSame(200, $this->sandbox->request('admin/save', 'POST', $config)['status']);
        $saved = $this->sandbox->request('config')['body']['config'];
        $rows = array_column($saved['sequences'], null, 'sequence');
        $now = (new DateTimeImmutable('2026-12-15T23:59:00+00:00'))->getTimestamp();
        self::assertArrayNotHasKey('categoryAddedAt', $rows['A']);
        self::assertSame($now, $rows['New']['categoryAddedAt']);
        self::assertSame($now, $rows['Disabled']['categoryAddedAt']);
        $this->sandbox->setClock('2026-12-17T18:00:00+00:00');
        $saved['sequences'] = array_reverse($saved['sequences']);
        self::assertSame(200, $this->sandbox->request('admin/save','POST',$saved)['status']);
        $next = array_column($this->sandbox->request('config')['body']['config']['sequences'], null, 'sequence');
        self::assertSame($now, $next['New']['categoryAddedAt']);
        self::assertSame($now - 3600, $next['C']['categoryAddedAt']);
        $this->sandbox->setClock('2026-12-24T18:00:00+00:00');
        self::assertSame([], $this->members($this->catalogue(), 'auto-recently-added'));
    }
}
