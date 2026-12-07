<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Support\Migration\AdvisoryLockGuard;

/**
 * Fake del guard de concurrencia: concede o deniega según lo configurado
 * y registra las adquisiciones/liberaciones (test #14).
 */
final class FakeAdvisoryLockGuard extends AdvisoryLockGuard
{
    /** @var list<string> destinos cuyo lock se deniega */
    public array $deny = [];

    /** @var list<string> */
    public array $acquiredKeys = [];

    /** @var list<string> */
    public array $releasedKeys = [];

    public function __construct()
    {
        // No llama al constructor padre: fake sin DatabaseManager.
    }

    public function acquire(string $destinationKey): bool
    {
        $this->acquiredKeys[] = $destinationKey;

        return ! in_array($destinationKey, $this->deny, true);
    }

    public function release(string $destinationKey): void
    {
        $this->releasedKeys[] = $destinationKey;
    }
}
