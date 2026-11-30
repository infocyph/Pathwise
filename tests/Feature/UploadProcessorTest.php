<?php

declare(strict_types=1);

use Infocyph\Pathwise\Exceptions\FileSizeExceededException;
use Infocyph\Pathwise\Exceptions\UploadException;
use Infocyph\Pathwise\StreamHandler\MalwareScannerInterface;
use Infocyph\Pathwise\StreamHandler\MalwareScanMode;
use Infocyph\Pathwise\StreamHandler\MalwareScanRequest;
use Infocyph\Pathwise\StreamHandler\MalwareScanVerdict;
use Infocyph\Pathwise\StreamHandler\UploadProcessor;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

beforeEach(function () {
    FlysystemHelper::reset();
    $this->uploadProcessor = new UploadProcessor();
    $this->uploadDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('upload dir_~', true);
});

afterEach(function () {
    if (is_dir($this->uploadDir)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->uploadDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                throw new RuntimeException('Unexpected filesystem iterator entry.');
            }

            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->uploadDir);
    }

    FlysystemHelper::reset();
});

test('it throws when naming strategy is invalid', function () {
    expect(fn() => $this->uploadProcessor->setNamingStrategy('uuid'))
        ->toThrow(UploadException::class, 'Invalid naming strategy');
});

test('it throws when upload directory is not configured', function () {
    expect(fn() => $this->uploadProcessor->processUpload(['error' => UPLOAD_ERR_OK]))
        ->toThrow(UploadException::class, 'Upload directory is not set');
});

test('it creates upload directory when configured', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);

    $info = $this->uploadProcessor->getInfo();
    expect(is_dir($this->uploadDir))
        ->toBeTrue()
        ->and($info['uploadDir'])->toContain($this->uploadDir);
});

test('it rejects empty and null-byte directory paths', function (string $path) {
    expect(fn() => $this->uploadProcessor->setDirectorySettings($path))
        ->toThrow(UploadException::class, 'Invalid upload directory path');
})->with(['empty path' => '', 'null-byte path' => "invalid\0path"]);

test('it throws for invalid upload parameters', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);

    expect(fn() => $this->uploadProcessor->processUpload(['error' => [UPLOAD_ERR_OK]]))
        ->toThrow(UploadException::class, 'Invalid file upload parameters');
});

test('it throws when file exceeds configured size', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1);

    $file = [
        'error' => UPLOAD_ERR_OK,
        'size' => 10,
        'tmp_name' => __FILE__,
        'name' => 'oversized.txt',
    ];

    expect(fn() => $this->uploadProcessor->processUpload($file))
        ->toThrow(FileSizeExceededException::class, 'Exceeded file size limit');
});

test('it throws for disallowed mime type before moving upload', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);
    $this->uploadProcessor->setValidationSettings(['image/png'], 1024 * 1024);

    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('upload_mime_', true) . '.txt';
    file_put_contents($tmpFile, 'plain text');

    try {
        $file = [
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'plain.txt',
        ];

        expect(fn() => $this->uploadProcessor->ingestFile($file))
            ->toThrow(UploadException::class, 'Invalid file format');
    } finally {
        if (file_exists($tmpFile)) {
            unlink($tmpFile);
        }
    }
});

test('it configures validation profile presets', function () {
    $this->uploadProcessor->setValidationProfile('document');
    $info = $this->uploadProcessor->getInfo();

    expect($this->uploadProcessor->getValidationProfiles())->toContain('image', 'video', 'document')
        ->and($info['validationProfile'])->toBe('document')
        ->and($info['maxFileSize'])->toBeGreaterThan(1);
});

