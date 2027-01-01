<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/config.php';

final class CategoryConfigurationTest extends TestCase
{
    private function settings(): array
    {
        return array_replace(jukeboxDefaultCategories(), [
            'enabled' => true, 'showCounts' => true,
            'items' => [
                ['id' => 'cat-disney', 'name' => 'Disney'],
                ['id' => 'cat-christmas', 'name' => 'Christmas'],
            ],
            'assignments' => [
                ['sequence' => 'Song & 100%+.fseq', 'categoryIds' => ['cat-disney', 'cat-christmas']],
                ['sequence' => 'Movie.mp4', 'categoryIds' => ['cat-disney']],
            ],
        ]);
    }

    public function testLegacySettingsLeaveCategoriesDisabled(): void
    {
        self::assertSame(jukeboxDefaultCategories(), jukeboxMergeConfig([])['categories']);
        self::assertSame(jukeboxDefaultCategories(), jukeboxMergeConfig(['categories' => 'bad'])['categories']);
    }

    public function testCategoryConfigurationRoundTripsWithoutChangingFilenameOrOrder(): void
    {
        $settings = $this->settings();
        self::assertSame($settings, jukeboxMergeConfig(['categories' => $settings])['categories']);
        self::assertSame($settings, jukeboxCategoriesFromForm(json_encode($settings), jukeboxDefaultCategories()));
        self::assertSame($settings, jukeboxCategoriesFromForm(null, $settings));
    }

    public function testRenameAndReorderDoNotChangeAssignments(): void
    {
        $settings = $this->settings();
        $original = $settings['assignments'];
        $settings['items'][0]['name'] = 'Family & Film';
        $settings['items'] = array_reverse($settings['items']);
        $result = jukeboxCategoriesFromForm(json_encode($settings), $this->settings());
        self::assertSame($settings, $result);
        self::assertSame($original, $result['assignments']);
    }

    public function testMalformedSavedRowsAndDeletedReferencesAreIgnored(): void
    {
        $settings = $this->settings();
        $settings['items'][] = ['id' => 'cat-invalid', 'name' => 'All Songs'];
        $settings['items'][] = ['id' => 'cat-duplicate', 'name' => 'disney'];
        $settings['items'][] = ['id' => 'bad', 'name' => 'Invalid'];
        $settings['items'][] = null;
        $settings['assignments'][0]['categoryIds'][] = 'cat-deleted';
        $settings['assignments'][0]['categoryIds'][] = 'cat-disney';
        $settings['assignments'][] = ['sequence' => '../bad', 'categoryIds' => ['cat-disney']];
        self::assertSame($this->settings(), jukeboxNormaliseCategories($settings));
    }

    public function testInvalidAdminSubmissionsAreRejected(): void
    {
        $settings = $this->settings();
        $invalidName = $settings;
        $invalidName['items'][0]['name'] = ' CHRISTMAS ';
        $invalidId = $settings;
        $invalidId['items'][0]['id'] = 'cat-christmas';
        $invalidAssignment = $settings;
        $invalidAssignment['assignments'][0]['categoryIds'] = ['cat-missing'];
        foreach (['bad json', 'null', '{}', ['bad'], json_encode($invalidName), json_encode($invalidId),
            json_encode($invalidAssignment)] as $submitted) {
            try {
                jukeboxCategoriesFromForm($submitted, $settings);
                self::fail('Invalid input was accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testDisablingCategoriesKeepsDefinitionsAndAssignments(): void
    {
        $settings = $this->settings();
        $settings['enabled'] = false;
        self::assertSame($settings, jukeboxCategoriesFromForm(json_encode($settings), $this->settings()));
    }

    public function testCatOneAndTwoSettingsInheritUnchangedDisplayDefaults(): void
    {
        $old = $this->settings();
        unset($old['display'], $old['automatic']);
        self::assertSame($this->settings(), jukeboxNormaliseCategories($old));
        self::assertSame($this->settings(), jukeboxCategoriesFromForm(json_encode($old), jukeboxDefaultCategories()));
    }

    public function testDisplayAndAutomaticSettingsRoundTrip(): void
    {
        $settings = $this->settings();
        $settings['display'] = [
            'alignment' => 'centre', 'style' => 'underline', 'colourMode' => 'custom',
            'background' => '#112233', 'text' => '#abcdef', 'activeBackground' => '#445566',
            'activeText' => '#ffffff', 'sticky' => true, 'remember' => false, 'resetAfterSeconds' => 0,
        ];
        $settings['automatic']['notPlayedToday'] = true;
        self::assertSame($settings, jukeboxCategoriesFromForm(json_encode($settings), jukeboxDefaultCategories()));
    }

    public function testInvalidDisplayOptionsRecoverOnReadAndRejectOnSave(): void
    {
        foreach ([
            ['display', 'alignment', 'right'], ['display', 'style', 'arbitrary'],
            ['display', 'colourMode', 'bad'], ['display', 'background', 'url(malicious)'],
            ['display', 'remember', 'false'], ['display', 'resetAfterSeconds', -1],
            ['display', 'resetAfterSeconds', '60'], ['automatic', 'mostPopular', 1],
        ] as [$group, $key, $bad]) {
            $settings = $this->settings();
            $settings[$group][$key] = $bad;
            self::assertSame($this->settings(), jukeboxNormaliseCategories($settings));
            try {
                jukeboxCategoriesFromForm(json_encode($settings), $this->settings());
                self::fail('Invalid setting was accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($key, $error->getMessage());
            }
        }
    }
}
