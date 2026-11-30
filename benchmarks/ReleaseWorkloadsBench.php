<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Benchmarks;

use Infocyph\Pathwise\Core\SyncComparison;
use Infocyph\Pathwise\DirectoryManager\DirectoryOperations;
use Infocyph\Pathwise\FileManager\FileOperations;
use Infocyph\Pathwise\FileManager\SafeFileReader;
use Infocyph\Pathwise\Queue\FileJobQueue;
use Infocyph\Pathwise\StreamHandler\DownloadProcessor;
use Infocyph\Pathwise\StreamHandler\UploadProcessor;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks are discovered and invoked by PHPBench.
 *
 * @api
 */
#[Bench\Iterations(1)]
#[Bench\Revs(1)]
#[Bench\AfterMethods(['tearDown'])]
final class ReleaseWorkloadsBench
{
    private string $baseDirectory;

    private string $largeFile;

    private string $sourceDirectory;

    public function __construct()
    {
        $this->baseDirectory = PathHelper::join(sys_get_temp_dir(), 'pathwise_release_bench_' . uniqid('', true));
        $this->sourceDirectory = PathHelper::join($this->baseDirectory, 'source');
        $this->largeFile = PathHelper::join($this->baseDirectory, 'large.bin');
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function tearDown(): void
    {
        if (FlysystemHelper::directoryExists($this->baseDirectory)) {
            FlysystemHelper::deleteDirectory($this->baseDirectory);
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \LogicException|\Throwable
     */
    public function benchChunkAssembly100(): void
    {
        $this->runChunkAssembly(100);
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\QueueException|\InvalidArgumentException|\JsonException
     */
    public function benchQueue100(): void
    {
        $this->runQueueWorkload(100);
    }

    /**
     * @throws \InvalidArgumentException|\Infocyph\Pathwise\Exceptions\FileAccessException|\RuntimeException|\Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \LogicException|\Throwable
     */
    public function benchReader128KiB(): void
    {
        $this->consumeReader(131_072);
    }

    /**
     * @throws \InvalidArgumentException|\Infocyph\Pathwise\Exceptions\FileAccessException|\RuntimeException|\Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \LogicException|\Throwable
     */
    public function benchReader64KiB(): void
    {
        $this->consumeReader(65_536);
    }

    /**
     * @throws \InvalidArgumentException|\Infocyph\Pathwise\Exceptions\FileAccessException|\RuntimeException|\Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \LogicException|\Throwable
     */
    public function benchReader8KiB(): void
    {
        $this->consumeReader(8_192);
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \RuntimeException
     */
    public function benchSyncChecksum1000Files(): void
    {
        $this->runSyncWorkload(SyncComparison::CHECKSUM);
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \RuntimeException
     */
    public function benchSyncSize1000Files(): void
    {
        $this->runSyncWorkload(SyncComparison::SIZE);
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \RuntimeException
     */
    public function benchSyncSizeAndModifiedTime1000Files(): void
    {
        $this->runSyncWorkload(SyncComparison::SIZE_AND_MODIFIED_TIME);
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\RuntimeException|\Throwable
     */
    public function benchTransactionOneUpdate(): void
    {
        $this->runTransactionWorkload(1);
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\RuntimeException|\Throwable
     */
    public function benchTransactionTenUpdates(): void
    {
        $this->runTransactionWorkload(10);
    }

    /**
     * @throws \InvalidArgumentException|\Infocyph\Pathwise\Exceptions\FileAccessException|\RuntimeException|\Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \LogicException|\Throwable
     */
    private function consumeReader(int $chunkSize): void
    {
        $this->createLargeFile();
        $bytes = 0;
        foreach ((new SafeFileReader($this->largeFile))->chunks($chunkSize) as $chunk) {
            $bytes += strlen($chunk);
        }
        if ($bytes !== filesize($this->largeFile)) {
            throw new \RuntimeException('Incomplete benchmark read.');
        }

        $download = new DownloadProcessor();
        $download->setChunkSize($chunkSize);
        $output = fopen('php://temp', 'w+b');
        if (is_resource($output)) {
            $download->streamDownload($this->largeFile, $output);
            fclose($output);
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function createLargeFile(): void
    {
        FlysystemHelper::write($this->largeFile, str_repeat('0123456789abcdef', 512 * 1024));
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \LogicException|\Throwable
     */
    private function runChunkAssembly(int $chunks, bool $reverse = false): void
    {
        $uploadDirectory = PathHelper::join($this->baseDirectory, 'uploads-' . $chunks);
        $temporaryDirectory = PathHelper::join($this->baseDirectory, 'chunks-' . $chunks);
        $uploader = new UploadProcessor();
        $uploader->setDirectorySettings($uploadDirectory, false, $temporaryDirectory);
        $indexes = range(0, $chunks - 1);
        if ($reverse) {
            $indexes = array_reverse($indexes);
        }
        foreach ($indexes as $index) {
            $part = PathHelper::join($this->baseDirectory, "part-{$chunks}-{$index}.tmp");
            FlysystemHelper::write($part, 'x');
            $uploader->processChunkUpload([
                'error' => UPLOAD_ERR_OK,
                'size' => 1,
                'tmp_name' => $part,
                'name' => basename($part),
            ], "bench_{$chunks}", $index, $chunks, 'assembled.txt');
        }
        $uploader->finalizeChunkUpload("bench_{$chunks}");
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\QueueException|\InvalidArgumentException|\JsonException
     */
    private function runQueueWorkload(int $jobs): void
    {
        $queue = new FileJobQueue(PathHelper::join($this->baseDirectory, "queue-{$jobs}.json"), maxJobs: $jobs);
        for ($index = 0; $index < $jobs; $index++) {
            $queue->enqueue('benchmark', ['index' => $index]);
        }
        $queue->process(static function (): void {});
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \RuntimeException
     */
    private function runSyncWorkload(SyncComparison $comparison): void
    {
        FlysystemHelper::createDirectory($this->sourceDirectory);
        for ($index = 0; $index < 1_000; $index++) {
            FlysystemHelper::write(
                PathHelper::join($this->sourceDirectory, sprintf('entry-%04d.txt', $index)),
                str_repeat((string) ($index % 10), 128),
            );
        }
        $target = PathHelper::join($this->baseDirectory, 'sync-' . $comparison->name);
        (new DirectoryOperations($this->sourceDirectory))->syncTo($target, true, null, $comparison);
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\RuntimeException|\Throwable
     */
    private function runTransactionWorkload(int $updates): void
    {
        $this->createLargeFile();
        $path = PathHelper::join($this->baseDirectory, "transaction-{$updates}.bin");
        FlysystemHelper::copy($this->largeFile, $path);
        (new FileOperations($path))->transaction(static function (FileOperations $operations) use ($updates): void {
            for ($index = 0; $index < $updates; $index++) {
                $operations->update(str_repeat((string) ($index % 10), 8 * 1024 * 1024));
            }
        });
    }
}
