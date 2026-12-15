<?php

namespace App\Http\Controllers\Api;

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
            'processed' => $batch->processed_rows, 'total' => $batch->total_rows, 'summary' => json_decode($batch->summary ?? 'null',true),
            'issues' => $issues]], 200, ['Cache-Control' => 'private, no-store']);
    }
}
