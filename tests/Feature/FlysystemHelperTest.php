<?php

declare(strict_types=1);

use Infocyph\Pathwise\DirectoryManager\DirectoryOperations;
use Infocyph\Pathwise\Exceptions\CompressionException;
use Infocyph\Pathwise\Exceptions\FileAccessException;
use Infocyph\Pathwise\FileManager\FileCompression;
use Infocyph\Pathwise\FileManager\SafeFileWriter;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Pathwise\StreamHandler\Concerns\StorageContextRoutingConcern;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\StreamTransferHelper;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

beforeEach(function () {
    FlysystemHelper::reset();
    $this->helperDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('fly_', true);
    FlysystemHelper::createDirectory($this->helperDir);
});

afterEach(function () {
    if (is_dir($this->helperDir)) {
        FlysystemHelper::deleteDirectory($this->helperDir);
    }
    FlysystemHelper::reset();
});

test('it performs basic file lifecycle operations', function () {
    $source = $this->helperDir . DIRECTORY_SEPARATOR . 'a.txt';
    $destination = $this->helperDir . DIRECTORY_SEPARATOR . 'b.txt';

    FlysystemHelper::write($source, 'hello');

    expect(FlysystemHelper::fileExists($source))->toBeTrue()
        ->and(FlysystemHelper::read($source))->toBe('hello');

    FlysystemHelper::copy($source, $destination);
    expect(FlysystemHelper::read($destination))->toBe('hello');

    FlysystemHelper::move($destination, $source . '.moved');
    expect(FlysystemHelper::fileExists($source . '.moved'))->toBeTrue();
});

test('it supports stream, checksum, has and listings', function () {
    $filePath = $this->helperDir . DIRECTORY_SEPARATOR . 'stream.txt';
    $stream = fopen('php://temp', 'rb+');
    if (!is_resource($stream)) {
        throw new RuntimeException('Unable to open test stream.');
    }
    fwrite($stream, 'stream-content');
    rewind($stream);

    FlysystemHelper::writeStream($filePath, $stream);
    fclose($stream);

    expect(FlysystemHelper::has($filePath))->toBeTrue()
        ->and(FlysystemHelper::checksum($filePath, 'sha256'))->toBe(hash('sha256', 'stream-content'))
        ->and(FlysystemHelper::size($filePath))->toBe(strlen('stream-content'))
        ->and(FlysystemHelper::lastModified($filePath))->toBeGreaterThan(0);

    $readStream = FlysystemHelper::readStream($filePath);
    if (!is_resource($readStream)) {
        throw new RuntimeException('Unable to read test stream.');
    }
    fclose($readStream);

    $listing = FlysystemHelper::listContentsListing($this->helperDir, true);
    expect($listing->toArray())->not->toBeEmpty();
});

test('it supports mounted filesystems using scheme paths', function () {
    $mountRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('fly_mount_', true);
    mkdir($mountRoot, 0755, true);

    try {
        $filesystem = new Filesystem(new LocalFilesystemAdapter($mountRoot));
        FlysystemHelper::mount('mnt', $filesystem);

        FlysystemHelper::write('mnt://hello.txt', 'world');
        expect(FlysystemHelper::read('mnt://hello.txt'))->toBe('world')
            ->and(FlysystemHelper::fileExists('mnt://hello.txt'))->toBeTrue();
    } finally {
        FlysystemHelper::unmount('mnt');
        FlysystemHelper::deleteDirectory($mountRoot);
    }
});

test('it supports default filesystem for relative paths', function () {
    $defaultRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('fly_default_', true);
    mkdir($defaultRoot, 0755, true);

    try {
        $filesystem = new Filesystem(new LocalFilesystemAdapter($defaultRoot));
        FlysystemHelper::setDefaultFilesystem($filesystem);

        FlysystemHelper::write('relative/file.txt', 'relative-data');
        expect(FlysystemHelper::read('relative/file.txt'))->toBe('relative-data')
            ->and(FlysystemHelper::directoryExists('relative'))->toBeTrue();
    } finally {
        FlysystemHelper::clearDefaultFilesystem();
        FlysystemHelper::deleteDirectory($defaultRoot);
    }
});

