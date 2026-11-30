<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The launcher selects a trusted checkout through the child process working directory.
$source = realpath('.');
$iterations = (int) ($argv[1] ?? 2000);
if ($source === false || !is_dir($source . '/StreamHandler') || $iterations < 200) {
    throw new RuntimeException('Benchmark expects a Pathwise source working directory and at least 200 requests.');
}
$sourcePrefix = rtrim($source, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
// Prepend a strict source loader: an optimized Composer class map must never select the other revision.
$prefix = 'Infocyph\\Pathwise\\';
$sourceLoader = new Composer\Autoload\ClassLoader();
$sourceLoader->setPsr4($prefix, $sourcePrefix);
spl_autoload_register(static function (string $class) use ($prefix, $sourcePrefix, $sourceLoader): void {
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $candidate = $sourceLoader->findFile($class);
    $file = $candidate === false ? false : realpath($candidate);
    if ($file === false || !str_starts_with($file, $sourcePrefix) || !is_file($file)) {
        throw new RuntimeException("Selected Pathwise revision has no class: {$class}");
    }
    $sourceLoader->addClassMap([$class => $file]);
    $sourceLoader->loadClass($class);
}, true, true);

/**
 * @return array<string, array{file: string, sha256: string}>
 *
 * @throws RuntimeException
 */
function benchmarkSources(string $source): array
{
    $result = [];
    foreach (array_merge(get_declared_classes(), get_declared_traits()) as $class) {
        if (!str_starts_with($class, 'Infocyph\\Pathwise\\')) {
            continue;
        }
        $reflected = (new ReflectionClass($class))->getFileName();
        $file = is_string($reflected) ? realpath($reflected) : false;
        if ($file === false || !str_starts_with($file, $source . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("Benchmark loaded Pathwise outside the selected revision: {$class}");
        }
        $sha256 = hash_file('sha256', $file);
        if (!is_string($sha256)) {
            throw new RuntimeException('Unable to fingerprint benchmark source.');
        }
        $result[$class] = ['file' => $file, 'sha256' => $sha256];
    }
    ksort($result);

    return $result;
}

if (($argv[2] ?? '') === '--verify-source') {
    class_exists(\Infocyph\Pathwise\StreamHandler\DownloadProcessor::class);
    class_exists(\Infocyph\Pathwise\StreamHandler\PublicFileResolver::class);
    fwrite(STDOUT, json_encode(benchmarkSources($source), JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}

use Infocyph\Pathwise\Integration\Runwire\RunwireExecutionContext;
use Infocyph\Pathwise\StreamHandler\DownloadProcessor;
use Infocyph\Pathwise\StreamHandler\PublicFileResolver;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Server;

$serving = ($argv[2] ?? '') === '--serve';
$root = sys_get_temp_dir() . '/pathwise-perf-' . bin2hex(random_bytes(6));
if ($serving) {
    $hostId = (int) ($argv[6] ?? 0);
    $port = (int) ($argv[3] ?? 0);
    if ($hostId < 1 || $port < 1 || $port > 65_535) {
        throw new RuntimeException('HTTP benchmark requires an owned fixture ID and a valid port.');
    }
    $parent = sys_get_temp_dir() . '/pathwise-load-' . $hostId;
    if (!is_dir($parent) || is_link($parent)) {
        throw new RuntimeException('HTTP benchmark fixture directory is unavailable.');
    }
    $root = $parent . '/fixture';
}
mkdir($root . '/public/assets', 0700, true);
$content = str_repeat('matched-pathwise-download-', 32);
file_put_contents($root . '/public/assets/fixture.txt', $content);

try {
    $download = new DownloadProcessor();
    $download->setAllowedRoots([$root . '/public']);
    $publicFiles = new PublicFileResolver();
    if ($serving) {
        file_put_contents($root . '/public/assets/large.bin', str_repeat('0123456789abcdef', 16_384));
        class_exists(\Infocyph\Pathwise\StreamHandler\PublicFileResolver::class);
        $loadedSources = benchmarkSources($source);
        $bound = ($argv[5] ?? 'unbound') === 'bound';
        $handler = static function (HttpRequest $incoming, ResponseWriterInterface $writer) use ($download, $publicFiles, $root, $source, $loadedSources, $bound): void {
            if ($incoming->target === '/ready') {
                $writer->end(json_encode(['pid' => getmypid(), 'selected_source' => $source, 'loaded_sources' => $loadedSources], JSON_THROW_ON_ERROR));

                return;
            }
            $relative = match ($incoming->target) {
                '/small' => 'assets/fixture.txt',
                '/large', '/range' => 'assets/large.bin',
                default => throw new RuntimeException('Unknown host benchmark workload.'),
            };
            $path = $publicFiles->resolve($root . '/public', $relative)->path;
            $operation = static function (DownloadProcessor $owner) use ($incoming, $path, $writer): void {
                $prepared = $owner->prepareDownload($path, rangeHeader: $incoming->headers->first('range'));
                if (!$writer->start($prepared->status, Headers::fromArray($prepared->headers))->accepted()) {
                    throw new RuntimeException('HTTP host rejected response headers.');
                }
                foreach ($owner->streamChunks($prepared) as $chunk) {
                    if (!$writer->write($chunk)->accepted()) {
                        throw new RuntimeException('HTTP host rejected a bounded response chunk.');
                    }
                }
                if (!$writer->end()->accepted()) {
                    throw new RuntimeException('HTTP host rejected response completion.');
                }
            };
            if ($bound) {
                $download->withRunwire(new RunwireExecutionContext($incoming->context->runtime(), $incoming->context), $operation);
            } else {
                $operation($download);
            }
        };
        Runtime::create(new RuntimeOptions(driver: RuntimeDriver::NATIVE))
            ->listen(Server::http('127.0.0.1:' . $port, $handler)->withWorkers((int) ($argv[4] ?? 2)))
            ->run();

        return;
    }
    $sample = static function () use ($download, $publicFiles, $root, $content): float {
        $started = hrtime(true);
        $path = $publicFiles->resolve($root . '/public', 'assets/fixture.txt')->path;
        $prepared = $download->prepareDownload($path);
        $body = implode('', iterator_to_array($download->streamChunks($prepared), false));
        if ($prepared->status !== 200 || $body !== $content) {
            throw new RuntimeException('Incorrect Pathwise download; benchmark aborted.');
        }

        return (hrtime(true) - $started) / 1_000_000;
    };
    for ($i = 0; $i < 200; $i++) {
        $sample();
    }
    $loadedSources = benchmarkSources($source);

    $latencies = [];
    $started = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $latencies[] = $sample();
    }
    $elapsed = ((float) hrtime(true) - (float) $started) / 1_000_000_000.0;
    sort($latencies, SORT_NUMERIC);
    $index = static fn(float $percent): int => min($iterations - 1, (int) ceil(($percent / 100.0) * (float) $iterations) - 1);
    $memoryStatus = file_get_contents('/proc/self/status');
    preg_match('/^VmHWM:\\s+(\\d+)\\s+kB/m', is_string($memoryStatus) ? $memoryStatus : '', $rssMatches);
    $report = [
        'requests' => $iterations,
        'seconds' => $elapsed,
        'rpm' => 60.0 * (float) $iterations / $elapsed,
        'median_ms' => $latencies[$index(50.0)],
        'p95_ms' => $latencies[$index(95.0)],
        'p99_ms' => $latencies[$index(99.0)],
        'peak_rss_kb' => isset($rssMatches[1]) ? (int) $rssMatches[1] : null,
        'successes' => $iterations,
        'host' => 'Direct Pathwise public-file resolution and download (in-process, synthetic)',
        'selected_source' => $source,
        'loaded_sources' => $loadedSources,
    ];
    fwrite(STDOUT, json_encode($report, JSON_THROW_ON_ERROR) . "\n");
} finally {
    if (is_file($root . '/public/assets/large.bin')) {
        unlink($root . '/public/assets/large.bin');
    }
    unlink($root . '/public/assets/fixture.txt');
    rmdir($root . '/public/assets');
    rmdir($root . '/public');
    rmdir($root);
}
