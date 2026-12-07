<?php

declare(strict_types=1);

use App\Exceptions\Migration\DependencyCycleException;
use App\Support\Migration\TopologicalSorter;

it('ordena topológicamente: nom_pais antes que nom_moneda', function () {
    $order = (new TopologicalSorter())->sort(
        ['nom_pais', 'nom_moneda', 'dat_monedaentidad'],
        ['nom_moneda' => ['nom_pais'], 'dat_monedaentidad' => ['nom_moneda']],
    );

    expect($order)->toBe(['nom_pais', 'nom_moneda', 'dat_monedaentidad']);
});

it('detecta ciclos y lanza DependencyCycleException', function () {
    $sorter = new TopologicalSorter();

    expect(fn () => $sorter->sort(['a', 'b'], ['a' => ['b'], 'b' => ['a']]))
        ->toThrow(DependencyCycleException::class);
});

it('ignora aristas hacia nodos fuera del conjunto (cross-schema)', function () {
    $order = (new TopologicalSorter())->sort(
        ['nom_pais', 'dat_monedaentidad'],
        ['dat_monedaentidad' => ['nom_filaestruc']], // padre externo al conjunto
    );

    expect($order)->toBe(['dat_monedaentidad', 'nom_pais']);
});

it('desempata alfabéticamente para un orden determinista', function () {
    $order = (new TopologicalSorter())->sort(
        ['zeta', 'alfa', 'beta', 'gamma'],
        [],
    );

    expect($order)->toBe(['alfa', 'beta', 'gamma', 'zeta']);
});

it('ignora autorreferencias (árboles idpadre, §2.3)', function () {
    $order = (new TopologicalSorter())->sort(
        ['nom_naturaleza', 'nom_pais'],
        ['nom_naturaleza' => ['nom_naturaleza']],
    );

    expect($order)->toBe(['nom_naturaleza', 'nom_pais']);
});

it('ordena cadenas largas respetando cada FK', function () {
    $order = (new TopologicalSorter())->sort(
        ['d', 'c', 'b', 'a'],
        ['b' => ['a'], 'c' => ['b'], 'd' => ['c']],
    );

    expect($order)->toBe(['a', 'b', 'c', 'd']);
});
