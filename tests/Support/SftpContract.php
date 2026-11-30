<?php

declare(strict_types=1);

use Infocyph\Pathwise\FileManager\FileCompression;
use Infocyph\Pathwise\Storage\SftpAdapter;
use Infocyph\Pathwise\Storage\StorageFactory;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use phpseclib4\Crypt\PublicKeyLoader;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @throws RuntimeException */
function sftpEnvironment(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException("Required fixture environment is missing: {$name}");
    }

    return $value;
}

/** @throws RuntimeException */
function sftpRequire(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$password = sftpEnvironment('PATHWISE_SFTP_PASSWORD');
$fingerprint = sftpEnvironment('PATHWISE_SFTP_FINGERPRINT');
if (($argv[1] ?? '') === '--outage') {
    $filesystem = StorageFactory::createFilesystem([
        'driver' => 'sftp',
        'constructor' => ['127.0.0.1', 'pathwise-sftp', $password, $fingerprint, '/home/pathwise-sftp/data', 2222, 3],
    ]);

    try {
        $filesystem->fileExists('outage-recovery.txt');
        throw new RuntimeException('Unavailable SFTP server was reported as a missing file.');
    } catch (UnableToCheckFileExistence $exception) {
        sftpRequire($exception->getPrevious() !== null, 'Outage exception lost its cause.');
    }
    fwrite(STDOUT, "outage-observed\n");
    fflush(STDOUT);

    sftpRequire(fgets(STDIN) === "server-restarted\n", 'Fixture restart was not confirmed.');
    $filesystem->write('outage-recovery.txt', 'explicit recovery');
    sftpRequire($filesystem->read('outage-recovery.txt') === 'explicit recovery', 'Recovery after server restart failed.');
    $filesystem->delete('outage-recovery.txt');

    return;
}

$key = stream_get_contents(STDIN);
if (!is_string($key)) {
    throw new RuntimeException('Unable to read fixture key.');
}
$credential = PublicKeyLoader::loadPrivateKey($key);
$root = '/home/pathwise-sftp/data';
$filesystem = StorageFactory::createFilesystem([
    'driver' => 'sftp',
    'constructor' => ['127.0.0.1', 'pathwise-sftp', $password, $fingerprint, $root, 2222],
]);
$keyFilesystem = StorageFactory::createFilesystem([
    'driver' => 'sftp',
    'constructor' => ['127.0.0.1', 'pathwise-sftp', $credential, $fingerprint, $root, 2222],
]);
$badFingerprint = StorageFactory::createFilesystem([
    'driver' => 'sftp',
    'constructor' => ['127.0.0.1', 'pathwise-sftp', $password, 'SHA256:' . str_repeat('A', 43), $root, 2222],
]);

try {
    $badFingerprint->directoryExists('');
    throw new RuntimeException('Incorrect host fingerprint was accepted.');
} catch (UnableToCheckDirectoryExistence $exception) {
    sftpRequire($exception->getPrevious()?->getMessage() === 'SFTP host key verification failed.', 'Incorrect host-key failure.');
}

$rawAdapter = new SftpAdapter('127.0.0.1', 'pathwise-sftp', $credential, $fingerprint, $root, 2222);
foreach (['/absolute', '../outside', 'nested/../outside', './relative', 'nested/.', "nul\0byte", 'nested\\outside'] as $unsafe) {
    try {
        $rawAdapter->fileExists($unsafe);
        throw new RuntimeException('Unsafe raw adapter path was accepted.');
    } catch (UnableToCheckFileExistence $exception) {
        sftpRequire($exception->getPrevious() instanceof InvalidArgumentException, 'Invalid path was not rejected locally.');
    }
}

$filesystem->createDirectory('nested');
sftpRequire($filesystem->directoryExists('nested'), 'Directory creation failed.');
sftpRequire(!$filesystem->fileExists('nested/absent'), 'Missing file reported present.');
$filesystem->write('nested/text.txt', 'native SFTP');
sftpRequire($keyFilesystem->read('nested/text.txt') === 'native SFTP', 'Private-key read failed.');
sftpRequire($filesystem->fileSize('nested/text.txt') === 11, 'Size mismatch.');
sftpRequire($filesystem->mimeType('nested/text.txt') === 'text/plain', 'MIME mismatch.');
sftpRequire($filesystem->lastModified('nested/text.txt') > 0, 'Missing modification time.');
$filesystem->setVisibility('nested/text.txt', Visibility::PRIVATE);
sftpRequire($filesystem->visibility('nested/text.txt') === Visibility::PRIVATE, 'Visibility mismatch.');
$input = fopen('php://temp', 'w+b');
if (!is_resource($input)) {
    throw new RuntimeException('Unable to allocate fixture stream.');
}
try {
    $chunk = str_repeat('0123456789abcdef', 4096);
    for ($index = 0; $index < 80; $index++) {
        fwrite($input, $chunk);
    }
    rewind($input);
    $expected = hash_init('sha256');
    hash_update_stream($expected, $input);
    $digest = hash_final($expected);
    rewind($input);
    $filesystem->writeStream('nested/large.bin', $input);
    sftpRequire(ftell($input) === 5242880, 'Caller-owned input is unavailable or incomplete.');
    $output = $filesystem->readStream('nested/large.bin');
    try {
        sftpRequire(ftell($output) === 0, 'Returned stream not rewound.');
        $actual = hash_init('sha256');
        sftpRequire(hash_update_stream($actual, $output) === 5242880, 'Incomplete transfer.');
        sftpRequire(hash_final($actual) === $digest, 'Stream digest mismatch.');
    } finally {
        fclose($output);
    }
} finally {
    /** @psalm-var resource|closed-resource $input */
    if (is_resource($input)) {
        fclose($input);
    }
}

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) {
    throw new RuntimeException('Unable to allocate non-seekable input fixture.');
}
[$reader, $writer] = $pair;
try {
    $bytes = 'non-seekable-input';
    sftpRequire(fwrite($writer, $bytes) === strlen($bytes), 'Fixture write failed.');
    sftpRequire(stream_socket_shutdown($writer, STREAM_SHUT_WR), 'Fixture EOF failed.');
    $filesystem->writeStream('nested/non-seekable.txt', $reader);
    sftpRequire(feof($reader), 'Input was not fully consumed.');
    sftpRequire($filesystem->read('nested/non-seekable.txt') === $bytes, 'Non-seekable transfer failed.');
} finally {
    fclose($reader);
    fclose($writer);
}