test('it supports chunked upload and finalize flow', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $this->uploadProcessor->setValidationProfile('document');

    $uploadId = 'session_123';
    $parts = ['hello ', 'chunked ', 'world'];

    foreach ($parts as $index => $partContent) {
        $tempChunkPath = $this->uploadDir . DIRECTORY_SEPARATOR . "chunk_{$index}.part";
        file_put_contents($tempChunkPath, $partContent);

        $result = $this->uploadProcessor->processChunkUpload([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tempChunkPath),
            'tmp_name' => $tempChunkPath,
            'name' => "chunk_{$index}.part",
        ], $uploadId, $index, count($parts), 'merged.txt');

        expect($result->receivedChunks)->toBe($index + 1);
    }

    $finalPath = $this->uploadProcessor->finalizeChunkUpload($uploadId);
    expect(is_file($finalPath))->toBeTrue()
        ->and(file_get_contents($finalPath))->toBe('hello chunked world');
});

test('it exposes malware scanner state in info', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);
    $this->uploadProcessor->setMalwareScanner(new class implements MalwareScannerInterface {
        #[\Override]
        public function scan(MalwareScanRequest $request): MalwareScanVerdict
        {
            unset($request);

            return MalwareScanVerdict::CLEAN;
        }
    });

    expect($this->uploadProcessor->getInfo()['hasMalwareScanner'])->toBeTrue();
});

test('it blocks finalize when malware scan rejects the upload', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $this->uploadProcessor->setValidationProfile('document');

    $uploadId = 'session_malware';
    $tempChunkPath = $this->uploadDir . DIRECTORY_SEPARATOR . 'chunk.part';
    file_put_contents($tempChunkPath, 'unsafe-content');

    $this->uploadProcessor->processChunkUpload([
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($tempChunkPath),
        'tmp_name' => $tempChunkPath,
        'name' => 'chunk.part',
    ], $uploadId, 0, 1, 'merged.txt');

    $this->uploadProcessor->setMalwareScanner(new class implements MalwareScannerInterface {
        #[\Override]
        public function scan(MalwareScanRequest $request): MalwareScanVerdict
        {
            unset($request);

            return MalwareScanVerdict::MALICIOUS;
        }
    });

    expect(fn() => $this->uploadProcessor->finalizeChunkUpload($uploadId))
        ->toThrow(UploadException::class, 'Malware scan rejected the upload.');
});

test('it blocks upload when extension is blocked', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);

    $tmpFile = $this->uploadDir . DIRECTORY_SEPARATOR . uniqid('upload_blocked_', true) . '.tmp';
    file_put_contents($tmpFile, 'content');

    try {
        $file = [
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'payload.php',
        ];

        expect(fn() => $this->uploadProcessor->ingestFile($file))
            ->toThrow(UploadException::class, 'Blocked file extension');
    } finally {
        if (file_exists($tmpFile)) {
            unlink($tmpFile);
        }
    }
});

test('it requires malware scanner in required mode', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);
    $this->uploadProcessor->setMalwareScanMode(MalwareScanMode::REQUIRED);

    $tmpFile = $this->uploadDir . DIRECTORY_SEPARATOR . uniqid('upload_scan_', true) . '.txt';
    file_put_contents($tmpFile, 'plain text');

    try {
        $file = [
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'sample.txt',
        ];

        expect(fn() => $this->uploadProcessor->ingestFile($file))
            ->toThrow(UploadException::class, 'Malware scanner is required but not configured');
    } finally {
        if (file_exists($tmpFile)) {
            unlink($tmpFile);
        }
    }
});

test('it enforces strict content validation for extension and mime agreement', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);
    $this->uploadProcessor->setStrictContentTypeValidation(true);

    $tmpFile = $this->uploadDir . DIRECTORY_SEPARATOR . uniqid('upload_strict_', true) . '.tmp';
    file_put_contents($tmpFile, 'not-a-real-image');

    try {
        $file = [
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'avatar.png',
        ];

        expect(fn() => $this->uploadProcessor->ingestFile($file))
            ->toThrow(UploadException::class, 'File content type does not match extension');
    } finally {
        if (file_exists($tmpFile)) {
            unlink($tmpFile);
        }
    }
});

