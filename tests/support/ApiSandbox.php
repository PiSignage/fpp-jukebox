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
    private array $processes = [];

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/jukebox-test-' . bin2hex(random_bytes(12));
        try {
            mkdir($this->root . '/media/plugins/fpp-jukebox/config', 0700, true);
            mkdir($this->root . '/media/config', 0700, true);
            mkdir($this->root . '/tmp', 0700, true);
            $this->setClock('2026-12-15T18:00:00+00:00');
            $this->scriptFpp([]);
            $mockOrigin = $this->startServer('fpp-router.php');

            $source = file_get_contents(__DIR__ . '/../../api.php');
            // The production API uses a fixed FPP origin and the wall clock.
            // Redirect those dependencies in the sandbox copy only.
            $adapted = str_replace('http://127.0.0.1/', $mockOrigin . '/', $source, $count);
            if ($count === 0 || str_contains($adapted, 'http://127.0.0.1/')) {
                throw new RuntimeException('Cannot safely redirect the FPP origin');
            }
            $adapted = preg_replace('/\bdate\s*\(/', 'jukeboxTestDate(', $adapted);
            $adapted = preg_replace('/\btime\s*\(/', 'jukeboxTestTime(', $adapted);
            // Verification delays are deterministic in the test-only copy.
            $adapted = preg_replace('/\bmicrotime\s*\(true\)/', 'jukeboxTestMonotonicTime()', $adapted);
            $adapted = preg_replace('/\busleep\s*\(/', 'jukeboxTestUsleep(', $adapted);
            // Fault injection for queue replacement; the normal path still uses rename().
            $adapted = str_replace('@rename($temporary, JUKEBOX_QUEUE_FILE)',
                '@jukeboxTestQueueRename($temporary, JUKEBOX_QUEUE_FILE)', $adapted);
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

    public function setClock(string $isoTime): void
    {
        $time = new DateTimeImmutable($isoTime);
        file_put_contents($this->root . '/clock.txt', (string) $time->getTimestamp(), LOCK_EX);
    }

    public function config(array $config): void
    {
        $this->writeJson('media/config/plugin.fpp-jukebox.json', $config);
    }

    public function rawConfig(string $contents): void
    {
        if (file_put_contents($this->root . '/media/config/plugin.fpp-jukebox.json', $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write raw config');
        }
    }

    public function readRawConfig(): string
    {
        return file_get_contents($this->root . '/media/config/plugin.fpp-jukebox.json');
    }

    public function queue(array $queue): void
    {
        $this->writeJson('media/config/plugin.fpp-jukebox-queue', $queue);
    }

    public function rawQueue(string $contents): void
    {
        if (file_put_contents($this->root . '/media/config/plugin.fpp-jukebox-queue', $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write raw queue fixture');
        }
    }

    public function readRawQueue(): string
    {
        return file_get_contents($this->root . '/media/config/plugin.fpp-jukebox-queue');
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

    public function request(string $endpoint, string $method = 'GET', ?array $body = null): array
    {
        $options = ['method' => $method, 'timeout' => 15, 'ignore_errors' => true];
        if ($body !== null) {
            $options['header'] = "Content-Type: application/json\r\n";
            $options['content'] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $response = file_get_contents($this->apiOrigin . '/api/plugin/fpp-jukebox/' . $endpoint, false,
            stream_context_create(['http' => $options]));
        if ($response === false) {
            throw new RuntimeException('Test API request failed');
        }
        if (!preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
            throw new RuntimeException('Missing HTTP status');
        }
        return ['status' => (int) $match[1], 'body' => json_decode($response, true, 512, JSON_THROW_ON_ERROR)];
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
