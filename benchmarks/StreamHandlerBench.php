<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Benchmarks;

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
#[Bench\Iterations(4)]
#[Bench\Revs(40)]
#[Bench\AfterMethods(['tearDown'])]
final class StreamHandlerBench
{
    private string $baseDir;

    private string $downloadFilePath;

    private DownloadProcessor $downloadProcessor;

    private UploadProcessor $uploadProcessor;

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \RuntimeException|\InvalidArgumentException
     */
    public function __construct()
    {
        $this->baseDir = PathHelper::normalize(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pathwise_stream_bench_' . uniqid('', true));
        $uploadDir = PathHelper::join($this->baseDir, 'uploads');
        $downloadsDir = PathHelper::join($this->baseDir, 'downloads');

        FlysystemHelper::createDirectory($uploadDir);
        FlysystemHelper::createDirectory($downloadsDir);

        $this->downloadFilePath = PathHelper::join($downloadsDir, 'dataset.txt');
        FlysystemHelper::write($this->downloadFilePath, str_repeat('download-content' . PHP_EOL, 64));

        $this->uploadProcessor = new UploadProcessor();
        $this->uploadProcessor->setDirectorySettings($uploadDir, false);
        $this->uploadProcessor->setValidationSettings([], 2 * 1024 * 1024);

        $this->downloadProcessor = new DownloadProcessor();
        $this->downloadProcessor->setAllowedRoots([$this->baseDir]);
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function tearDown(): void
    {
        if (FlysystemHelper::directoryExists($this->baseDir)) {
            FlysystemHelper::deleteDirectory($this->baseDir);
        }
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException|\Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \LogicException|\Throwable|\League\Flysystem\FilesystemException
     */
    public function benchPrepareDownloadMetadata(): void
    {
        $this->downloadProcessor->prepareDownload($this->downloadFilePath, 'dataset.txt', null);
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Pathwise\Exceptions\UploadException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \Throwable
     */
    public function benchProcessUpload(): void
    {
        $tmpUpload = tempnam(sys_get_temp_dir(), 'pathwise_upload_bench_');
        if (!is_string($tmpUpload)) {
            return;
        }

        file_put_contents($tmpUpload, str_repeat('upload-payload', 128));

        try {
            $size = filesize($tmpUpload);
            $destination = $this->uploadProcessor->ingestFile([
                'error' => UPLOAD_ERR_OK,
                'size' => $size === false ? 0 : $size,
                'tmp_name' => $tmpUpload,
                'name' => 'payload.txt',
            ]);
            FlysystemHelper::delete($destination);
        } finally {
            if (is_file($tmpUpload)) {
                unlink($tmpUpload);
            }
        }
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException|\LogicException|\Throwable
     */
    public function benchStreamDownload(): void
    {
        $output = fopen('php://temp', 'w+b');
        if (!is_resource($output)) {
            return;
        }

        try {
            $this->downloadProcessor->streamDownload($this->downloadFilePath, $output);
        } finally {
            fclose($output);
        }
    }
}