test('it enforces configured chunk count limit', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $this->uploadProcessor->setChunkLimits(maxChunkCount: 2, maxChunkSize: 0);

    $tempChunkPath = $this->uploadDir . DIRECTORY_SEPARATOR . 'limit_count.part';
    file_put_contents($tempChunkPath, 'abc');

    try {
        expect(fn() => $this->uploadProcessor->processChunkUpload([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tempChunkPath),
            'tmp_name' => $tempChunkPath,
            'name' => 'limit_count.part',
        ], 'session_limit_count', 0, 3, 'merged.txt'))
            ->toThrow(UploadException::class, 'Total chunks exceed configured limit');
    } finally {
        if (file_exists($tempChunkPath)) {
            unlink($tempChunkPath);
        }
    }
});

test('it enforces configured chunk size limit', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $this->uploadProcessor->setChunkLimits(maxChunkCount: 0, maxChunkSize: 2);

    $tempChunkPath = $this->uploadDir . DIRECTORY_SEPARATOR . 'limit_size.part';
    file_put_contents($tempChunkPath, 'abcd');

    try {
        expect(fn() => $this->uploadProcessor->processChunkUpload([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tempChunkPath),
            'tmp_name' => $tempChunkPath,
            'name' => 'limit_size.part',
        ], 'session_limit_size', 0, 1, 'merged.txt'))
            ->toThrow(FileSizeExceededException::class, 'Chunk exceeds configured size limit');
    } finally {
        if (file_exists($tempChunkPath)) {
            unlink($tempChunkPath);
        }
    }
});

test('it rejects unsafe upload ids in chunk flow', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);

    $tempChunkPath = $this->uploadDir . DIRECTORY_SEPARATOR . 'unsafe_id.part';
    file_put_contents($tempChunkPath, 'ok');

    try {
        foreach (['../unsafe', "session\n", "session\r\n"] as $uploadId) {
            expect(fn () => $this->uploadProcessor->processChunkUpload([
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($tempChunkPath),
                'tmp_name' => $tempChunkPath,
                'name' => 'unsafe_id.part',
            ], $uploadId, 0, 1, 'merged.txt'))
                ->toThrow(UploadException::class, 'Invalid upload session id');
        }
    } finally {
        if (file_exists($tempChunkPath)) {
            unlink($tempChunkPath);
        }
    }
});

test('it processes upload to a mounted filesystem path', function () {
    $mountRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('upload_mount_', true);
    mkdir($mountRoot, 0755, true);
    FlysystemHelper::mount('mnt', new Filesystem(new LocalFilesystemAdapter($mountRoot)));

    $this->uploadProcessor->setDirectorySettings('mnt://uploads');
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1024 * 1024);

    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('upload_mount_file_', true) . '.txt';
    file_put_contents($tmpFile, 'mounted-upload-content');

    try {
        $destination = $this->uploadProcessor->ingestFile([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'note.txt',
        ]);

        expect($destination)->toStartWith('mnt://uploads/')
            ->and(FlysystemHelper::fileExists($destination))->toBeTrue()
            ->and(FlysystemHelper::read($destination))->toBe('mounted-upload-content');
    } finally {
        if (file_exists($tmpFile)) {
            unlink($tmpFile);
        }

        FlysystemHelper::unmount('mnt');
        FlysystemHelper::deleteDirectory($mountRoot);
    }
});

