<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\Repositories\Migration\Fakes\FakeSequenceSynchronizer;
use App\Repositories\Migration\Fakes\FakeSourceReader;
use App\Repositories\Migration\Fakes\SpyDestinationWriter;
use App\Services\Migration\UpsertTableMigrator;
use RuntimeException;

function migratorDestination(): DestinationConfig
{
    return DestinationConfig::fromArray('sucursal_oeste', []);
}

it('aplica upsert por chunks y acumula estadisticas de la tabla', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);
    $destination = migratorDestination();

    $reader = new FakeSourceReader([
        ['idpais' => 1, 'nombrepais' => 'Cuba', 'codigopais' => 'CUB'],
        ['idpais' => 2, 'nombrepais' => 'Mexico', 'codigopais' => 'MEX'],
    ]);

    $writer = new SpyDestinationWriter(new ChunkStats(rowsInserted: 1, rowsUpdated: 1)); // 1 insert, 1 update
    $sequences = new FakeSequenceSynchronizer();

    $migrator = new UpsertTableMigrator($reader, $writer, $sequences, chunkSize: 500);

    $result = $migrator->migrate($table, $destination);

    expect($result->rowsRead)->toBe(2)
        ->and($result->rowsInserted)->toBe(1)
        ->and($result->rowsUpdated)->toBe(1)
        ->and($result->status)->toBe('ok')
        ->and($result->chunksProcessed)->toBe(1)
        ->and($writer->calls)->toHaveCount(1)          // un solo chunk
        ->and($sequences->synced)->toContain('nom_pais');
});

it('trocea en múltiples chunks cuando excede el chunk_size', function () {
    $rows = array_map(
        fn (int $i): array => ['idpais' => $i, 'nombrepais' => "Pais {$i}", 'codigopais' => 'C'],
        range(1, 5),
    );

    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);
    $writer = new SpyDestinationWriter(new ChunkStats(rowsInserted: 1, rowsUpdated: 0));
    $migrator = new UpsertTableMigrator(
        new FakeSourceReader($rows),
        $writer,
        new FakeSequenceSynchronizer(),
        chunkSize: 2,
    );

    $result = $migrator->migrate($table, migratorDestination());

    expect($writer->calls)->toHaveCount(3)             // chunks 2+2+1
        ->and($result->chunksProcessed)->toBe(3)
        ->and($result->rowsRead)->toBe(5)
        ->and($result->rowsInserted)->toBe(5);
});

it('propaga el fallo del writer y marca la tabla failed', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);

    $writer = new SpyDestinationWriter(
        new ChunkStats(rowsInserted: 0, rowsUpdated: 0),
        throwOnUpsert: new RuntimeException('SQLSTATE[23505]: violacion de PK'),
    );

    $migrator = new UpsertTableMigrator(
        new FakeSourceReader([['idpais' => 1]]),
        $writer,
        new FakeSequenceSynchronizer(),
        chunkSize: 500,
    );

    $result = $migrator->migrate($table, migratorDestination());

    expect($result->status)->toBe('failed')
        ->and($result->errorMessage)->toContain('SQLSTATE[23505]');
});

it('marca la tabla skipped cuando no existe en el destino', function () {
    $table = TableConfig::fromArray('no_existente', ['conflict_columns' => ['id']]);

    $writer = new SpyDestinationWriter(new ChunkStats(rowsInserted: 0, rowsUpdated: 0));
    $writer->missingTables = ['no_existente'];

    $migrator = new UpsertTableMigrator(
        new FakeSourceReader([['id' => 1]]),
        $writer,
        new FakeSequenceSynchronizer(),
        chunkSize: 500,
    );

    $result = $migrator->migrate($table, migratorDestination());

    expect($result->status)->toBe('skipped')
        ->and($result->errorMessage)->toContain('no existe en el destino')
        ->and($writer->calls)->toHaveCount(0);
});

it('deshabilita y restaura los triggers alrededor de la carga (RF-08)', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);

    $writer = new SpyDestinationWriter(new ChunkStats(rowsInserted: 1, rowsUpdated: 0));

    $migrator = new UpsertTableMigrator(
        new FakeSourceReader([['idpais' => 1]]),
        $writer,
        new FakeSequenceSynchronizer(),
        chunkSize: 500,
        disableTriggers: true,
    );

    $migrator->migrate($table, migratorDestination());

    expect($writer->disableTriggerCalls)->toBe(1)
        ->and($writer->enableTriggerCalls)->toBe(1);
});

it('emite evento warning por PK compuesta (sin secuencia única)', function () {
    $table = TableConfig::fromArray('dat_marcanaturaleza', [
        'conflict_columns' => ['idmarca', 'idnaturaleza'],
    ]);

    $migrator = new UpsertTableMigrator(
        new FakeSourceReader([['idmarca' => 1, 'idnaturaleza' => 2]]),
        new SpyDestinationWriter(new ChunkStats(rowsInserted: 1, rowsUpdated: 0)),
        new FakeSequenceSynchronizer(),
        chunkSize: 500,
    );

    $result = $migrator->migrate($table, migratorDestination());

    expect($result->status)->toBe('ok')
        ->and($result->events)->toHaveCount(1)
        ->and($result->events[0]['code'])->toBe('sequence_sync_skipped')
        ->and($result->events[0]['level'])->toBe('warning');
});

it('no sincroniza secuencias cuando sync_sequences = false', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);
    $sequences = new FakeSequenceSynchronizer();

    $migrator = new UpsertTableMigrator(
        new FakeSourceReader([['idpais' => 1]]),
        new SpyDestinationWriter(new ChunkStats(rowsInserted: 1, rowsUpdated: 0)),
        $sequences,
        chunkSize: 500,
        syncSequences: false,
    );

    $migrator->migrate($table, migratorDestination());

    expect($sequences->synced)->toHaveCount(0);
});
