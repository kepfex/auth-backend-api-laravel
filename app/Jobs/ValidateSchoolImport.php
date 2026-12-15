<?php

namespace App\Jobs;

use App\Services\Imports\RowChecks;
use App\Services\Imports\WorkbookReader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnexpectedValueException;

final class ValidateSchoolImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public bool $failOnTimeout = true;

    public function __construct(public int $batchId)
    {
        $this->onQueue('imports');
    }

    public function handle(WorkbookReader $reader, RowChecks $checks): void
    {
        $query = DB::table('import_batches')->where('id', $this->batchId);
        if (! (clone $query)->where('status', 'uploaded')->update(['status' => 'validating', 'started_at' => now(), 'updated_at' => now()])) {
            return;
        }
        $batch = $query->first();
        $buffer = [];
        $total = $invalid = 0;
        $sheets = [];
        try {
            $path = Storage::disk('local')->path($batch->private_path);
            if (! hash_equals($batch->file_hash, hash_file('sha256', $path))) {
                throw new UnexpectedValueException('El archivo cambió. Vuelve a cargarlo.');
            }
            foreach ($reader->rows($path, $batch->type) as [$sheet,$n,$values,$errors]) {
                $errors = array_merge($errors, $checks->check($sheet, $n, $values));
                $total++;
                $invalid += (int) (bool) $errors;
                $sheets[$sheet] = ($sheets[$sheet] ?? 0) + 1;
                $buffer[] = ['import_batch_id' => $batch->id, 'sheet' => $sheet, 'row_number' => $n,
                    'status' => $errors ? 'invalid' : 'valid', 'errors' => json_encode($errors, JSON_THROW_ON_ERROR),
                    'encrypted_payload' => Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR)),
                    'created_at' => now(), 'updated_at' => now()];
                if (count($buffer) === 100) {
                    $this->flush($buffer, $total);
                    $buffer = [];
                }
            }
            if (! $total) {
                throw new UnexpectedValueException('No se encontraron datos desde la fila 5.');
            }
            if ($buffer) {
                $this->flush($buffer, $total);
            }
            $query->update(['status' => $invalid ? 'needs_review' : 'ready', 'total_rows' => $total, 'processed_rows' => $total,
                'summary' => json_encode(['valid' => $total - $invalid, 'invalid' => $invalid, 'sheets' => $sheets]),
                'finished_at' => now(), 'updated_at' => now()]);
        } catch (UnexpectedValueException $e) {
            $this->reject($e->getMessage());
        } finally {
            $this->removeFile($batch->private_path);
        }
    }

    private function flush(array $rows, int $processed): void
    {
        DB::transaction(function () use ($rows, $processed) {
            DB::table('import_rows')->insert($rows);
            DB::table('import_batches')->where('id', $this->batchId)->update(['processed_rows' => $processed, 'updated_at' => now()]);
        });
    }

    private function removeFile(?string $path): void
    {
        if ($path && Storage::disk('local')->delete($path)) {
            DB::table('import_batches')->where('id', $this->batchId)->update(['private_path' => null]);
        }
    }

    private function reject(string $message): void
    {
        DB::transaction(function () use ($message) {
            DB::table('import_rows')->where('import_batch_id', $this->batchId)->delete();
            DB::table('import_batches')->where('id', $this->batchId)->update(['status' => 'failed', 'processed_rows' => 0,
                'summary' => json_encode(['message' => $message]), 'finished_at' => now(), 'updated_at' => now()]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $batch = DB::table('import_batches')->where('id', $this->batchId)->first();
        if (! $batch || ! in_array($batch->status, ['uploaded', 'validating'], true)) {
            return;
        }
        $this->reject('No se completó la validación. Revisa el servicio de colas y vuelve a cargar el archivo.');
        $this->removeFile($batch->private_path);
    }
}
