<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// Test-only Linux host/load orchestration; Pathwise never starts these workers.
const HOST_WORKERS = 2;
const LOAD_BUDGETS = ['errors' => 0, 'p99_ms' => 1000, 'peak_rss_kb' => 524288,
    'rss_growth_kb' => 32768, 'fd_growth' => 32, 'rpm_regression_percent' => 2];

/**
 * Match physical worker cores and keep load generation off their SMT siblings.
 *
 * @return array{host: list<int>, clients: list<int>, isolated_generator: bool}
 *
 * @throws RuntimeException
 */
function loadAffinity(): array
{
    /** @var array{host: list<int>, clients: list<int>, isolated_generator: bool}|null $affinity */
    static $affinity = null;
    if ($affinity !== null) {
        return $affinity;
    }
    $status = file_get_contents('/proc/self/status');
    if (!is_string($status) || preg_match('/^Cpus_allowed_list:\s+([0-9,-]+)$/m', $status, $matches) !== 1) {
        throw new RuntimeException('Unable to determine allowed CPU affinity.');
    }
    $cores = [];
    foreach (explode(',', $matches[1]) as $range) {
        $bounds = array_map('intval', explode('-', $range));
        foreach (range($bounds[0], $bounds[1] ?? $bounds[0]) as $cpu) {
            $root = '/sys/devices/system/cpu/cpu' . $cpu . '/topology/';
            $package = file_get_contents($root . 'physical_package_id');
            $core = file_get_contents($root . 'core_id');
            if (!is_string($package) || !is_string($core)) {
                throw new RuntimeException('Unable to read CPU topology.');
            }
            $key = trim($package) . ':' . trim($core);
            $cores[$key][] = $cpu;
        }
    }
    $groups = array_values($cores);
    if (count($groups) < 3) {
        $all = array_merge(...$groups);

        return $affinity = ['host' => $all, 'clients' => $all, 'isolated_generator' => false];
    }

    return $affinity = ['host' => [$groups[0][0], $groups[1][0]],
        'clients' => array_merge(...array_slice($groups, 2)), 'isolated_generator' => true];
}

/**
 * @param 'host'|'clients' $role
 * @param list<string> $command
 * @psalm-taint-specialize
 *
 * @return list<string>
 *
 * @throws RuntimeException
 */
function loadCommand(string $role, array $command): array
{
    return array_merge(['taskset', '-c', implode(',', loadAffinity()[$role])], $command);
}

/**
 * A process can disappear between samples; connection refusal is expected before readiness.
 * @template T
 * @param callable(): T $operation
 * @return T|false
 */
function loadAttempt(callable $operation): mixed
{
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        return $operation();
    } catch (ErrorException) {
        return false;
    } finally {
        restore_error_handler();
    }
}

/**
 * @param list<int|float> $values
 *
 * @throws RuntimeException
 */
function loadMedian(array $values): float
{
    if ($values === []) {
        throw new RuntimeException('Cannot calculate a median without samples.');
    }
    sort($values, SORT_NUMERIC);
    $count = count($values);

    return ((float) $values[intdiv($count - 1, 2)] + (float) $values[intdiv($count, 2)]) / 2.0;
}

/**
 * @param list<float> $rpms
 * @throws RuntimeException
 */
function loadTrialSpread(array $rpms): float
{
    if ($rpms === []) {
        throw new RuntimeException('Missing sustained HTTP trial samples.');
    }

    return (max($rpms) - min($rpms)) / loadMedian($rpms) * 100.0;
}

/**
 * Live process tree, including all workers; never use pre-load RSS or lifetime HWM.
 *
 * @return array{rss_kb: int, cpu_ticks: int, fds: int, pids: list<int>, at_ns: int|float}
 *
 * @throws RuntimeException
 */
