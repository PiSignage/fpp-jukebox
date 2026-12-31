<?php

use PHPUnit\Framework\TestCase;

final class InstallSafetyTest extends TestCase
{
    public function testInstallerAndUninstallerDoNotTouchGenericSharedPlaceholder(): void
    {
        foreach (['fpp_install.sh', 'fpp_uninstall.sh'] as $script) {
            $source = file_get_contents(__DIR__ . '/../../scripts/' . $script);
            self::assertStringNotContainsString('images/placeholder.jpg', $source);
        }
    }
}