test('it finalizes chunk upload on a mounted filesystem path', function (bool $closeAssemblyStream): void {
    $mountRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('chunk_mount_', true);
    mkdir($mountRoot, 0755, true);
    $adapter = new class($mountRoot, $closeAssemblyStream) extends LocalFilesystemAdapter {
        public mixed $assemblyStream = null;

        public function __construct(string $root, private readonly bool $closeAssemblyStream)
        {
            parent::__construct($root);
        }

        /** @param resource $contents */
        #[\Override]
        public function writeStream(string $path, $contents, Config $config): void
        {
            if (!str_starts_with(basename($path), '.assembled_')) {
                parent::writeStream($path, $contents, $config);

                return;
            }

            $this->assemblyStream = $contents;
            try {
                parent::writeStream($path, $contents, $config);
            } finally {
                if ($this->closeAssemblyStream) {
                    fclose($contents);
                }
            }
        }
    };
    FlysystemHelper::mount('mnt', new Filesystem($adapter));

    $this->uploadProcessor->setDirectorySettings('mnt://uploads', false, 'mnt://tmp');
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1024 * 1024);

    $uploadId = 'session_mounted_chunks';
    $parts = ['alpha ', 'beta ', 'gamma'];

    $tempParts = [];

    try {
        foreach ($parts as $index => $content) {
            $tmpPart = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid("chunk_mount_{$index}_", true) . '.part';
            file_put_contents($tmpPart, $content);
            $tempParts[] = $tmpPart;

            $this->uploadProcessor->processChunkUpload([
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($tmpPart),
                'tmp_name' => $tmpPart,
                'name' => "chunk_{$index}.part",
            ], $uploadId, $index, count($parts), 'assembled.txt');
        }

        $destination = $this->uploadProcessor->finalizeChunkUpload($uploadId);

        expect($destination)->toStartWith('mnt://uploads/')
            ->and(FlysystemHelper::fileExists($destination))->toBeTrue()
            ->and(FlysystemHelper::read($destination))->toBe('alpha beta gamma')
            ->and($adapter->assemblyStream)->not->toBeNull()
            ->and(is_resource($adapter->assemblyStream))->toBeFalse();
    } finally {
        foreach ($tempParts as $part) {
            if (file_exists($part)) {
                unlink($part);
            }
        }

        FlysystemHelper::unmount('mnt');
        FlysystemHelper::deleteDirectory($mountRoot);
    }
})->with([true, false]);

test('it processes upload with default filesystem using relative paths', function () {
    $defaultRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('upload_default_', true);
    mkdir($defaultRoot, 0755, true);
    FlysystemHelper::setDefaultFilesystem(new Filesystem(new LocalFilesystemAdapter($defaultRoot)));

    $this->uploadProcessor->setDirectorySettings('uploads');
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1024 * 1024);

    $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('upload_default_file_', true) . '.txt';
    file_put_contents($tmpFile, 'default-filesystem-content');

    try {
        $destination = $this->uploadProcessor->ingestFile([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'relative.txt',
        ]);

        expect(str_starts_with(str_replace('\\', '/', $destination), 'uploads/'))->toBeTrue()
            ->and(FlysystemHelper::fileExists($destination))->toBeTrue()
            ->and(FlysystemHelper::read($destination))->toBe('default-filesystem-content');
    } finally {
        if (file_exists($tmpFile)) {
            unlink($tmpFile);
        }

        FlysystemHelper::clearDefaultFilesystem();
        FlysystemHelper::deleteDirectory($defaultRoot);
    }
});

test('HTTP upload API rejects an ordinary local temporary file', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir);
    $tmpFile = tempnam(sys_get_temp_dir(), 'pathwise_not_http_');
    if ($tmpFile === false) {
        throw new RuntimeException('Unable to allocate the upload fixture.');
    }
    file_put_contents($tmpFile, 'ordinary-file');

    try {
        expect(fn () => $this->uploadProcessor->processUpload([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($tmpFile),
            'tmp_name' => $tmpFile,
            'name' => 'ordinary.txt',
        ]))->toThrow(UploadException::class, 'not a valid HTTP upload');
    } finally {
        if (is_file($tmpFile)) {
            unlink($tmpFile);
        }
    }
});

test('chunk finalization uses the assembled content hash deterministically', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1024);
    $uploadId = 'deterministic_hash';
    foreach (['assembled-', 'content'] as $index => $contents) {
        $part = $this->uploadDir . DIRECTORY_SEPARATOR . "hash_{$index}.part";
        file_put_contents($part, $contents);
        $this->uploadProcessor->processChunkUpload([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($part),
            'tmp_name' => $part,
            'name' => basename($part),
        ], $uploadId, $index, 2, 'payload.txt');
    }

    $destination = $this->uploadProcessor->finalizeChunkUpload($uploadId);
    expect(basename($destination))->toBe('upload_' . hash('sha256', 'assembled-content') . '.txt');
});

