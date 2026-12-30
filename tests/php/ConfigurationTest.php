<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ConfigurationTest extends TestCase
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

    private function loaded(): array
    {
        $result = $this->sandbox->request('config');
        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['success']);
        self::assertSame([], $this->sandbox->requests());
        return $result['body']['config'];
    }

    public function testMissingConfigMatchesInstallerDefaults(): void
    {
        $example = json_decode(file_get_contents(__DIR__ . '/../../config/fpp-jukebox.json.example'), true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals($example, $this->loaded());
    }

    public function testInvalidJsonFallsBackWithoutRewritingSavedFile(): void
    {
        $defaults = $this->loaded();
        $this->sandbox->rawConfig('{"title":');
        self::assertSame($defaults, $this->loaded());
        self::assertSame('{"title":', $this->sandbox->readRawConfig());
    }

    public function testNonObjectRootFallsBackToDefaults(): void
    {
        $defaults = $this->loaded();
        foreach (['null', '"bad"', 'true', '[{"title":"wrong"}]'] as $raw) {
            $this->sandbox->rawConfig($raw);
            self::assertSame($defaults, $this->loaded(), $raw);
        }
    }

    public function testEmptyObjectGetsDefaults(): void
    {
        $defaults = $this->loaded();
        $this->sandbox->rawConfig('{}');
        self::assertSame($defaults, $this->loaded());
    }

    public function testExplicitEmptyListsDoNotRestoreDefaultSchedule(): void
    {
        $this->sandbox->config(['scheduleEnabled' => true, 'schedules' => [], 'sequences' => []]);
        $config = $this->loaded();
        self::assertTrue($config['scheduleEnabled']);
        self::assertSame([], $config['schedules']);
        self::assertSame([], $config['sequences']);
    }

    public function testOrderedListsAreReplacedRatherThanMerged(): void
    {
        $schedules = [
            ['start' => '09:00', 'end' => '11:00'],
            ['start' => '22:00', 'end' => '01:00'],
        ];
        $sequences = [
            ['sequence' => 'Song B', 'title' => 'B', 'enabled' => true, 'order' => 0],
            ['sequence' => 'Song A', 'title' => 'A', 'enabled' => false, 'order' => 1],
        ];
        $this->sandbox->config(['schedules' => $schedules, 'sequences' => $sequences]);
        $config = $this->loaded();
        self::assertSame($schedules, $config['schedules']);
        self::assertSame($sequences, $config['sequences']);

        $this->sandbox->config(['schedules' => [['start' => '09:00']]]);
        self::assertSame([['start' => '09:00']], $this->loaded()['schedules'],
            'An incomplete saved schedule must not inherit an end time from defaults');
    }

    public function testNestedGroupsKeepMissingDefaultsAndSavedValues(): void
    {
        $this->sandbox->config([
            'qrcode' => ['enabled' => true, 'url' => 'https://example.test/donate'],
            'theme' => ['accent' => '#ff0000'],
            'ui' => ['hideClock' => true],
        ]);
        $config = $this->loaded();
        self::assertTrue($config['qrcode']['enabled']);
        self::assertSame('https://example.test/donate', $config['qrcode']['url']);
        self::assertSame('Support Our Charity', $config['qrcode']['title']);
        self::assertSame('#ff0000', $config['theme']['accent']);
        self::assertSame('#111111', $config['theme']['background']);
        self::assertTrue($config['ui']['hideClock']);
        self::assertFalse($config['ui']['hideAttractScreen']);
    }

    public function testMalformedGroupContainersRecoverWithoutInventingSchedules(): void
    {
        $this->sandbox->config([
            'schedules' => 'broken',
            'sequences' => ['sequence' => 'not-a-list'],
            'qrcode' => null,
            'theme' => ['wrong'],
            'ui' => false,
        ]);
        $config = $this->loaded();
        self::assertSame([], $config['schedules']);
        self::assertSame([], $config['sequences']);
        self::assertFalse($config['qrcode']['enabled']);
        self::assertSame('default', $config['theme']['preset']);
        self::assertFalse($config['ui']['hideClock']);
    }

    public function testFalseZeroAndUnknownSettingsArePreserved(): void
    {
        $saved = ['enabled' => false, 'lockoutSeconds' => 0, 'showSongProgress' => false,
            'futureSetting' => ['custom' => 'value']];
        $this->sandbox->config($saved);
        $config = $this->loaded();
        foreach ($saved as $key => $value) {
            self::assertSame($value, $config[$key]);
        }
    }

    public function testLegacyTitleIsSupportedAndCurrentTitleTakesPrecedence(): void
    {
        $this->sandbox->config(['jukeboxTitle' => 'Legacy title']);
        self::assertSame('Legacy title', $this->loaded()['title']);
        $this->sandbox->config(['title' => 'Current title', 'jukeboxTitle' => 'Legacy title']);
        self::assertSame('Current title', $this->loaded()['title']);
    }

    public function testLayoutAndStatusOptionsArePreserved(): void
    {
        $ui = ['layout' => 'list', 'highlightPlaying' => false,
            'highlightQueued' => false, 'showQueuePositions' => false, 'showMostPopular' => false];
        $this->sandbox->config(['ui' => $ui]);
        $config = $this->loaded();
        foreach ($ui as $key => $value) {
            self::assertSame($value, $config['ui'][$key]);
        }
    }

    public function testEverySupportedLayoutIsPreserved(): void
    {
        foreach (['grid', 'list', 'split'] as $layout) {
            $this->sandbox->config(['ui' => ['layout' => $layout]]);
            self::assertSame($layout, $this->loaded()['ui']['layout']);
        }
    }

    public function testInvalidLayoutAndStatusOptionsUseDefaults(): void
    {
        $this->sandbox->config(['ui' => ['layout' => ['list'],
            'highlightPlaying' => 'false', 'highlightQueued' => 0,
            'showQueuePositions' => null, 'showMostPopular' => 'false']]);
        $ui = $this->loaded()['ui'];
        self::assertSame('grid', $ui['layout']);
        self::assertTrue($ui['highlightPlaying']);
        self::assertTrue($ui['highlightQueued']);
        self::assertTrue($ui['showQueuePositions']);
        self::assertTrue($ui['showMostPopular']);
    }

    public function testLegacyCustomThemeInheritsStatusColours(): void
    {
        $this->sandbox->config(['theme' => ['preset' => 'custom',
            'accent' => '#123456', 'text' => '#abcdef']]);
        $theme = $this->loaded()['theme'];
        self::assertSame('#123456', $theme['playingBorder']);
        self::assertSame('#abcdef', $theme['queuedBorder']);
    }

    public function testCustomStatusColoursAreValidated(): void
    {
        $this->sandbox->config(['theme' => ['preset' => 'custom',
            'text' => '#abcdef', 'playingBorder' => '#AABBCC',
            'queuedBorder' => 'invalid']]);
        $theme = $this->loaded()['theme'];
        self::assertSame('#aabbcc', $theme['playingBorder']);
        self::assertSame('#abcdef', $theme['queuedBorder']);
    }
}
