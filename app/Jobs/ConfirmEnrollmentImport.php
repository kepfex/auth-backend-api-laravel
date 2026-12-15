<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Imports\EnrollmentImport;
use App\Services\Imports\SchoolTemplate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ConfirmEnrollmentImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public bool $failOnTimeout = true;

    public function __construct(public int $batchId)
    {
        $this->onQueue('imports');
    }

    public function handle(EnrollmentImport $writer): void
    {
        DB::transaction(function () use ($writer) {
            $query = DB::table('import_batches')->where('id', $this->batchId);
            $batch = (clone $query)->lockForUpdate()->first();
            if (! $batch || $batch->status !== 'enrolling') {
                return;
            }
            if (! in_array($batch->type, ['integral', 'enrollments'], true)) {
                $this->stop('Tipo de archivo incorrecto.');

                return;
            }
            $user = User::find($batch->created_by);
            $permissions = ['importaciones.ver', ...SchoolTemplate::permissions($batch->type)];
            if (! $user?->is_active || ! $user->can($permissions)) {
                $this->stop('La cuenta ya no tiene permisos para esta carga.');

                return;
            }
            $rows = DB::table('import_rows')->where('import_batch_id', $batch->id);
            $summary = json_decode($batch->summary, true);
            $expected = $summary['sheets']['Matriculas'] ?? 0;
            $pending = (clone $rows)->where('sheet', 'Matriculas')->where('status', 'valid')->whereNotNull('encrypted_payload');
            if (($batch->purge_at && now()->gte($batch->purge_at)) || ! $expected ||
                (clone $pending)->count() !== $expected ||
                (clone $rows)->where('sheet', 'Matriculas')->count() !== $expected ||
                (clone $rows)->where('sheet', '!=', 'Matriculas')->where('status', 'processed')->count() !== $batch->total_rows - $expected) {
                $this->stop('La carga venció o sus filas cambiaron. Vuelve a validar el archivo.');

                return;
            }
            try {
                // El punto de guardado permite revertir matrículas y conservar observaciones.
                $summary['enrollments'] = DB::transaction(fn () => $writer->write($batch->id));
            } catch (ValidationException $e) {
                // Agrupa observaciones iguales para limitar las escrituras masivas.
                $groups = [];
                foreach ($e->errors() as $id => $errors) {
                    $groups[json_encode($errors)][] = $id;
                }
                foreach ($groups as $message => $ids) {
                    foreach (array_chunk($ids, 200) as $chunk) {
                        (clone $rows)->whereIn('id', $chunk)->update(['status' => 'invalid', 'errors' => $message, 'updated_at' => now()]);
                    }
                }
                $summary['invalid'] = count($e->errors());
                $summary['valid'] = $batch->total_rows - $summary['invalid'];
                $summary['message'] = 'No se guardaron nuevas matrículas. Corrige las observaciones y vuelve a subir el archivo.';
                $query->update(['status' => 'needs_review', 'summary' => json_encode($summary), 'finished_at' => now(), 'updated_at' => now()]);

                return;
            }
            $summary['pending_enrollments'] = 0;
            $pending->update(['status' => 'processed', 'encrypted_payload' => null, 'updated_at' => now()]);
            $query->update(['status' => 'completed', 'summary' => json_encode($summary),
                'finished_at' => now(), 'updated_at' => now(), 'purge_at' => now()->addDay()]);
        }, 3);
    }

    private function stop(string $message): void
    {
        DB::table('import_batches')->where('id', $this->batchId)->where('status', 'enrolling')
            ->update(['status' => 'failed', 'summary' => json_encode(['message' => $message]), 'finished_at' => now(), 'updated_at' => now()]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->stop('No se completó la importación. Verifica la cola y vuelve a validar el archivo.');
    }
}