test('failed finalization preserves chunks for a retry and removes assembly output', function () {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $part = $this->uploadDir . DIRECTORY_SEPARATOR . 'retry.part';
    file_put_contents($part, 'not-a-png');
    $this->uploadProcessor->processChunkUpload([
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($part),
        'tmp_name' => $part,
        'name' => 'retry.part',
    ], 'retry_session', 0, 1, 'image.png');

    expect(fn () => $this->uploadProcessor->finalizeChunkUpload('retry_session'))
        ->toThrow(UploadException::class)
        ->and(is_file($this->uploadDir . DIRECTORY_SEPARATOR . 'pathwise_chunks'
            . DIRECTORY_SEPARATOR . 'retry_session' . DIRECTORY_SEPARATOR . 'chunk_000000.part'))->toBeTrue()
        ->and(glob($this->uploadDir . DIRECTORY_SEPARATOR . 'upload_*.png'))->toBe([]);
});

test('chunk sessions enforce the cumulative upload limit before persisting replacement or finalizing', function (): void {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $this->uploadProcessor->setValidationSettings(['text/plain'], 5);
    $uploadId = 'bounded_chunk_session';
    $source = static fn (string $content): \Infocyph\Pathwise\StreamHandler\UploadSource
        => \Infocyph\Pathwise\StreamHandler\UploadSource::fromMover(
            static function (string $target) use ($content): void {
                file_put_contents($target, $content);
            },
            clientFilename: 'chunk.part',
        );

    $initial = $this->uploadProcessor->processChunkUploadSource(
        $source('abc'), $uploadId, 0, 2, 'merged.txt',
    );
    $chunkRoot = $this->uploadDir . DIRECTORY_SEPARATOR . 'pathwise_chunks'
        . DIRECTORY_SEPARATOR . $uploadId;

    expect($initial->receivedChunks)->toBe(1)
        ->and(file_get_contents($chunkRoot . DIRECTORY_SEPARATOR . 'chunk_000000.part'))->toBe('abc');

    expect(fn () => $this->uploadProcessor->processChunkUploadSource(
        $source('def'), $uploadId, 1, 2, 'merged.txt',
    ))->toThrow(FileSizeExceededException::class, 'Exceeded file size limit')
        ->and(is_file($chunkRoot . DIRECTORY_SEPARATOR . 'chunk_000001.part'))->toBeFalse()
        ->and(file_get_contents($chunkRoot . DIRECTORY_SEPARATOR . 'chunk_000000.part'))->toBe('abc');

    $this->uploadProcessor->processChunkUploadSource($source('ab'), $uploadId, 0, 2, 'merged.txt');
    $this->uploadProcessor->processChunkUploadSource($source('def'), $uploadId, 1, 2, 'merged.txt');
    $destination = $this->uploadProcessor->finalizeChunkUpload($uploadId);

    expect(file_get_contents($destination))->toBe('abdef');
});

test('zero and upload chunk session IDs retain distinct manifests and payloads', function (): void {
    $this->uploadProcessor->setDirectorySettings($this->uploadDir, false, $this->uploadDir);
    $source = static fn (string $content): \Infocyph\Pathwise\StreamHandler\UploadSource
        => \Infocyph\Pathwise\StreamHandler\UploadSource::fromMover(
            static function (string $target) use ($content): void {
                file_put_contents($target, $content);
            },
            clientFilename: 'chunk.part',
        );

    $zero = $this->uploadProcessor->processChunkUploadSource($source('zero'), '0', 0, 1, 'zero.txt');
    $other = $this->uploadProcessor->processChunkUploadSource($source('other'), 'upload', 0, 1, 'other.txt');

    expect($zero->complete)->toBeTrue()->and($other->complete)->toBeTrue();

    $zeroPath = $this->uploadProcessor->finalizeChunkUpload('0');
    $otherPath = $this->uploadProcessor->finalizeChunkUpload('upload');

    expect(file_get_contents($zeroPath))->toBe('zero')
        ->and(file_get_contents($otherPath))->toBe('other');
});

