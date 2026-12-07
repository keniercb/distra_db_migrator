<?php

declare(strict_types=1);

namespace App\Support\Migration;

use App\Exceptions\Migration\DependencyCycleException;

/**
 * Ordenamiento topológico (algoritmo de Kahn) con desempate alfabético:
 * el resultado es determinista y auditable (RF-03).
 */
final class TopologicalSorter
{
    /**
     * @param  list<string>        $nodes Nombres de tablas a ordenar.
     * @param  array<string, list<string>> $edges Aristas hijo => [padres] (el hijo depende del padre).
     * @return list<string> Nodos en orden topológico (padres primero).
     *
     * @throws DependencyCycleException si el grafo contiene un ciclo.
     */
    public function sort(array $nodes, array $edges): array
    {
        $nodes = array_values(array_unique($nodes));
        $nodeSet = array_flip($nodes);

        // Grado de entrada (dependencias) y adyacencia padre => [hijos].
        $inDegree = array_fill_keys($nodes, 0);
        $adjacency = array_fill_keys($nodes, []);

        foreach ($edges as $child => $parents) {
            foreach ($parents as $parent) {
                // Autorreferencias (árboles idpadre, §2.3): con triggers off la
                // carga intra-tabla es libre; no imponen orden ni son ciclo.
                if ($parent === $child) {
                    continue;
                }

                // Solo aristas entre nodos conocidos; las FK hacia fuera del conjunto se ignoran.
                if (! isset($nodeSet[$parent]) || ! isset($nodeSet[$child])) {
                    continue;
                }

                $inDegree[$child]++;
                $adjacency[$parent][] = $child;
            }
        }

        // Cola de nodos listos, en orden alfabético para desempate determinista.
        $ready = [];
        foreach ($nodes as $node) {
            if ($inDegree[$node] === 0) {
                $ready[] = $node;
            }
        }
        sort($ready);

        $sorted = [];
        $queue = $ready;

        while ($queue !== []) {
            $node = array_shift($queue);
            $sorted[] = $node;

            $newlyReady = [];
            foreach ($adjacency[$node] as $child) {
                if (--$inDegree[$child] === 0) {
                    $newlyReady[] = $child;
                }
            }
            sort($newlyReady);

            // Insertar preservando orden global alfabético de la cola.
            $queue = array_values(array_unique(array_merge($queue, $newlyReady)));
            sort($queue);
        }

        if (count($sorted) !== count($nodes)) {
            $this->raiseCycle($nodes, $inDegree);
        }

        return $sorted;
    }

    /**
     * Identifica las tablas que quedaron en el ciclo y lanza la excepción.
     *
     * @param  list<string>              $nodes
     * @param  array<string, int>        $inDegree
     *
     * @throws DependencyCycleException
     */
    private function raiseCycle(array $nodes, array $inDegree): never
    {
        $stuck = array_values(
            array_filter($nodes, fn (string $node): bool => $inDegree[$node] > 0)
        );
        sort($stuck);

        throw DependencyCycleException::detected($stuck !== [] ? $stuck : $nodes);
    }
}
