<?php

declare(strict_types=1);

use Infocyph\Pathwise\Utils\PathHelper;

beforeEach(function () {
    $this->tempFilePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('test_file_', true) . '.txt';
    file_put_contents($this->tempFilePath, 'Test Content');
});

afterEach(function () {
    if (file_exists($this->tempFilePath)) {
        unlink($this->tempFilePath);
    }
});

// Test PathHelper::join
test('it joins multiple path segments', function () {
    expect(PathHelper::join('path', 'to', 'file.txt'))->toBe('path' . DIRECTORY_SEPARATOR . 'to' . DIRECTORY_SEPARATOR . 'file.txt');
});

test('it normalizes a path', function () {
    expect(PathHelper::normalize('path/./to/../file.txt'))->toBe('path' . DIRECTORY_SEPARATOR . 'file.txt');
});

test('it preserves root prefix when normalizing absolute paths', function () {
    $normalized = PathHelper::normalize('/var/www/html');
    expect(str_starts_with($normalized, DIRECTORY_SEPARATOR))->toBeTrue();
});


// Test PathHelper::isAbsolute
test('it checks if path is absolute', function () {
    $absolutePath = DIRECTORY_SEPARATOR === '/' ? '/absolute/path' : 'C:\\absolute\\path';
    expect(PathHelper::isAbsolute($absolutePath))->toBeTrue();

    $relativePath = 'relative/path';
    expect(PathHelper::isAbsolute($relativePath))->toBeFalse();
    expect(PathHelper::isAbsolute(''))->toBeFalse();
});

// Test PathHelper::toAbsolutePath
test('it converts a relative path to absolute', function () {
    $relativePath = 'relative/path';
    $directory = getcwd();
    if ($directory === false) {
        throw new RuntimeException('Unable to resolve the test working directory.');
    }
    $expectedPath = PathHelper::normalize($directory . DIRECTORY_SEPARATOR . $relativePath);
    expect(PathHelper::toAbsolutePath($relativePath))->toBe($expectedPath);
});

// Test PathHelper::isValidPath
test('it validates a path', function () {
    expect(PathHelper::isValidPath('valid/path'))->toBeTrue();
    expect(PathHelper::isValidPath('invalid<path>'))->toBeFalse();
});

// Test PathHelper::getExtension
test('it retrieves the file extension', function () {
    expect(PathHelper::getExtension('file.txt'))->toBe('txt');
    expect(PathHelper::getExtension('file'))->toBe('');
});

// Test PathHelper::getFilename
test('it retrieves the filename with and without extension', function () {
    expect(PathHelper::getFilename('path/to/file.txt'))->toBe('file.txt');
    expect(PathHelper::getFilename('path/to/file.txt', false))->toBe('file');
});

// Test PathHelper::changeExtension
test('it changes the file extension', function () {
    expect(PathHelper::changeExtension('path/to/file.txt', 'docx'))->toBe('path' . DIRECTORY_SEPARATOR . 'to' . DIRECTORY_SEPARATOR . 'file.docx');
});

// Test PathHelper::relativePath
test('it calculates relative path', function () {
    expect(PathHelper::relativePath('/var/www/html', '/var/www/html/js/app.js'))->toBe('js' . DIRECTORY_SEPARATOR . 'app.js');
    expect(PathHelper::relativePath('/var/www/html', '/var/www/assets/css/style.css'))->toBe('..' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'style.css');
});

test('it calculates relative paths from local and mounted roots', function () {
    $root = DIRECTORY_SEPARATOR === '/' ? '/' : 'C:\\';

    expect(PathHelper::relativePath($root, $root . 'child'))->toBe('child')
        ->and(PathHelper::relativePath('archive://', 'archive://child'))->toBe('child')
        ->and(PathHelper::relativePath('archive://reports', 'archive://reports/child'))->toBe('child');
});

test('it rejects relative path calculations between absolute and relative paths', function () {
    $absolute = DIRECTORY_SEPARATOR === '/' ? '/var/www' : 'C:\\var\\www';

    expect(fn() => PathHelper::relativePath($absolute, 'var/www/file.txt'))
        ->toThrow(InvalidArgumentException::class, 'between absolute and relative paths');
});

