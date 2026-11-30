<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\FileManager;

use Countable;
use Generator;
use Infocyph\Pathwise\Exceptions\FileAccessException;
use Infocyph\Pathwise\Exceptions\MissingExtensionException;
use Infocyph\Pathwise\Utils\ReadablePathLocalizer;
use Infocyph\Pathwise\Utils\SerializedValueValidator;
use SimpleXMLElement;
use XMLReader;

/**
 * Memory-safe file reader with explicit, statically discoverable read modes.
 */
final class SafeFileReader implements Countable
{
    /** @var 1|2|null */
    private readonly ?int $lockType;

    private bool $cleanupLocalWorkingPath = false;

    private int $count = 0;

    /** @var resource|null */
    private $file;

    private bool $isLocked = false;

    private ?string $localWorkingPath = null;

    /**
     * Initializes the SafeFileReader.
     *
     * @param string $filename The path to the file to read.
     * @param string $mode The file mode to open the file with. Defaults to 'r'.
     * @param int|null $lockType Optional LOCK_SH or LOCK_EX. Adapter-backed files are
     *                           locked only on their localized working copy.
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly string $filename,
        private readonly string $mode = 'r',
        ?int $lockType = null,
    ) {
        if ($lockType !== null && $lockType !== LOCK_SH && $lockType !== LOCK_EX) {
            throw new \InvalidArgumentException('Reader lock type must be LOCK_SH, LOCK_EX, or null.');
        }
        $this->lockType = $lockType;
    }

    /**
     * Destructor for the SafeFileReader class.
     *
     * This method ensures that any locks held on the file are released
     * when the object is destroyed, preventing potential deadlocks
     * or access issues in subsequent file operations.
     */
    public function __destruct()
    {
        $this->releaseLock();
        if (is_resource($this->file)) {
            fclose($this->file);
        }
        if ($this->cleanupLocalWorkingPath && is_string($this->localWorkingPath) && is_file($this->localWorkingPath)) {
            $this->unlinkPathSilently($this->localWorkingPath);
        }
    }

    /**
     * @return Generator<int, string>
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function characters(): Generator
    {
        return $this->characterIterator($this->prepareRead());
    }

    /**
     * @return Generator<int, string>
     *
     * @throws \InvalidArgumentException
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function chunks(int $bytes = 65_536): Generator
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('Chunk size must be positive.');
        }

        return $this->binaryIterator($this->prepareRead(), $bytes);
    }

    /**
     * Returns the total number of elements read from the file.
     *
     * @return int The total number of elements read from the file.
     */
    #[\Override]
    public function count(): int
    {
        return $this->count;
    }

    /**
     * @return Generator<int, list<string|null>>
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function csv(string $separator = ',', string $enclosure = '"', string $escape = '\\'): Generator
    {
        return $this->csvIterator($this->prepareRead(), $separator, $enclosure, $escape);
    }

    /**
     * @param list<int> $widths
     *
     * @return Generator<int, list<string>>
     *
     * @throws \InvalidArgumentException
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function fixedWidth(array $widths): Generator
    {
        $file = $this->prepareRead();

        return $this->fixedWidthIterator($file, $this->validateWidths($widths));
    }

    /**
     * @return Generator<int, mixed>
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function jsonArray(): Generator
    {
        return $this->jsonArrayIteratorWithHandling($this->prepareRead());
    }

    /**
     * @return Generator<int, mixed>
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function jsonLines(): Generator
    {
        return $this->jsonIteratorWithHandling($this->prepareRead());
    }

    /**
     * @return Generator<int, string>
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function lines(): Generator
    {
        return $this->lineIterator($this->prepareRead());
    }

    /**
     * @return Generator<int, string>
     *
     * @throws \InvalidArgumentException
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function matchingLines(string $pattern): Generator
    {
        if ($pattern === '') {
            throw new \InvalidArgumentException('A regular-expression pattern is required.');
        }
        $file = $this->prepareRead();
        $this->validatePattern($pattern);

        return $this->matchingLineIterator($file, $pattern);
    }

    /**
     * @return Generator<int, list<string>>
     *
     * @throws \InvalidArgumentException
     * @throws FileAccessException
     * @throws \Throwable
     *
     * @api
     */
    public function regexMatches(string $pattern): Generator
    {
        if ($pattern === '') {
            throw new \InvalidArgumentException('A regular-expression pattern is required.');
        }
        $this->validatePattern($pattern);

        return $this->regexIterator($this->prepareRead(), $pattern);
    }