test('it supports directory copy and move operations', function () {
    $sourceDir = $this->helperDir . DIRECTORY_SEPARATOR . 'src';
    $destinationDir = $this->helperDir . DIRECTORY_SEPARATOR . 'dst';
    $movedDir = $this->helperDir . DIRECTORY_SEPARATOR . 'moved';
    FlysystemHelper::createDirectory($sourceDir);
    FlysystemHelper::write($sourceDir . DIRECTORY_SEPARATOR . 'a.txt', 'A');
    FlysystemHelper::createDirectory($sourceDir . DIRECTORY_SEPARATOR . 'nested');
    FlysystemHelper::write($sourceDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'b.txt', 'B');

    FlysystemHelper::copyDirectory($sourceDir, $destinationDir);
    expect(FlysystemHelper::fileExists($destinationDir . DIRECTORY_SEPARATOR . 'a.txt'))->toBeTrue()
        ->and(FlysystemHelper::fileExists($destinationDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'b.txt'))->toBeTrue();

    FlysystemHelper::moveDirectory($destinationDir, $movedDir);
    expect(FlysystemHelper::directoryExists($movedDir))->toBeTrue()
        ->and(FlysystemHelper::directoryExists($destinationDir))->toBeFalse();
});

test('it throws for unsupported url generation on local adapter', function () {
    $filePath = $this->helperDir . DIRECTORY_SEPARATOR . 'url.txt';
    FlysystemHelper::write($filePath, 'url-test');

    expect(fn () => FlysystemHelper::publicUrl($filePath))->toThrow(RuntimeException::class)
        ->and(fn () => FlysystemHelper::temporaryUrl($filePath, new DateTimeImmutable('+1 hour')))->toThrow(RuntimeException::class);
});

test('it rejects duplicate and invalid mount names', function () {
    $filesystem = new Filesystem(new LocalFilesystemAdapter($this->helperDir));
    FlysystemHelper::mount('valid-name', $filesystem);

    expect(fn () => FlysystemHelper::mount('valid-name', $filesystem))->toThrow(InvalidArgumentException::class)
        ->and(fn () => FlysystemHelper::mount('../invalid', $filesystem))->toThrow(InvalidArgumentException::class)
        ->and(fn () => FlysystemHelper::mount('', $filesystem))->toThrow(InvalidArgumentException::class);
});

