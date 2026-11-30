<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Benchmarks;

use Infocyph\Pathwise\Indexing\ChecksumIndexer;
use Infocyph\Pathwise\Retention\RetentionManager;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks are discovered and invoked by PHPBench.
 *
 * @api
 */
#[Bench\Iterations(5)]
#[Bench\Revs(50)]
#[Bench\AfterMethods(['tearDown'])]
final class DataManagementBench
{
    private string $baseDir;

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function __construct()
    {
        $this->baseDir = PathHelper::normalize(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pathwise_data_ops_bench_' . uniqid('', true));
        FlysystemHelper::createDirectory($this->baseDir);

        // Build a deterministic mixed set with duplicates.
        for ($i = 0; $i < 8; $i++) {
            $content = $i < 4 ? 'duplicate-content' : 'unique-content-' . $i;
            FlysystemHelper::write(
                PathHelper::join($this->baseDir, sprintf('artifact_%02d.txt', $i)),
                $content,
            );
        }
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
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException
     * @throws \RuntimeException
     */
    public function benchApplyRetentionScanOnly(): void
    {
        RetentionManager::apply($this->baseDir, null, null, 'mtime');
    }

    /**
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\FileAccessException
     * @throws \RuntimeException
     */
    public function benchBuildChecksumIndex(): void
    {
        ChecksumIndexer::buildIndex($this->baseDir, 'sha256');
    }

    /**
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\FileAccessException
     * @throws \RuntimeException
     */
    public function benchFindDuplicates(): void
    {
        ChecksumIndexer::findDuplicates($this->baseDir, 'sha256');
    }
}
