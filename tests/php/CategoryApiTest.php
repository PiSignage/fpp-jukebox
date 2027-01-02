<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/config.php';

final class CategoryApiTest extends TestCase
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
        $sequences = [];
        foreach (['A & +%.fseq', 'B', 'Background', 'Disabled', 'Unassigned'] as $order => $filename) {
            $sequences[] = [
                'sequence' => $filename, 'title' => $filename, 'enabled' => $filename !== 'Disabled',
                'order' => $order, 'artwork' => '',
            ];
        }
        return [
            'enabled' => true, 'queueEnabled' => true, 'scheduleEnabled' => false,
            'backgroundSequence' => 'Background',
            'sequences' => array_reverse($sequences),
            'categories' => [
                'enabled' => true, 'showCounts' => true, 'items' => [
                    ['id' => 'cat-a', 'name' => 'Christmas'],
                    ['id' => 'cat-b', 'name' => 'Family'],
                    ['id' => 'cat-empty', 'name' => 'Empty'],
                ],
                'assignments' => [
                    ['sequence' => 'A & +%.fseq', 'categoryIds' => ['cat-a', 'cat-b']],
                    ['sequence' => 'B', 'categoryIds' => ['cat-b']],
                    ['sequence' => 'Background', 'categoryIds' => ['cat-empty']],
                    ['sequence' => 'Disabled', 'categoryIds' => ['cat-empty']],
                ],
            ],
        ];
    }

    public function testGuestCataloguePreservesEligibilityOrderingAndMemberships(): void
    {
        $config = $this->fixtureConfig();
        $this->sandbox->config($config);
        $response = $this->sandbox->request('sequences');
        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['success']);
        $songs = $response['body']['sequences'];
        self::assertSame(['A & +%.fseq', 'B', 'Unassigned'], array_column($songs, 'id'));
        self::assertSame([['cat-a', 'cat-b'], ['cat-b'], []], array_column($songs, 'categoryIds'));
        self::assertSame($config['categories']['items'], $response['body']['categories']['items']);
        self::assertTrue($response['body']['categories']['enabled']);
        self::assertArrayNotHasKey('assignments', $response['body']['categories']);
        self::assertSame([], $this->sandbox->requests());
    }

    public function testCategorySaveDoesNotClearWaitingQueueOrContactFpp(): void
    {
        $config = $this->fixtureConfig();
        $this->sandbox->config($config);
        $this->sandbox->queue([['sequence' => 'B', 'title' => 'B', 'artwork' => '']]);
        $config['categories']['items'][0]['name'] = 'Festive';
        $config['categories']['enabled'] = false;
        $result = $this->sandbox->request('admin/save', 'POST', $config);
        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['success']);
        self::assertSame(['B'], array_column($this->sandbox->request('queue')['body']['queue'], 'sequence'));
        self::assertSame(jukeboxNormaliseCategories($config['categories']), $this->sandbox->request('config')['body']['config']['categories']);
        self::assertSame([], $this->sandbox->requests());
    }
}