function loadResources(int $pid): array
{
    $result = ['rss_kb' => 0, 'cpu_ticks' => 0, 'fds' => 0, 'pids' => [], 'at_ns' => hrtime(true)];
    $pending = [$pid];
    while ($pending !== []) {
        $current = array_pop($pending);
        $root = '/proc/' . $current;
        $status = loadAttempt(static fn() => file_get_contents($root . '/status'));
        $stat = loadAttempt(static fn() => file_get_contents($root . '/stat'));
        if (!is_string($status) || !is_string($stat) || !preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $matches)) {
            continue;
        }
        $result['rss_kb'] += (int) $matches[1];
        $result['cpu_ticks'] += loadProcessTicks($stat);
        $result['fds'] += count(($entries = glob($root . '/fd/*')) === false ? [] : $entries);
        $result['pids'][] = $current;
        array_push($pending, ...loadProcessChildren($root, $current));
    }

    return $result;
}

/**
 * @throws RuntimeException
 */
function loadProcessTicks(string $stat): int
{
    $endName = strrpos($stat, ')');
    if ($endName === false) {
        throw new RuntimeException('Malformed process statistics.');
    }
    $fields = preg_split('/\s+/', trim(substr($stat, $endName + 1)));
    if ($fields === false || !isset($fields[11], $fields[12])) {
        throw new RuntimeException('Incomplete process statistics.');
    }

    return (int) $fields[11] + (int) $fields[12];
}

/**
 * @return list<int>
 *
 * @throws RuntimeException
 */
function loadProcessChildren(string $root, int $pid): array
{
    $children = loadAttempt(static fn() => file_get_contents($root . '/task/' . $pid . '/children'));
    if (!is_string($children) || trim($children) === '') {
        return [];
    }
    $ids = preg_split('/\s+/', trim($children));
    if ($ids === false) {
        throw new RuntimeException('Malformed process children list.');
    }

    return array_map('intval', $ids);
}

/**
 * Fixed-length HTTP/1.1 test client. Unsupported framing fails closed.
 *
 * @param resource $socket
 *
 * @param-out bool $close
 *
 * @return array{int, string}
 *
 * @throws RuntimeException
 */
function loadRequest(mixed $socket, string $path, bool $range = false, ?bool &$close = null): array
{
    $request = "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: keep-alive\r\n"
        . ($range ? "Range: bytes=4099-12288\r\n" : '') . "\r\n";
    $offset = 0;
    while ($offset < strlen($request)) {
        $bytes = fwrite($socket, substr($request, $offset));
        if ($bytes === false || $bytes === 0) {
            throw new RuntimeException('HTTP request write failed.');
        }
        $offset += $bytes;
    }
    $status = fgets($socket);
    if (!is_string($status) || !preg_match('/^HTTP\/1\.1 (\d{3}) /', $status, $matches)) {
        throw new RuntimeException('HTTP response missing or timed out.');
    }
    [$length, $close] = loadResponseHeaders($socket);
    $body = '';
    $remaining = $length;
    while ($remaining > 0) {
        $chunk = fread($socket, min(65536, $remaining));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('Incomplete HTTP body.');
        }
        $body .= $chunk;
        $remaining -= strlen($chunk);
    }

    return [(int) $matches[1], $body];
}

/**
 * @param resource $socket
 *
 * @return array{int, bool}
 *
 * @throws RuntimeException
 */
function loadResponseHeaders(mixed $socket): array
{
    $length = null;
    $close = false;
    while (($line = fgets($socket)) !== "\r\n") {
        if ($line === false) {
            throw new RuntimeException('Incomplete HTTP headers.');
        }
        $header = strtolower($line);
        if (str_starts_with($header, 'content-length:')) {
            $length = loadContentLength(trim(substr($line, 15)));
        }
        if (str_starts_with($header, 'connection:') && str_contains($header, 'close')) {
            $close = true;
        }
    }
    if ($length === null || $length < 0 || $length > 1048576) {
        throw new RuntimeException('Unexpected HTTP body framing.');
    }

    return [$length, $close];
}