test('it rejects directory copies and moves into their own subtree', function () {
    $source = $this->helperDir . DIRECTORY_SEPARATOR . 'source';
    FlysystemHelper::createDirectory($source);
    FlysystemHelper::write($source . DIRECTORY_SEPARATOR . 'a.txt', 'A');

    expect(fn () => FlysystemHelper::copyDirectory($source, $source . DIRECTORY_SEPARATOR . 'copy'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => FlysystemHelper::moveDirectory($source, $source . DIRECTORY_SEPARATOR . 'move'))
        ->toThrow(InvalidArgumentException::class);
});

test('owned transfer streams close on success and failure', function (bool $closeInput): void {
    $source = $this->helperDir . DIRECTORY_SEPARATOR . 'source';
    FlysystemHelper::createDirectory($source);
    $payload = $source . DIRECTORY_SEPARATOR . 'payload.txt';
    FlysystemHelper::write($payload, 'stream-content');

    $adapter = new class($this->helperDir . DIRECTORY_SEPARATOR . 'destination', $closeInput) extends LocalFilesystemAdapter {
        public mixed $observedStream = null;

        public ?RuntimeException $failure = null;

        public function __construct(string $root, private readonly bool $closeInput)
        {
            parent::__construct($root);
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
            $this->observedStream = $contents;

            try {
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                parent::writeStream($path, $contents, $config);
            } finally {
                if ($this->closeInput) {
                    fclose($contents);
                }
            }
        }
    };

    $filesystem = new Filesystem($adapter);
    FlysystemHelper::mount('stream-target', $filesystem);
    $context = new StorageContext(
        ['target' => ['driver' => 'closing-stream']],
        'target',
        ['closing-stream' => static fn (): Filesystem => $filesystem],
    );
    $processor = new class {
        use StorageContextRoutingConcern {
            storageCopy as public copy;
        }
    };
    $processor->setStorageContext($context);

    FlysystemHelper::copy($payload, 'stream-target://copy.txt');
    expect(FlysystemHelper::read('stream-target://copy.txt'))->toBe('stream-content')
        ->and(is_resource($adapter->observedStream))->toBeFalse();

    FlysystemHelper::copyDirectory($source, 'stream-target://tree');
    expect(FlysystemHelper::read('stream-target://tree/payload.txt'))->toBe('stream-content')
        ->and(is_resource($adapter->observedStream))->toBeFalse();

    StreamTransferHelper::copyLocalFileToPath($payload, 'stream-target://local.txt');
    expect(FlysystemHelper::read('stream-target://local.txt'))->toBe('stream-content')
        ->and(is_resource($adapter->observedStream))->toBeFalse();

    $processor->copy($payload, 'target://context.txt');
    expect($filesystem->read('context.txt'))->toBe('stream-content')
        ->and(is_resource($adapter->observedStream))->toBeFalse();

    $directory = new DirectoryOperations($source);
    $archivePath = $this->helperDir . DIRECTORY_SEPARATOR . 'payload.zip';
    $directory->zip($archivePath);
    $directory->zip('stream-target://payload.zip');
    expect(is_resource($adapter->observedStream))->toBeFalse();

    (new DirectoryOperations('stream-target://directory-extract'))->unzip($archivePath);
    expect($filesystem->read('directory-extract/payload.txt'))->toBe('stream-content')
        ->and(is_resource($adapter->observedStream))->toBeFalse();

    $archive = new FileCompression($archivePath);
    $archive->decompress('stream-target://archive-extract');
    expect($filesystem->read('archive-extract/payload.txt'))->toBe('stream-content')
        ->and(is_resource($adapter->observedStream))->toBeFalse();

    $failure = new RuntimeException('Injected write failure.');
    $adapter->failure = $failure;

    foreach ([
        static function () use ($payload): void {
            FlysystemHelper::copy($payload, 'stream-target://copy.txt');
        },
        static function () use ($source): void {
            FlysystemHelper::copyDirectory($source, 'stream-target://tree');
        },
        static function () use ($payload): void {
            StreamTransferHelper::copyLocalFileToPath($payload, 'stream-target://local.txt');
        },
        static function () use ($processor, $payload): void {
            $processor->copy($payload, 'target://context.txt');
        },
        static function () use ($directory): void {
            $directory->zip('stream-target://failed.zip');
        },
        static function () use ($archivePath): void {
            (new DirectoryOperations('stream-target://failed-directory'))->unzip($archivePath);
        },
        static function () use ($archive): void {
            $archive->decompress('stream-target://failed-extract');
        },
    ] as $transfer) {
        $caught = null;
        try {
            $transfer();
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }
        expect($caught)->toBe($failure)
            ->and(is_resource($adapter->observedStream))->toBeFalse();
    }

    $caught = null;
    try {
        StreamTransferHelper::syncLocalFileToPathOrThrow(
            true,
            $payload,
            'stream-target://local.txt',
            fn (Throwable $cause): FileAccessException => new FileAccessException('Publication failed.', 0, $cause),
        );
    } catch (FileAccessException $exception) {
        $caught = $exception;
    }

    expect($caught?->getPrevious())->toBe($failure)
        ->and(is_resource($adapter->observedStream))->toBeFalse()
        ->and(FlysystemHelper::read('stream-target://local.txt'))->toBe('stream-content');
})->with([true, false]);

test('failed staged publications are not replayed or reported as successful', function (bool $afterMutation): void {
    $adapter = new class($this->helperDir . DIRECTORY_SEPARATOR . 'publication', $afterMutation) extends LocalFilesystemAdapter {
        public int $attempts = 0;

        public ?RuntimeException $failure = null;

        public function __construct(string $root, private readonly bool $afterMutation)
        {
            parent::__construct($root);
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
            $this->attempts++;
            if ($this->failure !== null && !$this->afterMutation) {
                throw $this->failure;
            }
            parent::writeStream($path, $contents, $config);
            if ($this->failure !== null) {
                throw $this->failure;
            }
        }
    };
    $filesystem = new Filesystem($adapter);
    FlysystemHelper::mount('publication', $filesystem);
    $filesystem->write('writer.txt', 'old');

    $source = $this->helperDir . DIRECTORY_SEPARATOR . 'source.txt';
    FlysystemHelper::write($source, 'archive-content');
    $writer = new SafeFileWriter('publication://writer.txt');
    $writer->writeBinary('new');

    $before = 0;
    $after = 0;
    $archive = new FileCompression('publication://archive.zip', true);
    $archive->addFile($source, 'source.txt')
        ->registerHook('beforeSave', static function () use (&$before): void {
            $before++;
        })
        ->registerHook('afterSave', static function () use (&$after): void {
            $after++;
        });

    $failure = new RuntimeException('Injected publication failure.');
    $adapter->failure = $failure;
    foreach ([
        static function () use ($writer): void {
            $writer->close();
        },
        static function () use ($writer): void {
            $writer->close();
        },
        static function () use ($writer): void {
            $writer->writeBinary('must-not-replay');
        },
        static function () use ($archive): void {
            $archive->save();
        },
        static function () use ($archive): void {
            $archive->save();
        },
        static function () use ($archive, $source): void {
            $archive->addFile($source, 'must-not-replay.txt');
        },
    ] as $operation) {
        $caught = null;
        try {
            $operation();
        } catch (FileAccessException | CompressionException $exception) {
            $caught = $exception;
        }
        expect($caught?->getPrevious())->toBe($failure);
    }

    unset($writer, $archive, $operation);
    expect($adapter->attempts)->toBe(2)
        ->and($before)->toBe(1)
        ->and($after)->toBe(0)
        ->and($filesystem->read('writer.txt'))->toBe($afterMutation ? 'new' : 'old')
        ->and($filesystem->fileExists('archive.zip'))->toBe($afterMutation);
})->with([false, true]);

test('required publication rejects missing staging while disabled publication is a no-op', function (): void {
    $missing = $this->helperDir . DIRECTORY_SEPARATOR . 'missing-stage.txt';
    $destination = $this->helperDir . DIRECTORY_SEPARATOR . 'destination.txt';
    FlysystemHelper::write($destination, 'existing-content');
    $factory = static fn(Throwable $cause): FileAccessException => new FileAccessException('Publication failed.', 0, $cause);

    StreamTransferHelper::syncLocalFileToPathOrThrow(false, null, $destination, $factory);

    foreach ([null, $missing] as $stage) {
        $caught = null;
        try {
            StreamTransferHelper::syncLocalFileToPathOrThrow(true, $stage, $destination, $factory);
        } catch (FileAccessException $exception) {
            $caught = $exception;
        }

        expect($caught?->getPrevious())->toBeInstanceOf(RuntimeException::class)
            ->and($caught?->getPrevious()?->getMessage())->toBe('Required local publication staging file is missing.')
            ->and(FlysystemHelper::read($destination))->toBe('existing-content');
    }
});

test('absolute POSIX paths retain local routing with an active default filesystem', function (): void {
    if (DIRECTORY_SEPARATOR !== '/') {
        return;
    }

    $root = sys_get_temp_dir() . '/pathwise-route-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $default = new Filesystem(new LocalFilesystemAdapter($root));
    FlysystemHelper::setDefaultFilesystem($default);

    try {
        $default->write('fixture.txt', 'default');
        $path = $root . '//./fixture.txt';
        [$filesystem, $location] = FlysystemHelper::resolve($path);
        [$directoryFilesystem, $directoryLocation] = FlysystemHelper::resolveDirectory($root . '/./');

        expect($filesystem)->not->toBe($default)
            ->and($directoryFilesystem)->toBe($filesystem)
            ->and($location)->toBe(ltrim($root, '/') . '/fixture.txt')
            ->and($directoryLocation)->toBe(ltrim($root, '/'))
            ->and(FlysystemHelper::read($path))->toBe('default')
            ->and(FlysystemHelper::resolve('fixture.txt')[0])->toBe($default);
    } finally {
        FlysystemHelper::clearDefaultFilesystem();
        unlink($root . '/fixture.txt');
        rmdir($root);
    }
});
