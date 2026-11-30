<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\FileManager\Concerns;

use Infocyph\Pathwise\Exceptions\FileAccessException;
use Infocyph\Pathwise\Exceptions\MissingExtensionException;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\SerializedValueValidator;
use SimpleXMLElement;

trait SafeFileWriterWriteConcern
{
    /**
     * Write content and verify checksum against the persisted file.
     *
     * @throws FileAccessException
     * @throws \ValueError
     */
    public function writeAndVerify(string $content, string $algorithm = 'sha256'): self
    {
        if (!in_array($algorithm, hash_algos(), true)) {
            throw new FileAccessException("Unsupported checksum algorithm: {$algorithm}");
        }

        $this->initiate('w');
        $this->truncate(0);
        $this->writeBinary($content);
        $this->flush();

        if ($this->atomicWriteEnabled) {
            $this->close();
        } elseif ($this->isRemoteTarget()) {
            $this->syncWorkingCopyBack();
        }

        $fileHash = $this->isRemoteTarget()
            ? FlysystemHelper::checksum($this->filename, $algorithm)
            : hash_file($algorithm, $this->filename);
        if (!is_string($fileHash) || !hash_equals(hash($algorithm, $content), $fileHash)) {
            throw new FileAccessException("Checksum verification failed for {$this->filename}.");
        }

        return $this;
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeBinary(string $data): int
    {
        return $this->performWrite('binary', fn(): int|false => $this->writeBinaryData($data));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeCharacters(string $characters): int
    {
        return $this->performWrite('characters', fn(): int|false => $this->writeBinaryData($characters));
    }

    /**
     * @param list<string|int|float|bool|null> $row
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeCsv(array $row, string $separator = ',', string $enclosure = '"', string $escape = '\\'): int
    {
        return $this->performWrite('csv', fn(): int|false => $this->writeCsvRow($row, $separator, $enclosure, $escape));
    }

    /**
     * @param list<string|int|float|bool|null> $data
     * @param list<int> $widths
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeFixedWidth(array $data, array $widths): int
    {
        if ($widths === [] || array_any($widths, static fn(int $width): bool => $width < 1)) {
            throw new FileAccessException('Fixed-width definitions must be positive integers.');
        }

        return $this->performWrite('fixed-width', fn(): int|false => $this->writeFixedWidthData($data, $widths));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeJson(mixed $data, bool $prettyPrint = false): int
    {
        return $this->performWrite('json', fn(): int|false => $this->writeJsonEncodedLine($data, $prettyPrint));
    }

    /**
     * @param array<int|string, mixed> $data
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeJsonArray(array $data, bool $prettyPrint = false): int
    {
        return $this->performWrite('json-array', fn(): int|false => $this->writeJsonEncodedLine($data, $prettyPrint));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeLine(string $content): int
    {
        return $this->performWrite('line', fn(): int|false => $this->writeLineData($content));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeMatchingLine(string $content, string $pattern): int
    {
        return $this->performWrite('matching-line', fn(): int|false => $this->writeMatchingLineData($content, $pattern));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeSerialized(mixed $data): int
    {
        return $this->performWrite('serialized', fn(): int|false => $this->writeSerializedData($data));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\MissingExtensionException
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    public function writeXml(SimpleXMLElement $element): int
    {
        if (!extension_loaded('simplexml')) {
            throw new MissingExtensionException('XML writing requires ext-simplexml.');
        }

        return $this->performWrite('xml', fn(): int|false => $this->writeXmlData($element));
    }

    /**
     * @param callable(): (int|false) $write
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    private function performWrite(string $type, callable $write): int
    {
        $this->initiate($this->append ? 'a' : 'w');
        $written = $write();
        if ($written === false) {
            throw new FileAccessException("Unable to perform {$type} write for {$this->filename}.");
        }
        $this->writeInitialized = true;
        $this->trackWriteType($type);

        return $written;
    }

    /**
     * @return resource
     * @throws FileAccessException
     */
    private function requireFileHandle()
    {
        if (!is_resource($this->file)) {
            throw new FileAccessException("Cannot write to file: {$this->filename}");
        }

        return $this->file;
    }

    /**
     * Tracks the number of times a write type is called.
     *
     * @param string $type The type of write (e.g. 'character', 'line', 'csv', etc.).
     */
    private function trackWriteType(string $type): void
    {
        $type = strtolower($type);
        $this->writeTypesCount[$type] ??= 0;
        $this->writeTypesCount[$type]++;
    }

    /**
     * Writes a string of binary data to the file.
     *
     * This function takes a string of binary data and writes it to the file.
     * The write count is incremented after writing the data.
     *
     * @param string $data The binary data to write.
     *
     * @return int|false The number of bytes written, or false on failure.
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    private function writeBinaryData(string $data): int|false
    {
        $this->writeCount++;

        return fwrite($this->requireFileHandle(), $data);
    }

    /**
     * Writes a row of data to the file in CSV format.
     *
     * This function takes an array of data and writes it to the file
     * as a CSV line using the specified separator, enclosure, and
     * escape characters. It increments the write count after writing.
     *
     * @param array<int, string|int|float|bool|null> $row The data to write as a CSV line.
     * @param string $separator The character used to separate fields. Defaults to ','.
     * @param string $enclosure The character used to enclose fields. Defaults to '"'.
     * @param string $escape The character used to escape special characters. Defaults to '\\'.
     *
     * @return int|false The number of bytes written, or false on failure.
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    private function writeCsvRow(
        array $row,
        string $separator = ',',
        string $enclosure = '"',
        string $escape = '\\',
    ): int|false {
        $this->writeCount++;

        return fputcsv($this->requireFileHandle(), $row, $separator, $enclosure, $escape);
    }

    /**
     * Writes a line of fixed-width fields to the file.
     *
     * The given $data array is padded and written to the file, with each
     * element padded to the corresponding width in the $widths array.
     *
     * @param array<int, string|int|float|bool|null> $data The data to write. Each element is written as a string.
     * @param array<int, int> $widths The widths of each field. Each element is a positive integer.
     * @return int|false The number of bytes written, or false on failure.
     * @throws FileAccessException If the count of $data does not match the count of $widths.
     */
    private function writeFixedWidthData(array $data, array $widths): int|false
    {
        if (count($data) !== count($widths)) {
            throw new FileAccessException('Data and widths arrays must match.');
        }
        $line = '';
        foreach ($data as $index => $field) {
            $width = $widths[$index] ?? null;
            if (!is_int($width)) {
                throw new FileAccessException('Widths must contain integers.');
            }

            $line .= str_pad((string) $field, $width);
        }
        $this->writeCount++;

        return fwrite($this->requireFileHandle(), $line . PHP_EOL);
    }

    /** @throws FileAccessException */
    private function writeJsonEncodedLine(mixed $data, bool $prettyPrint): int|false
    {
        $jsonOptions = JSON_THROW_ON_ERROR | ($prettyPrint ? JSON_PRETTY_PRINT : 0);

        try {
            $jsonData = json_encode($data, $jsonOptions);
        } catch (\JsonException $exception) {
            throw new FileAccessException('JSON encoding failed: ' . $exception->getMessage(), 0, $exception);
        }
        $this->writeCount++;

        return fwrite($this->requireFileHandle(), $jsonData . PHP_EOL);
    }

    /**
     * Writes a line of text to the file.
     *
     * This function takes a string of content and writes it to the file,
     * appending a newline character at the end.
     * The write count is incremented after writing the data.
     *
     * @param string $content The content to write to the file.
     *
     * @return int|false The number of bytes written, or false on failure.
     *
     * @throws \Infocyph\Pathwise\Exceptions\FileAccessException
     */
    private function writeLineData(string $content): int|false
    {
        $this->writeCount++;

        return fwrite($this->requireFileHandle(), $content . PHP_EOL);
    }

    /**
     * Writes the given content to the file if it matches the specified pattern.
     *
     * This function checks if the provided content matches the given regex pattern.
     * If a match is found, the content is written to the file with a newline appended.
     * The write count is incremented each time content is successfully written.
     *
     * @param string $content The content to be checked and potentially written.
     * @param string $pattern The regex pattern to match against the content.
     * @return int|false The number of bytes written, or false on failure.
     * @throws FileAccessException
     */
    private function writeMatchingLineData(string $content, string $pattern): int|false
    {
        if ($pattern === '') {
            throw new FileAccessException('Invalid regular-expression pattern.');
        }
        set_error_handler(static fn(): bool => true);

        try {
            $matched = preg_match($pattern, $content);
        } finally {
            restore_error_handler();
        }
        if ($matched === false) {
            throw new FileAccessException('Invalid regular-expression pattern.');
        }
        if ($matched === 1) {
            $this->writeCount++;

            return fwrite($this->requireFileHandle(), $content . PHP_EOL);
        }

        return 0;
    }

    /**
     * Writes a serialized representation of the given data to the file.
     *
     * The `serialize` function is used to convert the data into a string
     * representation. The resulting string is then written to the file,
     * followed by a newline.
     *
     * @param mixed $data The data to serialize and write.
     * @return int|false The number of bytes written, or false on failure.
     * @throws FileAccessException
     */
    private function writeSerializedData(mixed $data): int|false
    {
        if (SerializedValueValidator::containsUnsupportedValue($data)) {
            throw new FileAccessException('Serialized values must contain only safe scalar and array types.');
        }
        $serializedData = serialize($data);
        if (str_contains($serializedData, "\n") || str_contains($serializedData, "\r")) {
            throw new FileAccessException('Line-delimited serialized values cannot contain line breaks.');
        }

        $this->writeCount++;

        return fwrite($this->requireFileHandle(), $serializedData . PHP_EOL);
    }

    /**
     * Writes an XML element to the file.
     *
     * This function takes a SimpleXMLElement, converts it to an XML string,
     * and writes it to the file, appending a newline character.
     *
     * @param SimpleXMLElement $element The XML element to write.
     * @return int|false The number of bytes written, or false on failure.
     * @throws FileAccessException
     */
    private function writeXmlData(SimpleXMLElement $element): int|false
    {
        $xml = $element->asXML();
        if (!is_string($xml)) {
            throw new FileAccessException('XML serialization failed.');
        }
        $this->writeCount++;

        return fwrite($this->requireFileHandle(), $xml . PHP_EOL);
    }
}