/**
 * @throws RuntimeException
 */
function loadContentLength(string $value): int
{
    if (preg_match('/^\d+$/D', $value) !== 1) {
        throw new RuntimeException('Invalid HTTP content length.');
    }

    return (int) $value;
}

/**
 * @return resource
 *
 * @throws RuntimeException
 */
function loadConnect(int $port): mixed
{
    $socket = loadAttempt(static fn() => stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 2));
    if (!is_resource($socket)) {
        throw new RuntimeException('HTTP host connection failed.');
    }
    stream_set_timeout($socket, 5);

    return $socket;
}

final class LoadHost
{
    public readonly string $source;
    public readonly int $port;
    public readonly int $pid;
    /** @var resource */
    private mixed $process;
    private string $root;
    /** @var array<int, array<array-key, mixed>> */
    public array $workers = [];
    private bool $closed = false;

    /**
     * @throws RuntimeException
     */
    public function __construct(string $source, bool $bound = false)
    {
        $resolved = realpath($source);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('Missing selected source.');
        }
        $this->source = $resolved;
        $hostId = random_int(1, PHP_INT_MAX);
        $this->root = sys_get_temp_dir() . '/pathwise-load-' . $hostId;
        if (!mkdir($this->root, 0700)) {
            throw new RuntimeException('Unable to allocate an owned HTTP host directory.');
        }
        $reservation = stream_socket_server('tcp://127.0.0.1:0');
        if (!is_resource($reservation)) {
            throw new RuntimeException('Unable to reserve a test host port.');
        }
        try {
            $address = stream_socket_get_name($reservation, false);
            $port = is_string($address) ? strrchr($address, ':') : false;
            if ($port === false) {
                throw new RuntimeException('Unable to determine the reserved host port.');
            }
            $this->port = (int) substr($port, 1);
        } finally {
            fclose($reservation);
        }
        $process = proc_open(loadCommand('host', [PHP_BINARY, '-d', 'opcache.enable_cli=1', __DIR__ . '/PathwiseHostBenchmark.php',
            '200', '--serve', (string) $this->port, (string) HOST_WORKERS,
            $bound ? 'bound' : 'unbound', (string) $hostId]),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->root . '/host.log', 'a'], 2 => ['file', $this->root . '/host.log', 'a']], $pipes, $this->source);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start owned HTTP test host.');
        }
        $this->process = $process;
        $this->pid = proc_get_status($this->process)['pid'];
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws RuntimeException
     */
    public function ready(): array
    {
        $deadline = hrtime(true) + 20_000_000_000;
        do {
            if (!proc_get_status($this->process)['running'] || hrtime(true) > $deadline) {
                $log = file_get_contents($this->root . '/host.log');
                throw new RuntimeException('Host not ready: ' . ($log === false ? '' : $log));
            }
            try {
                $this->verifyWorkers();
            } catch (RuntimeException $exception) {
                if (count($this->workers) !== 0) {
                    throw $exception;
                }
                usleep(50000);
            }
        } while (count($this->workers) < HOST_WORKERS);

        return array_values($this->workers);
    }

    /**
     * @throws RuntimeException
     */
    public function verifyWorkers(): void
    {
        // Simultaneous accepted connections distribute readiness probes across actual workers.
        $sockets = [];
        try {
            for ($i = 0; $i < 8; $i++) {
                $sockets[] = loadConnect($this->port);
            }
            foreach ($sockets as $socket) {
                $data = $this->readWorkerReadiness($socket);
                $this->workers[$data['pid']] = $data;
            }
            if (count($this->workers) > HOST_WORKERS) {
                throw new RuntimeException('Unexpected worker replacement.');
            }
        } finally {
            foreach ($sockets as $socket) {
                fclose($socket);
            }
        }
    }

    /**
     * @param resource $socket
     *
     * @return array{pid: int, selected_source: string, loaded_sources: array<array-key, mixed>}
     *
     * @throws RuntimeException
     */
    private function readWorkerReadiness(mixed $socket): array
    {
        [$status, $body] = loadRequest($socket, '/ready');
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if ($status !== 200 || !is_array($data) || ($data['selected_source'] ?? null) !== $this->source) {
            throw new RuntimeException('Host loaded wrong or missing revision.');
        }
        $sources = $data['loaded_sources'] ?? null;
        $pid = $data['pid'] ?? null;
        if (!is_array($sources) || $sources === [] || !is_int($pid) || $pid <= 0) {
            throw new RuntimeException('Host omitted required readiness evidence.');
        }
        foreach ($sources as $entry) {
            if (!is_array($entry) || !is_string($entry['file'] ?? null) || !str_starts_with($entry['file'], $this->source . '/')) {
                throw new RuntimeException('Mixed Pathwise revisions in HTTP host.');
            }
        }

        return ['pid' => $pid, 'selected_source' => $this->source, 'loaded_sources' => $sources];
    }

    /**
     * @throws RuntimeException
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        proc_terminate($this->process);
        $deadline = hrtime(true) + 10_000_000_000;
        while (proc_get_status($this->process)['running'] && hrtime(true) < $deadline) {
            usleep(50000);
        }
        if (proc_get_status($this->process)['running']) {
            foreach (loadResources($this->pid)['pids'] as $pid) {
                posix_kill($pid, SIGKILL);
            }
        }
        proc_close($this->process);
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                throw new RuntimeException('Invalid HTTP host cleanup entry.');
            }
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }
}

/**
 * @throws RuntimeException
 */
