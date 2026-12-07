<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\SourceReaderInterface;
use App\DataTransferObjects\Migration\TableConfig;
use Generator;

/**
 * Fake del reader: devuelve las filas inyectadas en chunks (tests unitarios).
 */
final class FakeSourceReader implements SourceReaderInterface
{
    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(private readonly array $rows = [])
    {
    }

    public function readChunks(TableConfig $table, int $chunkSize): Generator
    {
        $chunkSize = max(1, $chunkSize);

        foreach (array_chunk($this->rows, $chunkSize) as $chunk) {
            if ($chunk !== []) {
                yield $chunk;
            }
        }
    }
}
