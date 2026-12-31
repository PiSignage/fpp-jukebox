<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/config.php';

final class RequestSecurityTest extends TestCase
{
    public function testOriginGuardAcceptsSameOriginAndNativeJsonAndRejectsCrossSite(): void
    {
        $http = ['HTTP_HOST' => 'fpp.local:8080', 'SERVER_PORT' => '8080'];
        self::assertTrue(jukeboxRequestOriginAllowed($http));
        self::assertFalse(jukeboxRequestOriginAllowed($http, true));
        self::assertTrue(jukeboxRequestOriginAllowed($http + ['HTTP_ORIGIN' => 'http://fpp.local:8080'], true));
        self::assertTrue(jukeboxRequestOriginAllowed($http + ['HTTP_SEC_FETCH_SITE' => 'same-origin'], true));
        self::assertTrue(jukeboxRequestOriginAllowed($http + ['HTTP_REFERER' => 'http://fpp.local:8080/plugin.php'], true));
        foreach (['http://evil.test', 'http://fpp.local.evil.test:8080', 'http://fpp.local', 'https://fpp.local:8080', 'null',
            'http://fpp.local:8080/path', 'http://someone@fpp.local:8080'] as $origin) {
            self::assertFalse(jukeboxRequestOriginAllowed($http + ['HTTP_ORIGIN' => $origin]), $origin);
        }
        self::assertFalse(jukeboxRequestOriginAllowed($http + ['HTTP_SEC_FETCH_SITE' => 'same-site']));
        self::assertFalse(jukeboxRequestOriginAllowed($http + ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
        self::assertTrue(jukeboxRequestOriginAllowed(['HTTP_HOST'=>'fpp.local', 'HTTPS'=>'on',
            'HTTP_ORIGIN'=>'https://fpp.local:443'], true));
    }

    public function testCrossOriginAndSimplePostCannotClearQueueOrResetStats(): void
    {
        $sandbox = new ApiSandbox();
        try {
            $sandbox->queue([['sequence'=>'keep','title'=>'Keep','artwork'=>'']]);
            file_put_contents($sandbox->stateFile('stats.json'), '{"totalPlays":7,"sequences":{"keep":7},"daily":{}}');
            foreach (['queue/clear','statistics/reset','queue/remove','queue/next','queue/advance','play'] as $endpoint) {
                $cross = $sandbox->request($endpoint, 'POST', ['index'=>0, 'sequence'=>'keep'],
                    "Content-Type: application/json\r\nOrigin: http://evil.test\r\nSec-Fetch-Site: cross-site\r\n");
                self::assertSame(403, $cross['status'], $endpoint);
                $simple = $sandbox->request($endpoint, 'POST', [],
                    "Content-Type: text/plain\r\n");
                self::assertSame(415, $simple['status'], $endpoint);
            }
            self::assertSame(1, $sandbox->request('queue')['body']['queueLength']);
            self::assertSame(7, $sandbox->request('statistics')['body']['totalPlays']);
            self::assertSame([], $sandbox->requests());
            self::assertSame(200, $sandbox->request('queue/clear', 'POST')['status']);
            self::assertSame(200, $sandbox->request('statistics/reset', 'POST')['status']);
        } finally {
            $sandbox->close();
        }
    }
}