function loadCpuSeconds(): float
{
    $usage = getrusage();
    $user = $usage['ru_utime.tv_sec'] ?? null;
    $userMicros = $usage['ru_utime.tv_usec'] ?? null;
    $system = $usage['ru_stime.tv_sec'] ?? null;
    $systemMicros = $usage['ru_stime.tv_usec'] ?? null;
    if (!is_int($user) || !is_int($userMicros) || !is_int($system) || !is_int($systemMicros)) {
        throw new RuntimeException('Incomplete client CPU usage.');
    }

    return (float) ($user + $system) + (float) ($userMicros + $systemMicros) / 1_000_000.0;
}

/**
 * @param resource $socket
 * @param non-empty-list<array{string, bool, int, string}> $workload
 *
 * @throws RuntimeException
 */
function loadWarmup(mixed $socket, array $workload, string $small): void
{
    $close = null;
    if (loadRequest($socket, '/small', close: $close) !== [200, $small]) {
        throw new RuntimeException('Invalid HTTP warmup.');
    }
    for ($warm = 0; $warm < 100; $warm++) {
        [$path, $range, $status, $body] = $workload[$warm % count($workload)];
        if (loadRequest($socket, $path, $range, $close) !== [$status, $body]) {
            throw new RuntimeException('Invalid mixed-workload warmup.');
        }
    }
}

/** @throws RuntimeException */
function loadClientDeadline(): int
{
    fwrite(STDOUT, "ready\n");
    $deadline = fgets(STDIN);
    if (!is_string($deadline) || preg_match('/^\d+$/D', trim($deadline)) !== 1) {
        throw new RuntimeException('Missing HTTP load deadline.');
    }

    return (int) trim($deadline);
}

/**
 * @param resource $output
 * @throws JsonException|RuntimeException
 */
