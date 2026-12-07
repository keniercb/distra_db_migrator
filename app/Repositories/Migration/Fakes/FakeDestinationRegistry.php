<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\DestinationRegistryInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\Exceptions\Migration\DestinationNotFoundException;

/**
 * Fake del registro de destinos: destinos inyectados directamente.
 */
final class FakeDestinationRegistry implements DestinationRegistryInterface
{
    /**
     * @param array<string, DestinationConfig> $destinations
     */
    public function __construct(private readonly array $destinations = [])
    {
    }

    public function enabled(): array
    {
        return $this->destinations;
    }

    public function get(string $key): DestinationConfig
    {
        if (! isset($this->destinations[$key])) {
            throw DestinationNotFoundException::notConfigured($key);
        }

        return $this->destinations[$key];
    }
}
