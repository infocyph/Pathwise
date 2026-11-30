<?php

declare(strict_types=1);

use Infocyph\Pathwise\Exceptions\FileAccessException;
use Infocyph\Pathwise\FileManager\SafeFileReader;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

beforeEach(function () {
    $this->tempFilePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('test_file_', true) . '.txt';
    file_put_contents($this->tempFilePath, "Hello\nWorld\nJSON\n{\"key\": \"value\"}\n<b>XML</b>\n");
    $this->mountRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('reader_mount_', true);
    mkdir($this->mountRoot, 0755, true);
    FlysystemHelper::mount('reader', new Filesystem(new LocalFilesystemAdapter($this->mountRoot)));
});
afterEach(function () {
    FlysystemHelper::reset();

    if (file_exists($this->tempFilePath)) {
        unlink($this->tempFilePath);
    }

    if (is_dir($this->mountRoot)) {
        $entries = glob($this->mountRoot . DIRECTORY_SEPARATOR . '*');
        if ($entries === false) {
            throw new RuntimeException('Unable to list test fixture.');
        }

        foreach ($entries as $item) {
            if (is_file($item)) {
                unlink($item);
            }
        }
        rmdir($this->mountRoot);
    }
});

test('it reads file line by line', function () {
    $reader = new SafeFileReader($this->tempFilePath);
    $lines = array_filter(array_map('trim', iterator_to_array($reader->lines(), false)), fn($line) => $line !== '');
    expect($lines)->toBe(['Hello', 'World', 'JSON', '{"key": "value"}', '<b>XML</b>']);
});

test('it reads file character by character', function () {
    $reader = new SafeFileReader($this->tempFilePath);
    $chars = iterator_to_array($reader->characters(), false);
    expect(implode('', $chars))->toBe("Hello\nWorld\nJSON\n{\"key\": \"value\"}\n<b>XML</b>\n");
});

test('it reads file in binary chunks', function () {
    $reader = new SafeFileReader($this->tempFilePath);
    $chunks = iterator_to_array($reader->chunks(5), false);
    $reconstructedContent = trim(implode('', $chunks));
    $expectedContent = "Hello\nWorld\nJSON\n{\"key\": \"value\"}\n<b>XML</b>";
    expect($reconstructedContent)->toBe($expectedContent);
});

test('it reads CSV data', function () {
    file_put_contents($this->tempFilePath, "name,age\nJohn,25\nDoe,30");
    $reader = new SafeFileReader($this->tempFilePath);
    $csvRows = iterator_to_array($reader->csv(','), false);
    expect($csvRows)->toBe([['name', 'age'], ['John', '25'], ['Doe', '30']]);
});

test('it handles JSON line-by-line decoding', function () {
    file_put_contents($this->tempFilePath, "{\"key\":\"value\"}\n{\"key2\":\"value2\"}");
    $reader = new SafeFileReader($this->tempFilePath);
    $jsonLines = iterator_to_array($reader->jsonLines(), false);
    expect($jsonLines)->toBe([['key' => 'value'], ['key2' => 'value2']]);
});

test('it throws exception on invalid JSON decoding', function () {
    file_put_contents($this->tempFilePath, "Invalid JSON\n{\"key\":\"value\"}");
    $reader = new SafeFileReader($this->tempFilePath);
    expect(fn() => iterator_to_array($reader->jsonLines(), false))->toThrow(Exception::class);
});

test('it applies and releases lock on file', function () {
    $reader = new SafeFileReader($this->tempFilePath, 'r', LOCK_EX);
    $reader->lines()->current();
    $reader->releaseLock();
    $probe = fopen($this->tempFilePath, 'rb');
    if (!is_resource($probe)) {
        throw new RuntimeException('Unable to open reader lock probe.');
    }
    try {
        expect(flock($probe, LOCK_EX | LOCK_NB))->toBeTrue();
    } finally {
        fclose($probe);
    }
});

test('it reads XML elements', function () {
    file_put_contents($this->tempFilePath, '<root><item>Value1</item><item>Value2</item></root>');
    $reader = new SafeFileReader($this->tempFilePath);

    $elements = iterator_to_array($reader->xmlElements('item'), false);

    expect($elements)
        ->toHaveCount(2)
        ->and((string) $elements[0])->toBe('Value1')
        ->and((string) $elements[1])->toBe('Value2');
});

test('it reads serialized data', function () {
    $data = serialize(['key' => 'value']);
    file_put_contents($this->tempFilePath, $data . "\n" . $data);
    $reader = new SafeFileReader($this->tempFilePath);
    $serializedObjects = iterator_to_array($reader->serializedValues(), false);
    expect($serializedObjects)->toBe([['key' => 'value'], ['key' => 'value']]);
});