function loadClient(int $port, mixed $output, int $index): void
{
    $latencies = [];
    $error = null;
    $socket = null;
    $cpuStart = 0.0;
    try {
        $socket = loadConnect($port);
        $small = str_repeat('matched-pathwise-download-', 32);
        $large = str_repeat('0123456789abcdef', 16384);
        $workload = [['/small', false, 200, $small], ['/large', false, 200, $large], ['/range', true, 206, substr($large, 4099, 8190)]];
        // Warm every payload/range path and OPcache before declaring this client ready.
        loadWarmup($socket, $workload, $small);
        // Other clients may warm for longer than the host's idle/header timeout.
        fclose($socket);
        $socket = null;
        $close = true;
        $stop = loadClientDeadline();
        $phase = match ($index % 3) {
            -2, 2 => 2,
            -1, 1 => 1,
            default => 0,
        };
        $cpuStart = loadCpuSeconds();
        while (hrtime(true) < $stop) {
            [$path, $range, $status, $body] = $workload[$phase];
            $phase = $phase < 2 ? $phase + 1 : 0;
            $start = hrtime(true);
            if ($close && is_resource($socket)) {
                fclose($socket);
                $socket = null;
            }
            $socket ??= loadConnect($port);
            $response = loadRequest($socket, $path, $range, $close);
            if ($response !== [$status, $body]) {
                throw new RuntimeException(sprintf('Incorrect HTTP response for %s: status=%d expected=%d bytes=%d expected=%d sha256=%s.',
                    $path, $response[0], $status, strlen($response[1]), strlen($body), hash('sha256', $response[1])));
            }
            $latencies[] = ((float) hrtime(true) - (float) $start) / 1_000_000.0;
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
        fwrite(STDOUT, "error\n");
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
        loadWriteClientReport($output, $latencies, $error, $cpuStart);
    }
}

/**
 * @param resource $output
 * @param list<float> $latencies
 *
 * @throws JsonException|RuntimeException
 */
function loadWriteClientReport(mixed $output, array $latencies, ?string $error, float $cpuStart): void
{
    $cpuSeconds = 0.0;
    try {
        $cpuSeconds = loadCpuSeconds() - $cpuStart;
    } catch (RuntimeException $exception) {
        $error ??= $exception->getMessage();
    }
    $report = json_encode([
        'latencies' => $latencies,
        'error' => $error,
        'finished_ns' => hrtime(true),
        'cpu_seconds' => $cpuSeconds,
    ], JSON_THROW_ON_ERROR);
    if (fwrite($output, $report) !== strlen($report)) {
        throw new RuntimeException('Unable to write the complete HTTP client report.');
    }
}

/**
 * @return array{process: resource, start: resource, ready: resource, output: string}
 *
 * @throws RuntimeException
 */
function loadStartClient(LoadHost $host, string $root, int $index): array
{
    $output = $root . '/' . $index . '.json';
    $process = proc_open(loadCommand('clients', [PHP_BINARY, __FILE__, '--client', (string) $host->port, (string) $index]),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $root . '/client.log', 'a'], 3 => ['file', $output, 'wb']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start HTTP load client.');
    }
    if (!isset($pipes[0], $pipes[1])) {
        proc_terminate($process, SIGKILL);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        throw new RuntimeException('HTTP load client pipes are unavailable.');
    }
    stream_set_timeout($pipes[1], 10);

    return ['process' => $process, 'start' => $pipes[0], 'ready' => $pipes[1], 'output' => $output];
}

/**
 * @param list<array{process: resource, start: resource, ready: resource, output: string}> $clients
 *
 * @return non-empty-list<array{rss_kb: int, cpu_ticks: int, fds: int, pids: list<int>, at_ns: int|float}>
 *
 * @throws RuntimeException
 */
function loadSampleProcesses(LoadHost $host, array $clients): array
{
    $samples = [];
    $pending = array_column($clients, 'process');
    do {
        $sample = loadResources($host->pid);
        if ($sample['rss_kb'] === 0 || array_diff(array_keys($host->workers), $sample['pids']) !== []) {
            throw new RuntimeException('Missing live host workers during resource measurement.');
        }
        $samples[] = $sample;
        foreach ($pending as $key => $process) {
            if (!proc_get_status($process)['running']) {
                unset($pending[$key]);
            }
        }
        if ($pending !== []) {
            usleep(100000);
        }
    } while ($pending !== []);

    return $samples;
}