test('remote hash collision compares actual bytes rather than adapter checksums', function (): void {
    $adapter = new class($this->uploadDir . DIRECTORY_SEPARATOR . 'remote') extends LocalFilesystemAdapter {
        #[\Override]
        public function checksum(string $path, Config $config): string
        {
            unset($path, $config);

            return hash('sha256', 'payload');
        }
    };
    $filesystem = new Filesystem($adapter);
    FlysystemHelper::mount('hashproof', $filesystem);
    $this->uploadProcessor->setDirectorySettings('hashproof://uploads', false, $this->uploadDir);
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1024);
    $this->uploadProcessor->setNamingStrategy('hash');
    $destination = 'uploads/upload_' . hash('sha256', 'payload') . '.txt';
    $filesystem->write($destination, 'foreign');
    $source = $this->uploadDir . DIRECTORY_SEPARATOR . 'source.txt';
    file_put_contents($source, 'payload');

    expect(fn () => $this->uploadProcessor->ingestFile([
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($source),
        'tmp_name' => $source,
        'name' => 'source.txt',
    ]))->toThrow(UploadException::class, 'file-name collision')
        ->and($filesystem->read($destination))->toBe('foreign')
        ->and(file_get_contents($source))->toBe('payload');
});

test('remote upload failure preserves source and never deletes an unowned stage', function (string $fault): void {
    $failure = new RuntimeException('Injected primary publication failure.');
    $adapter = new class($this->uploadDir . DIRECTORY_SEPARATOR . 'remote', $fault, $failure) extends LocalFilesystemAdapter {
        public int $stageDeletes = 0;

        public bool $writeAttempted = false;

        public function __construct(string $root, private readonly string $fault, private readonly RuntimeException $failure)
        {
            parent::__construct($root);
        }

        /**
         * @throws RuntimeException
         * @throws \League\Flysystem\FilesystemException
         */
        #[\Override]
        public function fileExists(string $path): bool
        {
            if (str_contains($path, '.pathwise-upload-')) {
                if ($this->fault === 'collision') {
                    return true;
                }
                if ($this->fault === 'cleanup' && $this->writeAttempted) {
                    throw new RuntimeException('Injected cleanup failure.');
                }
            }

            return parent::fileExists($path);
        }

        /**
         * @param resource $contents
         *
         * @throws RuntimeException
         * @throws \League\Flysystem\FilesystemException
         */
        #[\Override]
        public function writeStream(string $path, $contents, Config $config): void
        {
            if (str_contains($path, '.pathwise-upload-')) {
                $this->writeAttempted = true;
                if ($this->fault === 'cleanup') {
                    throw $this->failure;
                }
                if ($this->fault === 'corrupt') {
                    parent::write($path, str_repeat('x', strlen('publication payload')), $config);

                    return;
                }
            }
            parent::writeStream($path, $contents, $config);
        }

        /**
         * @throws RuntimeException
         * @throws \League\Flysystem\FilesystemException
         */
        #[\Override]
        public function move(string $source, string $destination, Config $config): void
        {
            parent::move($source, $destination, $config);
            if ($this->fault === 'move-after') {
                throw $this->failure;
            }
        }

        #[\Override]
        public function delete(string $path): void
        {
            if (str_contains($path, '.pathwise-upload-')) {
                $this->stageDeletes++;
            }
            parent::delete($path);
        }
    };
    $filesystem = new Filesystem($adapter);
    FlysystemHelper::mount('publication', $filesystem);
    $this->uploadProcessor->setDirectorySettings('publication://uploads', false, $this->uploadDir);
    $this->uploadProcessor->setValidationSettings(['text/plain'], 1024);
    $this->uploadProcessor->setNamingStrategy('hash');
    $source = $this->uploadDir . DIRECTORY_SEPARATOR . 'source.txt';
    file_put_contents($source, 'publication payload');

    $caught = null;
    try {
        $this->uploadProcessor->ingestFile([
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($source),
            'tmp_name' => $source,
            'name' => 'source.txt',
        ]);
    } catch (UploadException $exception) {
        $caught = $exception;
    }

    $message = match ($fault) {
        'collision' => 'already exists',
        'cleanup' => 'staging outcome is uncertain',
        'corrupt' => 'Upload changed during controlled publication',
        default => 'outcome is uncertain',
    };
    expect($caught?->getMessage())->toContain($message)
        ->and($caught?->getPrevious())->toBe(in_array($fault, ['collision', 'corrupt'], true) ? null : $failure)
        ->and(file_get_contents($source))->toBe('publication payload')
        ->and($adapter->stageDeletes)->toBe($fault === 'corrupt' ? 1 : 0);
    $destination = 'uploads/upload_' . hash('sha256', 'publication payload') . '.txt';
    expect($filesystem->fileExists($destination))->toBe($fault === 'move-after');
    if ($fault === 'move-after') {
        expect($filesystem->read($destination))->toBe('publication payload');
    }
})->with(['collision', 'cleanup', 'move-after', 'corrupt']);