test('it rejects serialized objects for safety', function () {
    $data = serialize((object) ['key' => 'value']);
    file_put_contents($this->tempFilePath, $data);
    $reader = new SafeFileReader($this->tempFilePath);

    expect(fn() => iterator_to_array($reader->serializedValues(), false))
        ->toThrow(Exception::class, 'Serialized objects are not allowed');
});

test('it reads fixed-width data', function () {
    file_put_contents($this->tempFilePath, '1234JohnDoe    ');
    $reader = new SafeFileReader($this->tempFilePath);
    $fields = iterator_to_array($reader->fixedWidth([4, 4, 8]), false);
    expect($fields[0])->toBe(['1234', 'John', 'Doe    ']);
});

test('it throws exception if file is not accessible', function () {
    $invalidFilePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('invalid_file_', true) . '.txt';
    $reader = new SafeFileReader($invalidFilePath);
    expect(fn() => $reader->lines())->toThrow(FileAccessException::class);
});

test('it counts lines correctly', function () {
    $reader = new SafeFileReader($this->tempFilePath);
    iterator_to_array($reader->lines());
    expect($reader->count())->toBe(5);
});

test('it creates an independent line iterable for each read', function () {
    $reader = new SafeFileReader($this->tempFilePath);
    $first = iterator_to_array($reader->lines(), false);
    $second = iterator_to_array($reader->lines(), false);
    expect($second)->toBe($first);
});

test('it reads mounted files through local staging', function () {
    FlysystemHelper::write('reader://remote.txt', "A\nB\n");
    $reader = new SafeFileReader('reader://remote.txt');
    $lines = array_map('trim', iterator_to_array($reader->lines(), false));

    expect($lines)->toBe(['A', 'B']);
});

test('character and chunk readers have exact EOF semantics', function (string $contents, int $chunkSize, array $expectedChunks) {
    file_put_contents($this->tempFilePath, $contents);
    $reader = new SafeFileReader($this->tempFilePath);

    expect(iterator_to_array($reader->characters(), false))->toBe(str_split($contents))
        ->and(iterator_to_array($reader->chunks($chunkSize), false))->toBe($expectedChunks);
})->with([
    'empty' => ['', 4, []],
    'one byte' => ['A', 4, ['A']],
    'exact boundary' => ['ABCD', 4, ['ABCD']],
    'boundary plus one' => ['ABCDE', 4, ['ABCD', 'E']],
]);

test('it rejects invalid matching-line regex and non-positive fixed widths', function () {
    $reader = new SafeFileReader($this->tempFilePath);

    expect(fn () => $reader->matchingLines('['))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->fixedWidth([0]))->toThrow(InvalidArgumentException::class);
});

test('JSON lines preserve scalar zero while ignoring blank lines', function (): void {
    file_put_contents($this->tempFilePath, "0\nfalse\nnull\n1\n\n");
    $reader = new SafeFileReader($this->tempFilePath);
    expect(iterator_to_array($reader->jsonLines()))->toBe([0, false, null, 1]);
});

test('CSV matches native logical records and counts across repeated reads', function (): void {
    $content = "name,value\r\n\"comma,quote\",\"a\"\"b\"\r\n\"multi\nline\",0\r\n\r\n\"\",0\r\n";
    file_put_contents($this->tempFilePath, $content);
    $reader = new SafeFileReader($this->tempFilePath, 'r', LOCK_SH);
    $expected = [['name', 'value'], ['comma,quote', 'a"b'], ["multi\nline", '0'], [null], ['', '0']];
    expect(iterator_to_array($reader->csv(escape: ''), false))->toBe($expected)
        ->and($reader->count())->toBe(5)
        ->and(iterator_to_array($reader->csv(escape: ''), false))->toBe($expected)
        ->and($reader->count())->toBe(5);
    $reader->releaseLock();
});

test('CSV has no phantom EOF record for empty or unterminated files', function (string $content, array $expected): void {
    file_put_contents($this->tempFilePath, $content);
    $reader = new SafeFileReader($this->tempFilePath);
    expect(iterator_to_array($reader->csv(';', escape: ''), false))->toBe($expected)
        ->and($reader->count())->toBe(count($expected));
})->with([
    ['', []],
    ["\n", [[null]]],
    ["0;0", [['0', '0']]],
    ["0;0\n", [['0', '0']]],
]);

test('repeated JSON array reads use the current contents of the opened stream', function (): void {
    file_put_contents($this->tempFilePath, '[1]');
    $reader = new SafeFileReader($this->tempFilePath);
    expect(iterator_to_array($reader->jsonArray(), false))->toBe([1]);
    file_put_contents($this->tempFilePath, '[1,2,3]');
    expect(iterator_to_array($reader->jsonArray(), false))->toBe([1, 2, 3]);
});