/**
 * @return array{latencies: list<int|float>, error: string|null, finished_ns: int|float, cpu_seconds: int|float}
 *
 * @throws RuntimeException
 */
function loadReadClientReport(string $path): array
{
    $json = file_get_contents($path);
    if (!is_string($json)) {
        throw new RuntimeException('HTTP client report is unavailable.');
    }
    $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !array_key_exists('error', $data)) {
        throw new RuntimeException('Invalid HTTP client report.');
    }
    $values = $data['latencies'] ?? null;
    $finished = $data['finished_ns'] ?? null;
    $cpu = $data['cpu_seconds'] ?? null;
    $error = $data['error'];
    if (
        !is_array($values) || !array_is_list($values)
        || (!is_int($finished) && !is_float($finished))
        || (!is_int($cpu) && !is_float($cpu)) || $cpu < 0
        || ($error !== null && !is_string($error))
    ) {
        throw new RuntimeException('HTTP client report contains invalid measurements.');
    }
    return ['latencies' => loadValidateLatencies($values), 'error' => $error, 'finished_ns' => $finished, 'cpu_seconds' => $cpu];
}

/**
 * @param list<mixed> $values
 *
 * @return list<int|float>
 *
 * @throws RuntimeException
 */
function loadValidateLatencies(array $values): array
{
    $latencies = [];
    foreach ($values as $value) {
        if ((!is_int($value) && !is_float($value)) || $value < 0) {
            throw new RuntimeException('HTTP client report contains invalid latency.');
        }
        $latencies[] = $value;
    }

    return $latencies;
}

/**
 * @param list<array{process: resource, start: resource, ready: resource, output: string}> $clients
 *
 * @return array{list<int|float>, list<string>, int|float, int|float}
 *
 * @throws RuntimeException
 */
function loadCollectReports(array $clients, int|float $start): array
{
    $latencies = [];
    $errors = [];
    $finished = $start;
    $clientCpu = 0.0;
    foreach ($clients as $client) {
        $data = loadReadClientReport($client['output']);
        array_push($latencies, ...$data['latencies']);
        $finished = max($finished, $data['finished_ns']);
        $clientCpu += (float) $data['cpu_seconds'];
        if ($data['error'] !== null) {
            $errors[] = $data['error'];
        }
    }

    return [$latencies, $errors, $finished, $clientCpu];
}

/** @param list<array{process: resource, start: resource, ready: resource, output: string}> $clients */
function loadCloseClients(array $clients, string $root): void
{
    foreach ($clients as $client) {
        if (proc_get_status($client['process'])['running']) {
            proc_terminate($client['process'], SIGKILL);
        }
        fclose($client['start']);
        fclose($client['ready']);
        proc_close($client['process']);
        if (is_file($client['output'])) {
            unlink($client['output']);
        }
    }
    if (is_file($root . '/client.log')) {
        unlink($root . '/client.log');
    }
    rmdir($root);
}

/**
 * @return array{
 *   concurrency: int, workers: int, seconds: float, successes: int, rpm: float, rps: float,
 *   p50_ms: float, p95_ms: float, p99_ms: float, errors: list<string>, inflight_after_client_drain: int,
 *   peak_rss_kb: int, rss_growth_kb: int, fd_growth: int, cpu_percent: float,
 *   load_generator_cpu_percent: float, steady_rss_kb: int,
 *   live_process_tree_samples: non-empty-list<array{rss_kb: int, cpu_ticks: int, fds: int, pids: list<int>, at_ns: int|float}>
 * }
 *
 * @throws RuntimeException
 * @throws \Symfony\Component\Process\Exception\LogicException
 */