test('it sanitizes a single path segment', function () {
    expect(PathHelper::sanitizeSegment('path*with|characters'))->toBe('pathwithcharacters')
        ->and(fn() => PathHelper::sanitizeSegment('invalid/path'))->toThrow(InvalidArgumentException::class);
});

// Test PathHelper::createDirectory and PathHelper::deleteDirectory
test('it creates and deletes a directory', function () {
    $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'temp_test_dir';
    expect(PathHelper::createDirectory($tempDir))->toBeTrue();
    expect(is_dir($tempDir))->toBeTrue();
    expect(PathHelper::deleteDirectory($tempDir))->toBeTrue();
    expect(is_dir($tempDir))->toBeFalse();
});

// Test PathHelper::pathExists
test('it checks if path exists', function () {
    expect(PathHelper::pathExists($this->tempFilePath))->toBeTrue();
    expect(PathHelper::pathExists(sys_get_temp_dir() . '/non_existent_file.txt'))->toBeFalse();
});

// Test PathHelper::getPathType
test('it retrieves path type', function () {
    expect(PathHelper::getPathType($this->tempFilePath))->toBe('file');

    $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'temp_test_dir';
    mkdir($tempDir);
    expect(PathHelper::getPathType($tempDir))->toBe('directory');
    rmdir($tempDir);
});

// Test PathHelper::deleteFile
test('it deletes a file', function () {
    expect(PathHelper::deleteFile($this->tempFilePath))->toBeTrue();
    expect(file_exists($this->tempFilePath))->toBeFalse();
});

// Test PathHelper::createTempFile
test('it creates a temporary file', function () {
    $tempFile = PathHelper::createTempFile('temp_test_');
    if (!is_string($tempFile)) {
        throw new RuntimeException('Unable to create temporary test fixture.');
    }
    expect(file_exists($tempFile))->toBeTrue();
    unlink($tempFile);
});

// Test PathHelper::createTempDirectory
test('it creates a temporary directory', function () {
    $tempDir = PathHelper::createTempDirectory('temp_test_');
    if (!is_string($tempDir)) {
        throw new RuntimeException('Unable to create temporary test fixture.');
    }
    expect(is_dir($tempDir))->toBeTrue();
    rmdir($tempDir);
});

test('it confines temporary directories to the system temp directory', function () {
    $tempDir = PathHelper::createTempDirectory('../unsafe/prefix_');
    if (!is_string($tempDir)) {
        throw new RuntimeException('Unable to create the temporary test fixture.');
    }

    expect(dirname($tempDir))->toBe(PathHelper::normalize(sys_get_temp_dir()))
        ->and(basename($tempDir))->not->toContain('/')
        ->not->toContain('\\');

    rmdir($tempDir);
});

test('normalization preserves scheme case folding, root and dot-segment behavior', function (): void {
    expect(PathHelper::normalize('STORE://a//./b/../file.txt'))->toBe('store://a/file.txt')
        ->and(PathHelper::normalize('store:///a/../'))->toBe('store://')
        ->and(PathHelper::normalize('store:///a//b'))->toBe('store:///a/b')
        ->and(PathHelper::normalize('/a//./b/../file.txt'))->toBe(DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt');
});

test('absolute path normalization fast path preserves the existing lexical contract', function (): void {
    $separator = DIRECTORY_SEPARATOR;
    expect(PathHelper::normalize('/'))->toBe($separator)
        ->and(PathHelper::normalize('/a/b.txt'))->toBe($separator . 'a' . $separator . 'b.txt')
        ->and(PathHelper::normalize('/a/.hidden/...'))->toBe($separator . 'a' . $separator . '.hidden' . $separator . '...')
        ->and(PathHelper::normalize('/a//b/'))->toBe($separator . 'a' . $separator . 'b')
        ->and(PathHelper::normalize('/a/./b'))->toBe($separator . 'a' . $separator . 'b')
        ->and(PathHelper::normalize('/a/../b'))->toBe($separator . 'b')
        ->and(PathHelper::normalize('/a\\b'))->toBe($separator . 'a' . $separator . 'b')
        ->and(PathHelper::normalize("/a/b\n"))->toBe($separator . 'a' . $separator . "b\n");
});