    /**
     * Releases the lock on the file.
     *
     * This method releases a shared lock if one has been previously acquired,
     * and marks the object as not being locked.
     */
    public function releaseLock(): void
    {
        if ($this->isLocked && is_resource($this->file)) {
            flock($this->file, LOCK_UN);
            $this->isLocked = false;
        }
    }

    /**
     * @return Generator<int, mixed>
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function serializedValues(): Generator
    {
        return $this->serializedIterator($this->prepareRead());
    }

    /**
     * @return Generator<int, SimpleXMLElement>
     *
     * @throws MissingExtensionException
     * @throws \InvalidArgumentException
     * @throws FileAccessException
     * @throws \Throwable
     */
    public function xmlElements(string $element): Generator
    {
        if (!extension_loaded('xmlreader')) {
            throw new MissingExtensionException('XML reading requires ext-xmlreader.');
        }
        if (!extension_loaded('simplexml')) {
            throw new MissingExtensionException('XML reading requires ext-simplexml.');
        }
        if ($element === '') {
            throw new \InvalidArgumentException('An XML element name is required.');
        }
        $this->prepareRead();

        return $this->xmlIterator($element);
    }

    /**
     * Reads the file in binary chunks of a specified size.
     *
     * This method reads the file in binary mode, yielding chunks of data
     * of the specified byte size until the end of the file is reached.
     * The count is incremented for each binary chunk read.
     *
     * @param positive-int $bytes The number of bytes to read in each chunk. Defaults to 65536.
     * @param resource $file
     * @return Generator Yields binary data chunks from the file.
     * @throws FileAccessException
     */
    private function binaryIterator($file, int $bytes = 65_536): Generator
    {
        while (true) {
            $chunk = fread($file, $bytes);
            if ($chunk === false || ($chunk === '' && !feof($file))) {
                throw new FileAccessException('Unable to read binary input.');
            }
            if ($chunk === '') {
                break;
            }
            yield $chunk;
            $this->count++;
        }
    }

    /**
     * Iterates over the file character by character.
     *
     * This function reads the file one character at a time, yielding each character.
     * The iteration is terminated when the end of the file is reached.
     * The count is incremented for each character read.
     *
     * @param resource $file
     * @return Generator Yields each character from the file.
     */
    private function characterIterator($file): Generator
    {
        while (($character = fgetc($file)) !== false) {
            yield $character;
            $this->count++;
        }
    }

    /**
     * Iterates over the file line by line, splitting each line into an array using the given CSV settings.
     *
     * The iterator is terminated when the end of the file is reached.
     *
     * The count is incremented each time a line is read.
     *
     * @param string $separator The character used to separate fields. Defaults to ','.
     * @param string $enclosure The character used to enclose fields. Defaults to '"'.
     * @param string $escape The character used to escape special characters. Defaults to '\\'.
     * @param resource $file
     * @return Generator An iterator over the CSV lines from the file.
     * @throws FileAccessException
     */
    private function csvIterator($file, string $separator = ',', string $enclosure = '"', string $escape = '\\'): Generator
    {
        while (($csvLine = fgetcsv($file, null, $separator, $enclosure, $escape)) !== false) {
            yield $csvLine;
            $this->count++;
        }
        if (!feof($file)) {
            throw new FileAccessException('Unable to read CSV input.');
        }
    }