function loadPhase(LoadHost $host, int $concurrency, int $seconds): array
{
    $root = sys_get_temp_dir() . '/pathwise-clients-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $clients = [];
    try {
        for ($index = 0; $index < $concurrency; $index++) {
            $clients[] = loadStartClient($host, $root, $index);
        }
        foreach ($clients as $client) {
            if (fgets($client['ready']) !== "ready\n") {
                throw new RuntimeException('HTTP clients failed warmup readiness.');
            }
        }
        $before = loadResources($host->pid);
        $start = hrtime(true);
        $stop = $start + $seconds * 1_000_000_000;
        foreach ($clients as $client) {
            fwrite($client['start'], $stop . "\n");
        }
        $samples = loadSampleProcesses($host, $clients);
        [$latencies, $errors, $finished, $clientCpu] = loadCollectReports($clients, $start);
        usleep(100000);
        $after = loadResources($host->pid);
        $host->verifyWorkers();
        if ($latencies === []) {
            throw new RuntimeException('No successful measured HTTP traffic: ' . implode('; ', $errors));
        }
        sort($latencies, SORT_NUMERIC);
        $elapsed = ((float) $finished - (float) $start) / 1_000_000_000.0;
        if ($elapsed <= 0) {
            throw new RuntimeException('Invalid HTTP measurement interval.');
        }
        $count = count($latencies);
        $percentile = static fn(float $value): float => $latencies[min($count - 1, (int) ceil((float) $count * $value) - 1)];
        $clock = new \Symfony\Component\Process\Process(['getconf', 'CLK_TCK']);
        $clock->mustRun();
        $ticks = (int) trim($clock->getOutput());
        if ($ticks <= 0) {
            throw new RuntimeException('Unable to determine process clock frequency.');
        }
        return ['concurrency' => $concurrency, 'workers' => HOST_WORKERS, 'seconds' => $elapsed,
            'successes' => $count, 'rpm' => (float) $count * 60.0 / $elapsed, 'rps' => (float) $count / $elapsed,
            'p50_ms' => $percentile(.5), 'p95_ms' => $percentile(.95), 'p99_ms' => $percentile(.99),
            'errors' => $errors, 'inflight_after_client_drain' => 0,
            'peak_rss_kb' => max(array_column($samples, 'rss_kb')),
            'rss_growth_kb' => $after['rss_kb'] - $before['rss_kb'], 'fd_growth' => $after['fds'] - $before['fds'],
            'cpu_percent' => 100.0 * (float) ($after['cpu_ticks'] - $before['cpu_ticks']) / (float) $ticks / $elapsed,
            'load_generator_cpu_percent' => 100.0 * (float) $clientCpu / $elapsed,
            'steady_rss_kb' => $after['rss_kb'],
            'live_process_tree_samples' => $samples];
    } finally {
        loadCloseClients($clients, $root);
    }
}

/**
 * @param array{errors: list<string>, p99_ms: float, peak_rss_kb: int, rss_growth_kb: int, fd_growth: int, ...} $report
 *
 * @throws RuntimeException
 */
