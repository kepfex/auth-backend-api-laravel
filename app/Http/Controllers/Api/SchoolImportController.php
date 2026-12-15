<?php

namespace App\Http\Controllers\Api;

use App\Jobs\ConfirmEnrollmentImport;
use App\Jobs\ConfirmFamilyImport;
use App\Jobs\ValidateSchoolImport;
use App\Services\Imports\SchoolTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

final class SchoolImportController
{
    private function authorizeType(Request $request, string $type): void
    {
        foreach (SchoolTemplate::permissions($type) as $key) {
            abort_unless($request->user()->can($key), 403);
        }
    }

    public function template(Request $request, string $type, SchoolTemplate $templates): Response
    {
        $this->authorizeType($request, $type);

        return response($templates->generate($type), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="plantilla-'.$type.'.xlsx"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request, string $type): JsonResponse
    {
        $this->authorizeType($request, $type);
        $request->validate(['file' => 'required|file|extensions:xlsx|max:10240']);
        abort_unless(class_exists(ZipArchive::class) && class_exists(\XMLReader::class), 503, 'Habilita zip y xmlreader en PHP.');
        $file = $request->file('file');
        $zip = new ZipArchive;
        abort_unless($zip->open($file->getRealPath(), ZipArchive::RDONLY) === true, 422, 'Usa un libro XLSX válido.');
        $valid = $zip->locateName('xl/workbook.xml') !== false && $zip->locateName('[Content_Types].xml') !== false;
        $zip->close();
        abort_unless($valid, 422, 'Usa una plantilla de Excel válida.');
        $key = (string) Str::uuid();
        $path = $file->storeAs('school-imports', $key.'.xlsx', 'local');
        abort_unless($path, 503, 'No fue posible guardar el archivo.');
        try {
            $id = DB::table('import_batches')->insertGetId(['created_by' => $request->user()->id, 'request_key' => $key,
                'type' => $type, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 180), 'private_path' => $path,
                'file_hash' => hash_file('sha256', $file->getRealPath()), 'purge_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
            Bus::dispatch(new ValidateSchoolImport($id));
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            if (isset($id)) {
                DB::table('import_batches')->where('id', $id)->delete();
            }
            throw $e;
        }

        return response()->json(['data' => ['key' => $key, 'type' => $type]], 202);
    }

    public function confirmFamily(Request $request, string $key): JsonResponse
    {
        $request->validate(['confirm' => 'required|accepted']);
        $id = DB::transaction(function () use ($request, $key) {
            $batch = DB::table('import_batches')->where('request_key', $key)
                ->where('created_by', $request->user()->id)->lockForUpdate()->first();
            abort_unless($batch, 404);
            $this->authorizeType($request, $batch->type);
            abort_if($batch->type === 'enrollments', 422, 'Este archivo solo contiene matrículas.');
            if (in_array($batch->status, ['importing_family', 'families_imported', 'completed'], true)) {
                return null;
            }
            abort_if($batch->purge_at && now()->gte($batch->purge_at), 410, 'Carga vencida. Sube el archivo de nuevo.');
            abort_unless($batch->status === 'ready', 409, 'Se requiere una validación sin observaciones.');
            abort_unless(DB::table('import_rows')->where('import_batch_id', $batch->id)
                ->whereIn('sheet', ['Estudiantes', 'Apoderados', 'Vinculaciones'])->exists(), 422, 'No hay filas de familias.');
            DB::table('import_batches')->where('id', $batch->id)->update([
                'status' => 'importing_family', 'finished_at' => null, 'updated_at' => now(),
            ]);

            return $batch->id;
        }, 3);
        if ($id !== null) {
            try {
                Bus::dispatch(new ConfirmFamilyImport($id));
            } catch (Throwable $e) {
                DB::table('import_batches')->where('id', $id)->where('status', 'importing_family')
                    ->update(['status' => 'ready', 'updated_at' => now()]);
                throw $e;
            }
        }
        $status = DB::table('import_batches')->where('request_key', $key)->value('status');

        return response()->json(['data' => ['key' => $key, 'status' => $status]], $status === 'importing_family' ? 202 : 200);
    }

    public function confirmEnrollments(Request $request, string $key): JsonResponse
    {
        $request->validate(['confirm' => 'required|accepted']);
        $pending = DB::transaction(function () use ($request, $key) {
            $batch = DB::table('import_batches')->where('request_key', $key)
                ->where('created_by', $request->user()->id)->lockForUpdate()->first();
            abort_unless($batch, 404);
            $this->authorizeType($request, $batch->type);
            abort_unless(in_array($batch->type, ['integral', 'enrollments'], true), 422, 'Esta carga no admite matrículas.');
            if (in_array($batch->status, ['enrolling', 'completed'], true)) {
                abort_unless(isset(json_decode($batch->summary, true)['sheets']['Matriculas']), 422, 'No hay matrículas.');

                return null;
            }
            abort_if($batch->purge_at && now()->gte($batch->purge_at), 410, 'Carga vencida. Sube el archivo de nuevo.');
            abort_unless(in_array($batch->status, ['ready', 'families_imported'], true), 409, 'Primero valida el archivo sin observaciones.');
            $rows = DB::table('import_rows')->where('import_batch_id', $batch->id);
            abort_unless((clone $rows)->where('sheet', 'Matriculas')->exists(), 422, 'No hay matrículas.');
            abort_if((clone $rows)->where('sheet', '!=', 'Matriculas')->where('status', '!=', 'processed')->exists(), 409, 'Primero confirma las familias.');
            DB::table('import_batches')->where('id', $batch->id)->update([
                'status' => 'enrolling', 'finished_at' => null, 'updated_at' => now(),
            ]);

            return $batch;
        }, 3);
        if ($pending !== null) {
            $id = $pending->id;
            try {
                Bus::dispatch(new ConfirmEnrollmentImport($id));
            } catch (Throwable $e) {
                DB::table('import_batches')->where('id', $id)->where('status', 'enrolling')
                    ->update(['status' => $pending->status, 'finished_at' => $pending->finished_at, 'updated_at' => now()]);
                throw $e;
            }
        }
        $status = DB::table('import_batches')->where('request_key', $key)->value('status');

        return response()->json(['data' => ['key' => $key, 'status' => $status]], $status === 'enrolling' ? 202 : 200);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        $batch = DB::table('import_batches')->where('request_key', $key)->where('created_by', $request->user()->id)->first();
        abort_unless($batch, 404);
        $this->authorizeType($request, $batch->type);
        $request->validate(['page' => 'sometimes|integer|min:1|max:1000']);
        $issues = null;
        if ($batch->status === 'needs_review') {
            $issues = DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', 'invalid')
                ->orderBy('id')->paginate(50, ['sheet', 'row_number', 'errors'])->through(function ($row) {
                    $row->errors = json_decode($row->errors, true);

                    return $row;
                });
        }

        return response()->json(['data' => ['key' => $key, 'type' => $batch->type, 'status' => $batch->status,
            'processed' => $batch->processed_rows, 'total' => $batch->total_rows, 'summary' => json_decode($batch->summary ?? 'null', true),
            'issues' => $issues]], 200, ['Cache-Control' => 'private, no-store']);
    }
}
