<?php
declare(strict_types=1);

/**
 * Per-test media/config/lock directory and two loopback PHP HTTP servers.
 * Only a temporary copy of api.php is adapted, never the tracked source.
 */
final class ApiSandbox
{
    private string $root;
    private string $apiOrigin;
    private ?string $secondApiOrigin = null;
    private array $processes = [];

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/jukebox-test-' . bin2hex(random_bytes(12));
        try {
            mkdir($this->root . '/media/plugins/fpp-jukebox/config', 0700, true);
            mkdir($this->root . '/relocated-config', 0700, true);
            mkdir($this->root . '/relocated-logs', 0700, true);
            mkdir($this->root . '/media/plugindata/fpp-jukebox', 0700, true);
            mkdir($this->root . '/ram', 0700, true);
            file_put_contents($this->root . '/media/plugindata/fpp-jukebox/storage-v2.ready', "2\n");
            mkdir($this->root . '/tmp', 0700, true);
            $this->setClock('2026-12-15T18:00:00+00:00');
            $this->scriptFpp([]);
            $mockOrigin = $this->startServer('fpp-router.php');

            $source = file_get_contents(__DIR__ . '/../../api.php');
            if ($source === false) {
                throw new RuntimeException('Unable to read production API source');
            }
            $adapted = self::adaptApiSource($source, $mockOrigin);
            file_put_contents($this->root . '/media/plugins/fpp-jukebox/api.php', $adapted);
            if (!copy(__DIR__ . '/../../config/config.php',
                $this->root . '/media/plugins/fpp-jukebox/config/config.php')) {
                throw new RuntimeException('Unable to copy shared configuration loader');
            }
            $this->apiOrigin = $this->startServer('api-router.php');
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /**
     * Adapt only the isolated test copy, regardless of checkout line endings.
     */
    public static function adaptApiSource(string $source, string $mockOrigin): string
    {
        // Git may check out PHP files using CRLF on Windows.
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        // The production API uses a fixed FPP origin and the wall clock.
        // Redirect those dependencies in the sandbox copy only.
        $adapted = str_replace('http://127.0.0.1/', $mockOrigin . '/', $source, $count);
        if ($count === 0 || str_contains($adapted, 'http://127.0.0.1/')) {
            throw new RuntimeException('Cannot safely redirect the FPP origin');
        }
        $adapted = preg_replace('/\bdate\s*\(/', 'jukeboxTestDate(', $adapted);
        $adapted = preg_replace('/\btime\s*\(/', 'jukeboxTestTime(', $adapted);
        // Explicitly resolve the lock inside this sandbox. PHP's command-line
        // sys_temp_dir setting is not reliable for all Windows runner paths.
        // Keep fopen/flock unchanged: both workers still use a real file lock.
        $adapted = str_replace("'/dev/shm/fpp-jukebox'", 'jukeboxTestRuntimeDirectory()', $adapted, $lockPathCount);
        if ($lockPathCount !== 1) {
            throw new RuntimeException('Cannot isolate the playback lock path');
        }
        // Verification delays are deterministic in the test-only copy.
        $adapted = preg_replace('/\bmicrotime\s*\(true\)/', 'jukeboxTestMonotonicTime()', $adapted);
        $adapted = preg_replace('/\busleep\s*\(/', 'jukeboxTestUsleep(', $adapted);
        // Fault injection for queue replacement; the normal path still uses rename().
        $adapted = str_replace('@rename($temporary, $path)',
            '@jukeboxTestQueueRename($temporary, $path)', $adapted);
        // Pause one real FPP response while the production lock is held.
        $needle = "    return [\n        'success' => \$success,\n        'httpCode' => \$httpCode,";
        $adapted = str_replace($needle, '    jukeboxTestFppResponseBarrier();' . "\n" . $needle,
            $adapted, $barrierCount);
        if ($barrierCount !== 1) {
            throw new RuntimeException('Cannot locate FPP response barrier');
        }
        return $adapted;
    }

    public function playbackLockFile(): string
    {
        return $this->root . '/ram/playback.lock';
    }

    public function pluginLogFile(): string
    {
        return $this->root . '/relocated-logs/plugin-fpp-jukebox.log';
    }

    public function apiLog(): string
    {
        $path = $this->root . '/api-router.php.log';
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    public function setClock(string $isoTime): void
    {
        $time = new DateTimeImmutable($isoTime);
        file_put_contents($this->root . '/clock.txt', (string) $time->getTimestamp(), LOCK_EX);
    }

    public function config(array $config): void
    {
        $this->rawConfig(json_encode((object)$config, JSON_THROW_ON_ERROR) . "\n");
    }

    public function rawConfig(string $contents): void
    {
        if (file_put_contents($this->root . '/relocated-config/plugin.fpp-jukebox.json', $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write raw config');
        }
    }

    public function readRawConfig(): string
    {
        return file_get_contents($this->root . '/relocated-config/plugin.fpp-jukebox.json');
    }

    public function legacyConfigFile(): string
    {
        return $this->root . '/relocated-config/plugin.fpp-jukebox';
    }

    public function configFile(): string
    {
        return $this->root . '/relocated-config/plugin.fpp-jukebox.json';
    }

    public function legacyStats(array $stats): void
    {
        $this->writeJson('media/plugindata/fpp-jukebox/stats.json', $stats);
    }

    public function queue(array $queue): void
    {
        $this->writeJson('media/plugindata/fpp-jukebox/queue.json', $queue);
    }

    public function rawQueue(string $contents): void
    {
        if (file_put_contents($this->root . '/media/plugindata/fpp-jukebox/queue.json', $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write raw queue fixture');
        }
    }

    public function readRawQueue(): string
    {
        return file_get_contents($this->root . '/media/plugindata/fpp-jukebox/queue.json');
    }

    public function failQueueRename(bool $fail): void
    {
        $path = $this->root . '/fail-queue-rename';
        if ($fail) {
            file_put_contents($path, '1');
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    public function failAdvanceClear(bool $fail): void
    {
        $path = $this->root . '/fail-advance-clear';
        if ($fail) {
            file_put_contents($path, '1');
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    public function stateFile(string $name): string
    {
        return $this->root . '/media/plugindata/fpp-jukebox/' . $name;
    }

    public function runtimeFile(string $name): string
    {
        return $this->root . '/ram/' . $name;
    }

    public function rawAdvanceState(string $contents): void
    {
        file_put_contents($this->root . '/media/plugindata/fpp-jukebox/advance.json', $contents);
    }

    public function scriptFpp(array $steps): void
    {
        $this->writeJson('fpp-script.json', $steps);
        $this->writeJson('fpp-requests.json', []);
    }

    public function requests(): array
    {
        return $this->readJson('fpp-requests.json');
    }

    public function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../fixtures/' . basename($name) . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function request(string $endpoint, string $method = 'GET', ?array $body = null, ?string $headers = null): array
    {
        return $this->requestAt($this->apiOrigin, $endpoint, $method, $body, $headers);
    }

    public function secondRequest(string $endpoint, string $method = 'GET', ?array $body = null): array
    {
        $this->secondApiOrigin ??= $this->startServer('api-router.php');
        return $this->requestAt($this->secondApiOrigin, $endpoint, $method, $body);
    }

    private function requestAt(string $origin, string $endpoint, string $method, ?array $body, ?string $headers = null): array
    {
        $options = ['method' => $method, 'timeout' => 15, 'ignore_errors' => true];
        if ($method === 'POST') {
            $options['header'] = "Content-Type: application/json\r\n";
        }
        if ($body !== null) {
            $options['content'] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        if ($headers !== null) {
            $options['header'] = $headers;
        }
        $response = file_get_contents($origin . '/api/plugin/fpp-jukebox/' . $endpoint, false,
            stream_context_create(['http' => $options]));
        if ($response === false) {
            throw new RuntimeException('Test API request failed');
        }
        if (!preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
            throw new RuntimeException('Missing HTTP status');
        }
        return ['status' => (int) $match[1], 'body' => json_decode($response, true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * Send a real HTTP request to API worker A, pause it inside the FPP
     * wrapper, then run requests on worker B before releasing A.
     * Separate PHP processes are supported on both Windows and Linux.
     */
    public function overlap(string $endpoint, ?array $body, callable $during): array
    {
        $this->secondApiOrigin ??= $this->startServer('api-router.php');
        foreach (['barrier-arm', 'barrier-reached', 'barrier-release'] as $name) {
            if (is_file($this->root . '/' . $name)) {
                unlink($this->root . '/' . $name);
            }
        }
        file_put_contents($this->root . '/barrier-arm', '1');

        $address = substr($this->apiOrigin, strlen('http://'));
        $socket = stream_socket_client('tcp://' . $address, $errno, $error, 5);
        if ($socket === false) {
            throw new RuntimeException('Cannot start overlapping request: ' . $error);
        }
        stream_set_timeout($socket, 20);
        try {
            $payload = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
            $request = "POST /api/plugin/fpp-jukebox/$endpoint HTTP/1.1\r\n" .
                "Host: $address\r\nConnection: close\r\nContent-Type: application/json\r\n" .
                'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload;
            $offset = 0;
            while ($offset < strlen($request)) {
                $written = fwrite($socket, substr($request, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Cannot send overlapping request');
                }
                $offset += $written;
            }

            $deadline = microtime(true) + 8;
            while (!is_file($this->root . '/barrier-reached')) {
                clearstatcache();
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('First API request did not reach the FPP barrier: ' . $this->apiLog());
                }
                usleep(10000);
            }

            // The assertion/callback runs while worker A is still paused.
            $other = $during($this);
            file_put_contents($this->root . '/barrier-release', '1');
            $raw = stream_get_contents($socket);
            if ($raw === false || stream_get_meta_data($socket)['timed_out']) {
                throw new RuntimeException('Overlapping API request timed out');
            }
            $parts = explode("\r\n\r\n", $raw, 2);
            if (count($parts) !== 2 || !preg_match('/^HTTP\/\S+ (\d{3})/', $parts[0], $match)) {
                throw new RuntimeException('Invalid overlapping HTTP response: ' . $raw);
            }
            return [
                'first' => ['status' => (int) $match[1],
                    'body' => json_decode($parts[1], true, 512, JSON_THROW_ON_ERROR)],
                'during' => $other,
            ];
        } finally {
            // Always unblock the API, even when a competing assertion fails.
            file_put_contents($this->root . '/barrier-release', '1');
            fclose($socket);
        }
    }

    private function writeJson(string $path, array $value): void
    {
        if (file_put_contents($this->root . '/' . $path, json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Unable to write fixture: ' . $path);
        }
    }

    private function readJson(string $path): array
    {
        return json_decode(file_get_contents($this->root . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function startServer(string $router): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException('Unable to reserve loopback port: ' . $error);
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if ($address === false) {
            throw new RuntimeException('Unable to determine loopback port');
        }
        $log = $this->root . '/' . $router . '.log';
        $environment = array_merge(getenv(), ['JUKEBOX_TEST_ROOT' => $this->root]);
        unset($environment['PHP_CLI_SERVER_WORKERS']);
        $process = proc_open(
            [PHP_BINARY, '-d', 'sys_temp_dir=' . $this->root . '/tmp', '-d', 'display_errors=0',
                '-S', $address, __DIR__ . '/' . $router],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes, $this->root, $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start test server');
        }
        fclose($pipes[0]);
        $this->processes[] = $process;
        $origin = 'http://' . $address;
        $context = stream_context_create(['http' => ['timeout' => 0.2]]);
        for ($i = 0; $i < 80; ++$i) {
            if (!proc_get_status($process)['running']) {
                break;
            }
            if (@file_get_contents($origin . '/__health', false, $context) === '{"ok":true}') {
                return $origin;
            }
            usleep(25000);
        }
        throw new RuntimeException('Test server did not start: ' . file_get_contents($log));
    }

    public function close(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->processes = [];
        if (!is_dir($this->root)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }
}