test('remote image inspection rejects incomplete or oversized streams and cleans staging', function (bool $oversized): void {
    $adapter = new class($this->uploadDir . DIRECTORY_SEPARATOR . 'remote', $oversized) extends LocalFilesystemAdapter {
        public mixed $inspectionStream = null;

        public function __construct(string $root, private readonly bool $oversized)
        {
            parent::__construct($root);
        }

        /**
         * @return resource
         *
         * @throws RuntimeException
         * @throws \League\Flysystem\FilesystemException
         */
        #[\Override]
        public function readStream(string $path)
        {
            $input = parent::readStream($path);
            if (!str_starts_with(basename($path), '.assembled_')) {
                return $input;
            }

            try {
                $contents = stream_get_contents($input);
            } finally {
                fclose($input);
            }
            if (!is_string($contents)) {
                throw new RuntimeException('Unable to read test image.');
            }
            $stream = fopen('php://temp', 'w+b');
            if (!is_resource($stream)) {
                throw new RuntimeException('Unable to open test stream.');
            }
            fwrite($stream, $this->oversized ? $contents . 'extra' : substr($contents, 0, 32));
            rewind($stream);
            $this->inspectionStream = $stream;

            return $stream;
        }
    };
    FlysystemHelper::mount('image-test', new Filesystem($adapter));
    $this->uploadProcessor->setDirectorySettings('image-test://uploads', false, 'image-test://tmp');
    $this->uploadProcessor->setValidationSettings(['image/png'], 1024);
    $source = $this->uploadDir . DIRECTORY_SEPARATOR . 'image.part';
    $image = pack('H*', '89504e470d0a1a0a0000000d4948445200000001000000010804000000b51c0c020000000b4944415478da63fcff1f0003030200ef9afb5b0000000049454e44ae426082');
    file_put_contents($source, $image);
    $this->uploadProcessor->processChunkUpload([
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($source),
        'tmp_name' => $source,
        'name' => 'image.part',
    ], 'image_session', 0, 1, 'image.png');

    $temporaryPattern = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pathwise_img_*';
    $before = glob($temporaryPattern);
    expect(fn () => $this->uploadProcessor->finalizeChunkUpload('image_session'))
        ->toThrow(UploadException::class, 'Unable to inspect image dimensions')
        ->and(glob($temporaryPattern))->toBe($before)
        ->and(is_resource($adapter->inspectionStream))->toBeFalse()
        ->and(FlysystemHelper::fileExists('image-test://tmp/pathwise_chunks/image_session/chunk_000000.part'))->toBeTrue();
})->with([false, true]);
