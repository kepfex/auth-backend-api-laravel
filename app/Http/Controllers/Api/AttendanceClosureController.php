<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\AttendanceClosureRunResource;
use App\Models\AttendanceClosureRun;
use App\Services\Attendance\AttendanceDailyClosureService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AttendanceClosureController
{
    private const RELATIONS = ['executedBy:id,name', 'classroom.grade:id,name', 'classroom.section:id,name'];

    private const PAGE = ['page' => 'integer|min:1|max:1000000', 'per_page' => 'integer|min:1|max:100'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            ...self::PAGE,
            'date' => 'date_format:Y-m-d',
            'from' => 'date_format:Y-m-d',
            'to' => ['date_format:Y-m-d', Rule::when($request->has('from'), 'after_or_equal:from')],
            'status' => 'in:running,completed,completed_with_errors,failed',
            'source' => 'in:manual,automatic,console',
            'scope' => 'in:institution,classroom',
            'grade_section_id' => 'integer|min:1|exists:grade_sections,id|prohibited_if:scope,institution',
        ]);
        $runs = AttendanceClosureRun::with(self::RELATIONS);
        foreach (['status', 'source', 'grade_section_id'] as $field) {
            if (isset($filters[$field])) {
                $runs->where($field, $filters[$field]);
            }
        }
        foreach (['date' => '=', 'from' => '>=', 'to' => '<='] as $field => $operator) {
            if (isset($filters[$field])) {
                $runs->where('attendance_date', $operator, $filters[$field]);
            }
        }
        if (isset($filters['scope'])) {
            $runs->whereNull('grade_section_id', 'and', $filters['scope'] === 'classroom');
        }

        return AttendanceClosureRunResource::collection(
            $runs->orderByDesc('id')->paginate($filters['per_page'] ?? 20)->appends($filters)
        );
    }

    public function show(AttendanceClosureRun $run): AttendanceClosureRunResource
    {
        return new AttendanceClosureRunResource($run->load(self::RELATIONS));
    }

    public function items(Request $request, AttendanceClosureRun $run): JsonResponse
    {
        $filters = $request->validate([
            ...self::PAGE,
            'outcome' => 'in:present,partial,absent,skipped,failed',
            'requires_review' => 'boolean',
            'grade_section_id' => 'integer|min:1',
            'enrollment_id' => 'integer|min:1',
        ]);
        $items = $run->items()->select(['id', 'enrollment_id', 'grade_section_id', 'outcome', 'reason', 'requires_review', 'recorded_at']);
        foreach (['outcome', 'requires_review', 'grade_section_id', 'enrollment_id'] as $field) {
            if (isset($filters[$field])) {
                $items->where($field, $filters[$field]);
            }
        }

        return response()->json($items->orderBy('id')->paginate($filters['per_page'] ?? 50)->appends($filters));
    }

    public function preview(Request $request, AttendanceDailyClosureService $engine): JsonResponse
    {
        [$date, $room] = $this->target($request, false);
        $result = $engine->preview($date, $room);
        $data = [
            'attendance_date' => $result->date,
            'grade_section_id' => $room,
            'scope' => $room === null ? 'institution' : 'classroom',
            'total_enrollments' => $result->evaluated,
            'would_close_count' => $result->closed(),
            'present_count' => $result->present,
            'partial_count' => $result->partial,
            'absent_count' => $result->absent,
            'skipped_count' => $result->skipped,
            'review_count' => count($result->issues),
            'failed_count' => count($result->failedIds),
        ];
        if ($request->user('api')->can('cierres.ver_errores')) {
            $data['skipped_by_reason'] = (object) $result->skippedByReason;
            $data['issues'] = (object) $result->issues;
            $data['failed_ids'] = $result->failedIds;
        }

        return response()->json(['data' => $data]);
    }

    public function store(Request $request, AttendanceDailyClosureService $engine): JsonResponse
    {
        [$date, $room] = $this->target($request, true);
        $lock = Cache::lock('attendance:scheduled:lock', 1800);
        if (! $lock->get()) {
            return response()->json(['message' => 'Hay un cierre en curso. Inténtalo más tarde.'], 409);
        }
        try {
            // El bloqueo temporal puede vencer mientras un lote largo sigue registrando actividad.
            $limit = now()->subHour();
            $active = AttendanceClosureRun::where('attendance_date', $date->toDateString())
                ->where('status', 'running')
                ->where(fn ($q) => $q->where('started_at', '>=', $limit)
                    ->orWhereHas('items', fn ($items) => $items->where('recorded_at', '>=', $limit)))
                ->exists();
            if ($active) {
                return response()->json(['message' => 'Hay una ejecución activa para esta fecha.'], 409);
            }
            $result = $engine->close($date, $room, $request->user('api'));
            $run = AttendanceClosureRun::with(self::RELATIONS)->findOrFail($result->runId);

            return (new AttendanceClosureRunResource($run))->response()->setStatusCode(201);
        } finally {
            $lock->release();
        }
    }

    private function target(Request $request, bool $write): array
    {
        // Evitar que un campo mal escrito convierta un cierre de aula en uno institucional.
        $rules = [
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'scope' => 'required|in:institution,classroom',
            'grade_section_id' => 'required_if:scope,classroom|missing_if:scope,institution|integer|min:1|exists:grade_sections,id',
        ];
        if ($write) {
            $rules['confirm'] = 'required|accepted';
        }
        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['scope' => 'Se recibieron campos no permitidos. Revisa el alcance.']);
        }
        $data = $request->validate($rules);

        return [
            CarbonImmutable::parse($data['date'], config('app.timezone')),
            isset($data['grade_section_id']) ? (int) $data['grade_section_id'] : null,
        ];
    }
}
