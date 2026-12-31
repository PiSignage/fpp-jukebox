<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../online/status_view.php';
final class OnlineStatusViewTest extends TestCase
{
    public function testMissingStatusIsInactive(): void
    {
        $this->assertSame('inactive', jukeboxOnlineStatusView('/nonexistent-jukebox-status', 1000)['state']);
    }
    public function testStatusFiltersSecretsAndRejectsStaleData(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'jbo');
        try {
            file_put_contents($file, json_encode(['updated_at'=>1000,'state'=>'synced','song_count'=>4,'token'=>'secret']));
            $result = jukeboxOnlineStatusView($file, 1001);
            $this->assertSame(4, $result['song_count']);
            $this->assertArrayNotHasKey('token', $result);
            $this->assertSame('inactive', jukeboxOnlineStatusView($file, 1100)['state']);
        } finally { unlink($file); }
    }
}
