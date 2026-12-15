<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Imports\FamilyImport;
use App\Services\Imports\SchoolTemplate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ConfirmFamilyImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public bool $failOnTimeout = true;

    public function __construct(public int $batchId)
    {
        $this->onQueue('imports');
    }

    public function handle(FamilyImport $writer): void
    {
        DB::transaction(function () use ($writer) {
            $query = DB::table('import_batches')->where('id', $this->batchId);
            $batch = (clone $query)->lockForUpdate()->first();
            if (! $batch || $batch->status !== 'importing_family') {
                return;
            }
            $user = User::find($batch->created_by);
            $permissions = ['importaciones.ver', ...SchoolTemplate::permissions($batch->type)];
            if (! $user?->is_active || ! $user->can($permissions)) {
                $this->stop('La cuenta ya no tiene permisos para esta carga.');

                return;
            }
            $rows = DB::table('import_rows')->where('import_batch_id', $batch->id);
            if (($batch->purge_at && now()->gte($batch->purge_at)) || ! $batch->total_rows ||
                (clone $rows)->where('status', 'valid')->count() !== $batch->total_rows) {
                $this->stop('La carga venció o sus filas cambiaron. Vuelve a validar el archivo.');

                return;
            }
            $summary = json_decode($batch->summary, true);
            try {
                // El punto de guardado permite revertir altas y conservar observaciones.
                $summary['family'] = DB::transaction(fn () => $writer->write($batch->id));
            } catch (ValidationException $e) {
                foreach ($e->errors() as $id => $errors) {
                    (clone $rows)->where('id', $id)->update(['status' => 'invalid', 'errors' => json_encode($errors), 'updated_at' => now()]);
                }
                $summary['invalid'] = count($e->errors());
                $summary['valid'] = $batch->total_rows - $summary['invalid'];
                $summary['message'] = 'No se guardaron cambios. Corrige las observaciones y vuelve a subir el archivo.';
                $query->update(['status' => 'needs_review', 'summary' => json_encode($summary), 'finished_at' => now(), 'updated_at' => now()]);

                return;
            }
            $pending = (clone $rows)->where('sheet', 'Matriculas')->count();
            $summary['pending_enrollments'] = $pending;
            (clone $rows)->where('sheet', '!=', 'Matriculas')->update(['status' => 'processed', 'encrypted_payload' => null, 'updated_at' => now()]);
            $query->update(['status' => $pending ? 'families_imported' : 'completed', 'summary' => json_encode($summary),
                'finished_at' => now(), 'updated_at' => now(), 'purge_at' => now()->addDay()]);
        }, 3);
    }

    private function stop(string $message): void
    {
        DB::table('import_batches')->where('id', $this->batchId)->where('status', 'importing_family')
            ->update(['status' => 'failed', 'summary' => json_encode(['message' => $message]), 'finished_at' => now(), 'updated_at' => now()]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->stop('No se completó la importación. Verifica la cola y vuelve a validar el archivo.');
    }
}