try {
    $filesystem->write('nested/invalid.txt', 'must not publish', ['visibility' => 'invalid']);
    throw new RuntimeException('Invalid visibility was accepted.');
} catch (UnableToWriteFile) {
    sftpRequire(!$filesystem->fileExists('nested/invalid.txt'), 'Invalid configuration mutated remote state.');
}
$brokenPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($brokenPair === false) {
    throw new RuntimeException('Unable to allocate interrupted input fixture.');
}
[$brokenReader, $brokenWriter] = $brokenPair;
try {
    sftpRequire(stream_set_blocking($brokenReader, false), 'Cannot make fixture non-blocking.');
    try {
        $filesystem->writeStream('nested/interrupted.bin', $brokenReader);
        throw new RuntimeException('An input stream without EOF was accepted as complete.');
    } catch (UnableToWriteFile) {
        sftpRequire(!feof($brokenReader), 'Caller-owned interrupted input was consumed or closed.');
    }
    $filesystem->write('nested/recovered.txt', 'fresh connection');
    sftpRequire($filesystem->read('nested/recovered.txt') === 'fresh connection', 'Connection recovery failed.');
    $filesystem->delete('nested/interrupted.bin');
} finally {
    fclose($brokenReader);
    fclose($brokenWriter);
}

$filesystem->write('nested/empty.txt', '');
sftpRequire($filesystem->read('nested/empty.txt') === '', 'Empty file failed.');

$filesystem->copy('nested/text.txt', 'nested/copy.txt');
$filesystem->move('nested/copy.txt', 'nested/moved.txt');
sftpRequire($filesystem->read('nested/moved.txt') === 'native SFTP', 'Copy or move failed.');
$filesystem->write('nested/occupied.txt', 'existing');
try {
    $filesystem->move('nested/moved.txt', 'nested/occupied.txt');
    throw new RuntimeException('Existing destination was replaced.');
} catch (UnableToMoveFile) {
    sftpRequire($filesystem->read('nested/occupied.txt') === 'existing', 'Competing destination changed.');
    sftpRequire($filesystem->read('nested/moved.txt') === 'native SFTP', 'Move source disappeared.');
}
$paths = [];
foreach ($filesystem->listContents('', true) as $entry) {
    $paths[] = $entry->path();
}
sftpRequire(in_array('nested/large.bin', $paths, true), 'Deep listing omitted file.');
FlysystemHelper::mount('sftp-contract', $filesystem);
try {
    $filesystem->write('archive-source/a.txt', 'archive A');
    $filesystem->write('archive-source/nested/b.txt', 'archive B');
    $compressor = new FileCompression('sftp-contract://archives/contract.zip', true);
    $compressor->compress('sftp-contract://archive-source')->save();
    $extractor = new FileCompression('sftp-contract://archives/contract.zip');
    $extractor->decompress('sftp-contract://archive-output');
    sftpRequire($filesystem->read('archive-output/a.txt') === 'archive A', 'Remote archive output mismatch.');
    sftpRequire($filesystem->read('archive-output/nested/b.txt') === 'archive B', 'Nested remote archive output mismatch.');
    foreach (['archive-output', 'archive-source', 'archives'] as $directory) {
        $filesystem->deleteDirectory($directory);
    }
} finally {
    FlysystemHelper::reset();
}

$filesystem->delete('nested/text.txt');
$filesystem->delete('nested/text.txt');
sftpRequire(!$filesystem->fileExists('nested/text.txt'), 'File deletion failed.');
try {
    $filesystem->deleteDirectory('');
    throw new RuntimeException('Root deletion was permitted.');
} catch (FilesystemException) {
    sftpRequire($filesystem->directoryExists(''), 'Root disappeared.');
}
$filesystem->deleteDirectory('nested');
sftpRequire(!$filesystem->directoryExists('nested'), 'Recursive deletion failed.');

fwrite(STDOUT, "Native SFTP contracts passed.\n");
