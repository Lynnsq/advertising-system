<?php

declare(strict_types=1);

namespace App\Domain\Export;

use InvalidArgumentException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use Throwable;

class AdExportWriterFactory
{
    public function makeWriter(string $format): WriterInterface
    {
        return match (strtolower(trim($format))) {
            'csv' => new CsvWriter(new CsvOptions(SHOULD_ADD_BOM: true)),
            'xlsx' => new XlsxWriter(new XlsxOptions(SHOULD_USE_INLINE_STRINGS: true)),
            default => throw new InvalidArgumentException("Unsupported export format: {$format}. Expected csv or xlsx."),
        };
    }

    /**
     * Stream headers and row data (individual rows or row chunks) to a CSV or XLSX file using OpenSpout v5.
     *
     * @param  list<string>  $headers
     * @param  iterable<int|string, list<scalar|null>|list<list<scalar|null>>>|callable(): iterable<int|string, list<scalar|null>|list<list<scalar|null>>>  $rows
     * @param  callable(int): void|null  $onProgress
     * @return array{file_path: string, file_size: int, row_count: int}
     */
    public function write(
        string $format,
        string $filePath,
        array $headers,
        iterable|callable $rows,
        ?callable $onProgress = null,
    ): array {
        $directory = dirname($filePath);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Failed to create export directory: {$directory}");
        }

        $writer = $this->makeWriter($format);
        $dataRowCount = 0;

        $writer->openToFile($filePath);

        try {
            if ($headers !== []) {
                $writer->addRow(Row::fromValues(array_values($headers)));
            }

            $iterable = is_callable($rows) ? $rows() : $rows;

            foreach ($iterable as $item) {
                if (! is_array($item)) {
                    continue;
                }

                if ($item !== [] && is_array(reset($item))) {
                    foreach ($item as $chunkRow) {
                        if (! is_array($chunkRow)) {
                            continue;
                        }

                        $writer->addRow(Row::fromValues(array_values($chunkRow)));
                        $dataRowCount++;
                    }

                    if ($onProgress !== null) {
                        $onProgress($dataRowCount);
                    }

                    continue;
                }

                /** @var list<bool|float|int|string|null> $flatRow */
                $flatRow = array_values($item);
                $writer->addRow(Row::fromValues($flatRow));
                $dataRowCount++;

                if ($onProgress !== null && $dataRowCount % 100 === 0) {
                    $onProgress($dataRowCount);
                }
            }

            $writer->close();
        } catch (Throwable $e) {
            try {
                $writer->close();
            } catch (Throwable) {
                // Ignore secondary close error while rethrowing primary write failure.
            }

            throw $e;
        }

        if ($onProgress !== null) {
            $onProgress($dataRowCount);
        }

        clearstatcache(true, $filePath);
        $fileSize = is_file($filePath) ? (int) filesize($filePath) : 0;

        return [
            'file_path' => $filePath,
            'file_size' => $fileSize,
            'row_count' => $dataRowCount,
        ];
    }
}
