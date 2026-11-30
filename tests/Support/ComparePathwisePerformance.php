<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/PathwiseHostLoad.php';

use Symfony\Component\Process\Process;

if (!isset($argv[1], $argv[2])) {
    throw new RuntimeException('Expected baseline and candidate source directories.');
}
$baseline = $argv[1];
$candidate = $argv[2];
$trials = ['4.2.1' => [], '4.3' => []];
foreach ([['4.2.1', '4.3'], ['4.3', '4.2.1'], ['4.2.1', '4.3']] as $order) {
    foreach ($order as $name) {
        $source = realpath($name === '4.2.1' ? $baseline : $candidate);
        if ($source === false || !is_dir($source)) {
            throw new RuntimeException('Benchmark source directory is unavailable.');
        }

        $process = new Process(loadCommand('host', [PHP_BINARY, '-d', 'opcache.enable_cli=0', __DIR__ . '/PathwiseHostBenchmark.php', '2000']), $source);
        $process->mustRun();
        $data = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['selected_source'] ?? null) !== $source || ($data['successes'] ?? null) !== 2000) {
            throw new RuntimeException('Wrong revision or insufficient successful host requests.');
        }
        $loadedSources = $data['loaded_sources'] ?? null;
        if (!is_array($loadedSources) || $loadedSources === []) {
            throw new RuntimeException('Benchmark did not report loaded source files.');
        }
        foreach ($loadedSources as $entry) {
            if (!is_array($entry) || !is_string($entry['file'] ?? null) || !str_starts_with($entry['file'], $source . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Mixed source revisions in benchmark.');
            }
        }
        $rpm = $data['rpm'] ?? null;
        $p95 = $data['p95_ms'] ?? null;
        $p99 = $data['p99_ms'] ?? null;
        $rss = $data['peak_rss_kb'] ?? null;
        if (
            (!is_int($rpm) && !is_float($rpm)) || $rpm <= 0
            || (!is_int($p95) && !is_float($p95)) || $p95 < 0
            || (!is_int($p99) && !is_float($p99)) || $p99 < $p95
            || !is_int($rss) || $rss < 0
        ) {
            throw new RuntimeException('Benchmark returned invalid throughput, latency or RSS metrics.');
        }
        $data['rpm'] = $rpm;
        $data['p95_ms'] = $p95;
        $data['p99_ms'] = $p99;
        $data['peak_rss_kb'] = $rss;
        $trials[$name][] = $data;
        fprintf(STDERR, "%s / trial %d: %.0f RPM, p95=%.3fms, p99=%.3fms, RSS=%dkB\n", $name, count($trials[$name]), $rpm, $p95, $p99, $rss);
    }
}
/**
 * @param list<int|float> $values
 *
 * @throws RuntimeException
 */
function median(array $values): float
{
    if ($values === []) {
        throw new RuntimeException('Cannot calculate a median without samples.');
    }
    sort($values, SORT_NUMERIC);
    $count = count($values);

    return ((float) $values[intdiv($count - 1, 2)] + (float) $values[intdiv($count, 2)]) / 2.0;
}
/**
 * @param 'rpm'|'p95_ms'|'p99_ms'|'peak_rss_kb' $key
 * @param '4.2.1'|'4.3' $name
 */
$measure = static function (string $key, string $name) use ($trials): float {
    $values = [];
    foreach ($trials[$name] as $trial) {
        $value = $trial[$key] ?? null;
        if (!is_int($value) && !is_float($value)) {
            throw new RuntimeException('Missing numeric benchmark metric.');
        }
        $values[] = $value;
    }

    return median($values);
};
$old = $measure('rpm', '4.2.1');
$new = $measure('rpm', '4.3');
$change = ($new / $old - 1.0) * 100.0;
$report = [
    'baseline_tag' => '4.2.1', 'candidate' => 'pull-request checkout',
    'description' => 'Matched direct Pathwise public-file resolution and downloads; HTTP load is measured separately',
    'trial_count' => 3, 'trials' => $trials,
    'cpu_affinity' => loadAffinity(),
    'baseline_median_rpm' => $old, 'candidate_median_rpm' => $new,
    'rpm_change_percent' => $change, 'rpm_regression_limit_percent' => 2.0,
    'median_p95_ms' => array_combine(array_keys($trials), array_map(static fn(string $name): float => $measure('p95_ms', $name), array_keys($trials))),
    'median_p99_ms' => array_combine(array_keys($trials), array_map(static fn(string $name): float => $measure('p99_ms', $name), array_keys($trials))),
    'median_peak_rss_kb' => array_combine(array_keys($trials), array_map(static fn(string $name): float => $measure('peak_rss_kb', $name), array_keys($trials))),
    'pass' => $change >= -2.0,
];
fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
fprintf(STDERR, "Median RPM change: %+.2f%% (unchanged 2%% regression budget)\n", $change);
if (!$report['pass']) {
    throw new RuntimeException('Pathwise median RPM regression exceeds 2%.');
}
