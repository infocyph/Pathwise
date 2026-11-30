<?php

declare(strict_types=1);

use Infocyph\Pathwise\Storage\StorageFactory;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToCheckDirectoryExistence;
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
