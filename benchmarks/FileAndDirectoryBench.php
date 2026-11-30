<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Benchmarks;

use Infocyph\Pathwise\DirectoryManager\DirectoryOperations;
use Infocyph\Pathwise\FileManager\FileOperations;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks are discovered and invoked by PHPBench.
 *
 * @api
 */
#[Bench\Iterations(5)]
#[Bench\Revs(120)]
#[Bench\AfterMethods(['tearDown'])]
final class FileAndDirectoryBench
{
    private string $baseDir;

    private string $expectedChecksum;

    private string $filePath;

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function __construct()
    {
        $this->baseDir = PathHelper::normalize(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pathwise_file_dir_bench_' . uniqid('', true));
        FlysystemHelper::createDirectory($this->baseDir);

        $logsDir = PathHelper::join($this->baseDir, 'logs');
        $exportsDir = PathHelper::join($this->baseDir, 'exports');
        FlysystemHelper::createDirectory($logsDir);
        FlysystemHelper::createDirectory($exportsDir);

        for ($i = 0; $i < 6; $i++) {
            FlysystemHelper::write(
                PathHelper::join($logsDir, sprintf('entry_%02d.log', $i)),
                'benchmark-log-' . $i,
            );
        }

        for ($i = 0; $i < 6; $i++) {
            FlysystemHelper::write(
                PathHelper::join($exportsDir, sprintf('report_%02d.txt', $i)),
                str_repeat('report-line-' . $i . PHP_EOL, 10),
            );
        }

        $this->filePath = PathHelper::join($this->baseDir, 'exports', 'report_00.txt');
        $this->expectedChecksum = hash('sha256', FlysystemHelper::read($this->filePath));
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
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\UnsupportedStorageOperationException
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function benchDirectoryFindTxtFiles(): void
    {
        $directory = new DirectoryOperations($this->baseDir);
        $directory->find(['extension' => 'txt']);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function benchDirectoryListContentsDetailed(): void
    {
        $directory = new DirectoryOperations($this->baseDir);
        $directory->listContents(true);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function benchDirectorySize(): void
    {
        $directory = new DirectoryOperations($this->baseDir);
        $directory->size();
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException|\Infocyph\Pathwise\Exceptions\FileAccessException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function benchFileReadAndVerifyChecksum(): void
    {
        $file = new FileOperations($this->filePath);
        $file->read();
        $file->verifyChecksum($this->expectedChecksum, 'sha256');
    }
}