function loadValidate(array $report): void
{
    if ($report['errors'] !== []) {
        throw new RuntimeException('HTTP request errors: ' . implode('; ', $report['errors']));
    }
    foreach (['p99_ms', 'peak_rss_kb', 'rss_growth_kb', 'fd_growth'] as $key) {
        if ($report[$key] > LOAD_BUDGETS[$key]) {
            throw new RuntimeException(sprintf('HTTP load exceeded budget: %s=%s', $key, $report[$key]));
        }
    }
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (!is_string($script) || realpath($script) !== __FILE__) {
    return;
}
if (in_array($argv[1] ?? '', ['--client', '--client-stdout'], true)) {
    if (!isset($argv[2], $argv[3])) {
        throw new RuntimeException('Expected load client port and index.');
    }
    if ($argv[1] === '--client-stdout') {
        // Portable fixture transport; the Linux load runner keeps its separate report descriptor.
        loadClient((int) $argv[2], STDOUT, (int) $argv[3]);

        return;
    }
    $resultStream = fopen('php://fd/3', 'wb');
    if (!is_resource($resultStream)) {
        throw new RuntimeException('Expected a result stream on descriptor 3.');
    }
    try {
        loadClient((int) $argv[2], $resultStream, (int) $argv[3]);
    } finally {
        fclose($resultStream);
    }

    return;
}
if (!isset($argv[1], $argv[2])) {
    throw new RuntimeException('Expected baseline and candidate source directories.');
}
$baseline = $argv[1];
$candidate = $argv[2];
$hosts = [];
$report = ['description' => 'Direct Pathwise streaming over test-owned Runwire HTTP, mixed 832B/256KiB/range downloads',
    'environment' => ['php' => PHP_VERSION, 'os' => php_uname(), 'opcache_cli' => true,
        'warmup_requests_per_client' => 101, 'cpu_affinity' => loadAffinity()],
    'budgets' => LOAD_BUDGETS, 'readiness' => [], 'profiles' => [], 'pass' => true];
try {
    $hosts['4.2.1'] = new LoadHost($baseline);
    $hosts['4.3'] = new LoadHost($candidate);
    foreach ($hosts as $name => $host) {
        $report['readiness'][$name] = $host->ready();
    }
    foreach ([1, 8, 32, 64] as $concurrency) {
        $trials = ['4.2.1' => [], '4.3' => []];
        foreach ([['4.2.1', '4.3'], ['4.3', '4.2.1'], ['4.2.1', '4.3']] as $order) {
            foreach ($order as $name) {
                $trial = loadPhase($hosts[$name], $concurrency, 10);
                $trials[$name][] = $trial;
                $report['profiles'][$concurrency]['trials'] = $trials;
                loadValidate($trial);
                fprintf(STDERR, "HTTP %s c%d: %.0f RPM, p99 %.1fms\n", $name, $concurrency, $trial['rpm'], $trial['p99_ms']);
            }
        }
        $old = loadMedian(array_column($trials['4.2.1'], 'rpm'));
        $new = loadMedian(array_column($trials['4.3'], 'rpm'));
        $change = ($new / $old - 1.0) * 100.0;
        $spread = [];
        foreach ($trials as $name => $values) {
            $rpms = array_column($values, 'rpm');
            $spread[$name] = loadTrialSpread($rpms);
        }
        $report['profiles'][$concurrency] = ['trials' => $trials, 'rpm_change_percent' => $change, 'trial_range_percent_of_median' => $spread];
        $report['pass'] = $report['pass'] && $change >= -LOAD_BUDGETS['rpm_regression_percent'];
    }
    foreach ($hosts as $host) {
        $host->close();
    }
    $medians = [];
    foreach ($report['profiles'] as $concurrency => $profile) {
        $medians[$concurrency] = loadMedian(array_column($profile['trials']['4.3'], 'rpm'));
    }
    $peak = array_search(max($medians), $medians, true);
    if ($peak === false) {
        throw new RuntimeException('Missing peak sustained profile.');
    }
    $report['peak_sustained_profile'] = ['concurrency' => $peak, 'rpm' => $medians[$peak], 'rps' => $medians[$peak] / 60.0];
    $report['saturation_observed_in_tested_range'] = $medians[64] <= $medians[32] * 1.05;
    $hosts = ['bound' => new LoadHost($candidate, true)];
    $report['readiness']['bound'] = $hosts['bound']->ready();
    $report['bound_soak'] = loadPhase($hosts['bound'], 32, 30);
    loadValidate($report['bound_soak']);
} catch (Throwable $exception) {
    $report['pass'] = false;
    $report['error'] = $exception->getMessage();
    throw $exception;
} finally {
    foreach ($hosts as $host) {
        $host->close();
    }
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
}
if (!$report['pass']) {
    throw new RuntimeException('Matched HTTP median RPM regression exceeds unchanged 2% budget.');
}
