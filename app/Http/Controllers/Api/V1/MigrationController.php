<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\Http\Resources\MigrationReportResource;
use App\Http\Resources\MigrationRunResource;
use App\Http\Resources\MigrationRunSummaryResource;
use App\Http\Resources\MigrationTargetResource;
use App\Http\Requests\RunMigrationRequest;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Support\Migration\MigrationHealthChecker;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoints de la API de migración (RF-06, §7).
 */
final class MigrationController extends Controller
{
    public function __construct(
        private readonly MigrationOrchestratorInterface $orchestrator,
        private readonly MigrationHealthChecker $healthChecker,
    ) {
    }

    /**
     * POST /api/v1/datamigrations/run — corrida síncrona con informe completo.
     */
    public function run(RunMigrationRequest $request): MigrationReportResource
    {
        $report = $this->orchestrator->run($request->toMigrationRequest());

        return new MigrationReportResource($report);
    }

    /**
     * GET /api/v1/datamigrations — histórico paginado.
     */
    public function index(Request $request): mixed
    {
        $runs = MigrationRun::query()
            ->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', '15'), 100));

        return MigrationRunSummaryResource::collection($runs);
    }

    /**
     * GET /api/v1/datamigrations/{id} — detalle de la corrida (3 niveles).
     */
    public function show(string $run): MigrationRunResource
    {
        $model = MigrationRun::query()
            ->with('targets.results')
            ->findOrFail((int) $run);

        return new MigrationRunResource($model);
    }

    /**
     * GET /api/v1/datamigrations/{id}/targets/{key} — detalle de un destino.
     */
    public function showTarget(string $run, string $key): MigrationTargetResource
    {
        $model = MigrationTarget::query()
            ->where('migration_run_id', (int) $run)
            ->where('destination_key', $key)
            ->with('results')
            ->firstOrFail();

        return new MigrationTargetResource($model);
    }

    /**
     * GET /api/v1/datamigrations/health — conectividad master + destinos.
     */
    public function health(): JsonResponse
    {
        return response()->json([
            'data' => $this->healthChecker->check(),
        ]);
    }
}