    /** @throws FileAccessException */
    private function deserializeValue(string $serializedLine): mixed
    {
        $result = unserialize($serializedLine, ['allowed_classes' => false]);
        if ($result === false && $serializedLine !== 'b:0;') {
            throw new FileAccessException('Failed to unserialize data.');
        }

        if (SerializedValueValidator::containsUnsupportedValue($result)) {
            throw new FileAccessException(
                'Serialized objects are not allowed; serialized values must use safe scalar/array types.',
            );
        }

        return $result;
    }

    /**
     * Yields an array of fields for each line of the file, where each field is of a fixed width.
     *
     * The given $widths array is used to determine the width of each field.
     * The fields are extracted from each line using substr(), and are yielded as an array.
     *
     * @param list<int> $widths An array of positive integers, each specifying the width of a field.
     * @param resource $file
     * @return Generator Yields an array of fields for each line of the file.
     * @throws FileAccessException
     */
    private function fixedWidthIterator($file, array $widths): Generator
    {
        while (($line = fgets($file)) !== false) {
            $fields = [];
            $offset = 0;
            foreach ($widths as $width) {
                $fields[] = substr($line, $offset, $width);
                $offset += $width;
            }
            yield $fields;
            $this->count++;
        }
        if (!feof($file)) {
            throw new FileAccessException('Unable to read fixed-width input.');
        }
    }

