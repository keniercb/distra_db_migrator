<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\SequenceSynchronizerInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;

/**
 * Fake del sincronizador de secuencias: registra las tablas sincronizadas.
 */
final class FakeSequenceSynchronizer implements SequenceSynchronizerInterface
{
    /** @var list<string> */
    public array $synced = [];

    public function synchronize(TableConfig $table, DestinationConfig $destination): void
    {
        $this->synced[] = $table->name;
    }
}
