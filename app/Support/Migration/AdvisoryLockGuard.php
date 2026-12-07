<?php

declare(strict_types=1);

namespace App\Support\Migration;

use Illuminate\Database\DatabaseManager;

/**
 * Guarda de concurrencia por destino (RF-11): advisory lock de PostgreSQL
 * sobre la conexión default de la API, con namespace 'dm_run:' por clave.
 * Sin DatabaseManager (tests unitarios con fakes) se comporta como siempre
 * concedido.
 */
class AdvisoryLockGuard
{
    public function __construct(
        protected readonly ?DatabaseManager $database = null,
    ) {
    }

    /**
     * Intenta adquirir el lock del destino (no bloqueante).
     *
     * Tolerante a fallos de infraestructura (p. ej. la BD de la API no es
     * PostgreSQL en entornos de test): el guard es una defensa, no un
     * mecanismo de corrección — ante la duda concede.
     */
    public function acquire(string $destinationKey): bool
    {
        if ($this->database === null) {
            return true;
        }

        try {
            $result = $this->database->connection()->selectOne(
                'SELECT pg_try_advisory_lock(hashtext(?)) AS acquired',
                [$this->lockKey($destinationKey)],
            );
        } catch (\Throwable) {
            return true;
        }

        $acquired = $result?->acquired ?? false;

        return is_bool($acquired) ? $acquired : in_array($acquired, ['t', 'true', '1', 1], true);
    }

    /**
     * Libera el lock del destino.
     */
    public function release(string $destinationKey): void
    {
        if ($this->database === null) {
            return;
        }

        try {
            $this->database->connection()->statement(
                'SELECT pg_advisory_unlock(hashtext(?))',
                [$this->lockKey($destinationKey)],
            );
        } catch (\Throwable) {
            // Mejor esfuerzo: si la conexión ya no está, el lock expira con la sesión.
        }
    }

    protected function lockKey(string $destinationKey): string
    {
        return 'dm_run:'.$destinationKey;
    }
}