    /**
     * @return resource
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    private function initiate()
    {
        if (is_resource($this->file)) {
            return $this->file;
        }
        $workingPath = $this->resolveReadablePath();
        if (!is_readable($workingPath)) {
            throw new FileAccessException("Cannot access file at path: {$this->filename}");
        }
        $file = fopen($workingPath, $this->mode);
        if ($file === false) {
            throw new FileAccessException("Cannot open file at path: {$this->filename}");
        }

        try {
            if ($this->lockType !== null && !flock($file, $this->lockType)) {
                throw new FileAccessException("Unable to lock file at path: {$this->filename}");
            }
        } catch (\Throwable $exception) {
            fclose($file);

            throw $exception;
        }
        $this->isLocked = $this->lockType !== null;
        $this->file = $file;

        return $file;
    }

    /**
     * Iterates over a JSON array with error handling.
     *
     * This function reads the entire content of the file, decodes it as a JSON array,
     * and yields each element. If the JSON decoding fails or the decoded value is not
     * an array, an exception is thrown.
     *
     * @param resource $file
     * @return Generator Yields each element of the JSON array.
     * @throws FileAccessException If decoding the JSON array fails.
     */
    private function jsonArrayIteratorWithHandling($file): Generator
    {
        $jsonContent = stream_get_contents($file);
        if (!is_string($jsonContent)) {
            throw new FileAccessException('JSON array decoding error: failed to read file content.');
        }

        try {
            $jsonArray = json_decode($jsonContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new FileAccessException('JSON array decoding error: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($jsonArray)) {
            throw new FileAccessException('JSON array decoding error: top-level value must be an array.');
        }
        foreach ($jsonArray as $element) {
            yield $element;
            $this->count++;
        }
    }

    /**
     * Iterates over a file, decoding each line as JSON with error handling.
     *
     * This function reads the file line by line, trims each line, and attempts to decode
     * it as a JSON object. If the JSON decoding fails, an exception is thrown.
     * Successfully decoded JSON objects are yielded one by one. The count
     * is incremented for each valid JSON line.
     *
     * @param resource $file
     * @return Generator Yields decoded JSON objects from each line of the file.
     * @throws FileAccessException If JSON decoding fails for any line.
     */
    private function jsonIteratorWithHandling($file): Generator
    {
        while (($rawLine = fgets($file)) !== false) {
            $line = trim($rawLine);
            if ($line !== '') {
                try {
                    $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    throw new FileAccessException('JSON decoding error: ' . $exception->getMessage(), 0, $exception);
                }
                yield $decoded;
                $this->count++;
            }
        }
    }

    /**
     * Iterates over the file line by line.
     *
     * This function reads the file one line at a time, yielding each line.
     * It continues until the end of the file is reached. The count is incremented for each line read.
     *
     * @param resource $file
     * @return Generator Yields each line from the file.
     */
    private function lineIterator($file): Generator
    {
        while (($line = fgets($file)) !== false) {
            yield $line;
            $this->count++;
        }
    }

    /**
     * @param resource $file
     * @param non-empty-string $pattern
     * @return Generator<int, string>
     */
    private function matchingLineIterator($file, string $pattern): Generator
    {
        while (($line = fgets($file)) !== false) {
            if (preg_match($pattern, $line) === 1) {
                yield $line;
                $this->count++;
            }
        }
    }

    /**
     * @return resource
     *
     * @throws FileAccessException
     * @throws \Throwable
     */
    private function prepareRead()
    {
        $file = $this->initiate();
        if (!rewind($file)) {
            throw new FileAccessException("Unable to rewind file: {$this->filename}");
        }
        $this->count = 0;

        return $file;
    }

    /**
     * Iterates over the file line by line, applying the given regex pattern to each line.
     *
     * For each line, if the regex pattern matches, the matches are yielded as an array.
     * The iteration is terminated when the end of the file is reached.
     *
     * The count is incremented each time a match is found.
     *
     * @param non-empty-string $pattern The regex pattern to apply to each line.
     * @param resource $file
     * @return Generator An iterator over the matches from the file.
     */
    private function regexIterator($file, string $pattern): Generator
    {
        while (($line = fgets($file)) !== false) {
            if (preg_match($pattern, $line, $matches)) {
                yield $matches;
                $this->count++;
            }
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException|FileAccessException
     * @throws \Throwable
     */
    private function resolveReadablePath(): string
    {
        $resolved = ReadablePathLocalizer::resolve($this->filename, $this->localWorkingPath);
        $this->localWorkingPath = $resolved['path'];
        $this->cleanupLocalWorkingPath = $resolved['cleanup'];

        return $this->localWorkingPath;
    }

    /**
     * Iterates over the file as a sequence of serialized PHP values.
     *
     * Each iteration yields the deserialized value from the current line of the
     * file. The iteration is terminated when the end of the file is reached.
     *
     * @param resource $file
     * @return Generator An iterator over the deserialized values from the file.
     * @throws FileAccessException If the data cannot be deserialized.
     */
    private function serializedIterator($file): Generator
    {
        while (($line = fgets($file)) !== false) {
            $serializedLine = trim($line);
            if ($serializedLine) {
                $result = $this->deserializeValue($serializedLine);
                yield $result;
                $this->count++;
            }
        }
    }

    private function unlinkPathSilently(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        set_error_handler(static fn(): bool => true);

        try {
            unlink($path);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param non-empty-string $pattern
     * @throws \InvalidArgumentException
     */
    private function validatePattern(string $pattern): void
    {
        set_error_handler(static fn(): bool => true);

        try {
            $valid = preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }
        if (!$valid) {
            throw new \InvalidArgumentException('Invalid regular-expression pattern.');
        }
    }

    /**
     * @param list<int> $widths
     * @return list<int>
     * @throws \InvalidArgumentException
     */
    private function validateWidths(array $widths): array
    {
        if ($widths === []) {
            throw new \InvalidArgumentException('At least one fixed-width field definition is required.');
        }
        foreach ($widths as $width) {
            if ($width < 1) {
                throw new \InvalidArgumentException('Fixed-width definitions must be positive integers.');
            }
        }

        return $widths;
    }

    /**
     * Reads an XML file and yields each element with the given name.
     *
     * The iterator yields a SimpleXMLElement for each element with the given name.
     * The elements are yielded in the order they appear in the file.
     *
     * Note that this iterator does not support seeking or rewinding.
     *
     * @param string $element The name of the element to yield.
     * @return Generator Yields each element with the given name.
     * @throws FileAccessException If the file cannot be opened or read.
     */
    private function xmlIterator(string $element): Generator
    {
        $reader = new XMLReader();
        if (!$reader->open($this->localWorkingPath ?? $this->filename)) {
            throw new FileAccessException("Failed to open XML file: {$this->filename}");
        }

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $element) {
                yield new SimpleXMLElement($reader->readOuterXml());
            }
        }
        $reader->close();
    }
}
