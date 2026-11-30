<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Benchmarks;

use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks are discovered and invoked by PHPBench.
 *
 * @api
 */
#[Bench\Iterations(5)]
#[Bench\Revs(80)]
#[Bench\AfterMethods(['tearDown'])]
final class FlysystemHelperBench
{
    private string $baseDir;

    private string $filePath;

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function __construct()
    {
        $this->baseDir = PathHelper::normalize(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pathwise_bench_' . uniqid('', true));
        FlysystemHelper::createDirectory($this->baseDir);

        $this->filePath = PathHelper::join($this->baseDir, 'payload.txt');
        FlysystemHelper::write($this->filePath, str_repeat('Pathwise benchmark payload' . PHP_EOL, 128));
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
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function benchChecksumSha256(): void
    {
        FlysystemHelper::checksum($this->filePath, 'sha256');
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\RuntimeException
     * @throws \InvalidArgumentException
     */
    public function benchCopyThroughCachedLocalResolver(): void
    {
        $destination = PathHelper::join($this->baseDir, 'copy.txt');
        FlysystemHelper::copy($this->filePath, $destination);
        FlysystemHelper::delete($destination);
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function benchFileExistsThroughCachedLocalResolver(): void
    {
        FlysystemHelper::fileExists($this->filePath);
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function benchGetMetadataSizeAndMtime(): void
    {
        FlysystemHelper::size($this->filePath);
        FlysystemHelper::lastModified($this->filePath);
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function benchReadFileContents(): void
    {
        FlysystemHelper::read($this->filePath);
    }
}
