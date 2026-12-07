<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\DataTransferObjects\Migration\MigrationRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validación del payload de POST /run (RF-09, RNF-07). Ambos campos opcionales:
 * omitidos => todos los destinos y tablas habilitadas en config.
 */
final class RunMigrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // API interna sin autenticación (decisión del cliente, §1).
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'destinations' => ['nullable', 'array'],
            'destinations.*' => ['string', Rule::in($this->configuredDestinationKeys())],
            'tables' => ['nullable', 'array'],
            'tables.*' => ['string', Rule::in($this->configuredTableNames())],
        ];
    }

    /**
     * Mensajes en español (identificadores en inglés, documentación en español: RNF-10).
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'destinations.array' => 'El campo destinations debe ser una lista de claves de destino.',
            'destinations.*.in' => "Destino ':input' no configurado.",
            'destinations.*.string' => 'Cada destino debe ser una clave de texto.',
            'tables.array' => 'El campo tables debe ser una lista de nombres de tabla.',
            'tables.*.in' => "Tabla ':input' no configurada o excluida (sin PK).",
            'tables.*.string' => 'Cada tabla debe ser un nombre de texto.',
        ];
    }

    /**
     * DTO de la capa de aplicación.
     */
    public function toMigrationRequest(): MigrationRequest
    {
        return new MigrationRequest(
            requestedDestinations: $this->filled('destinations') ? (array) $this->input('destinations') : null,
            requestedTables: $this->filled('tables') ? (array) $this->input('tables') : null,
        );
    }

    /**
     * @return list<string>
     */
    private function configuredDestinationKeys(): array
    {
        return array_keys(config('data_migration.destinations', []));
    }

    /**
     * @return list<string>
     */
    private function configuredTableNames(): array
    {
        return array_keys(config('data_migration.tables', []));
    }
}
