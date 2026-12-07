<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\DestinationConfig;

/**
 * Contrato del registro de bases de datos destino.
 */
interface DestinationRegistryInterface
{
    /**
     * Destinos habilitados desde config.
     *
     * @return array<string, DestinationConfig>
     */
    public function enabled(): array;

    /**
     * Devuelve un destino por su clave (y registra su conexión dinámica en runtime).
     *
     * @throws \App\Exceptions\Migration\DestinationNotFoundException si no está configurado o no está habilitado.
     */
    public function get(string $key): DestinationConfig;
}
