<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\AttendanceReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AttendanceIndividualReportController
{
    public function __invoke(Request $request, AttendanceReportScope $scope, AttendanceReportService $reports): JsonResponse
    {
        $rules = ['academic_year_id' => 'sometimes|integer|min:1', 'educational_level_id' => 'sometimes|integer|min:1', 'student_id' => 'sometimes|integer|min:1', 'q' => 'sometimes|string|min:2|max:80|prohibits:student_id'];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['filters' => 'Hay filtros no admitidos.']);
        }
        $input = $request->validate($rules);
        $user = $request->user('api');
        $today = today()->toDateString();
        $years = AcademicYear::whereDate('start_date', '<=', $today)->orderByDesc('start_date')->get();
        $year = isset($input['academic_year_id']) ? $years->firstWhere('id', (int) $input['academic_year_id']) : $years->first();
        abort_if(! $year && isset($input['academic_year_id']), 404);
        $from = $year?->start_date->toDateString() ?? $today;
        $to = min($today, $year?->end_date->toDateString() ?? $today);
        $periods = $scope->periods($user, 'individual', $from, $to);
        $data = ['years' => $years->map->only(['id', 'name']), 'year_id' => $year?->id, 'scope' => $periods === null ? 'institution' : 'assigned', 'matches' => [], 'profile' => null];
        if ($year && (isset($input['student_id']) || isset($input['q']))) {
            $level = isset($input['educational_level_id']) ? (int) $input['educational_level_id'] : null;
            $base = Enrollment::where('academic_year_id', $year->id)->whereDate('enrollment_date', '<=', $to)
                ->when($level, fn ($q) => $q->whereHas('gradeSection.grade',
                    fn ($grade) => $grade->where('educational_level_id', $level)))
                ->whereHas('student.person')->with(['student:id,student_code,person_id', 'student.person:id,first_names,paternal_surname,maternal_surname']);
            if (isset($input['student_id'])) {
                $e = $base->where('student_id', $input['student_id'])->firstOrFail();
                $history = $reports->individual($user, $e, $from, $to, $level);
                if ($level && $request->routeIs('attendance.excel', 'attendance.pdf')) {
                    $data['level_name'] = $e->gradeSection->grade->educationalLevel->name;
                }
                $data['profile'] = [...$this->identity($e), 'enrollment_id' => $e->id,
                    'enrolled_on' => $periods === null ? $e->enrollment_date->toDateString() : null,
                    'status' => $periods === null ? $e->status->label() : null, 'photo' => $this->photo($e->student_id), ...$history];
            } else {
                $terms = preg_split('/\s+/', Str::lower(Str::ascii($input['q'])), -1, PREG_SPLIT_NO_EMPTY);
                if (! $terms) {
                    throw ValidationException::withMessages(['q' => 'Escribe un nombre o código.']);
                }
                $matches = [];
                $base->select('id', 'student_id', 'grade_section_id', 'enrollment_date', 'status')->chunkById(100, function ($batch) use (&$matches, $terms, $periods, $from, $to) {
                    $candidates = [];
                    foreach ($batch as $e) {
                        $id = $this->identity($e);
                        $text = Str::lower(Str::ascii($id['name'].' '.$id['student_code']));
                        foreach ($terms as $term) {
                            if (! str_contains($text, $term)) {
                                continue 2;
                            }
                        }
                        $candidates[$e->id] = $id;
                    }
                    if (! $candidates) {
                        return;
                    }
                    if ($periods === null) {
                        $matches += $candidates;

                        return;
                    }
                    $visible = $this->visibleIds($batch->whereIn('id', array_keys($candidates)), $periods, $from, $to);
                    $matches += array_intersect_key($candidates, $visible);
                });
                $data['matches'] = collect($matches)->sortBy(fn ($r) => Str::lower(Str::ascii($r['name'])).$r['student_code'])->take(20)->values();
                $data['more'] = count($matches) > 20;
            }
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function identity(Enrollment $e): array
    {
        $p = $e->student->person;

        return ['id' => $e->student_id, 'student_code' => $e->student->student_code, 'name' => trim($p->paternal_surname.' '.$p->maternal_surname).', '.$p->first_names];
    }

    // Verificar también el buscador. Un cierre de otra aula no acredita acceso al alumno.
    private function visibleIds(Collection $batch, Collection $periods, string $from, string $to): array
    {
        $ids = $batch->pluck('id');
        $snapshots = DB::table('attendance_closure_items as i')->join('attendance_closure_runs as r', 'r.id', '=', 'i.run_id')
            ->whereIn('i.enrollment_id', $ids)->whereBetween('r.attendance_date', [$from, $to])
            ->whereIn('i.outcome', ['present', 'partial', 'absent'])->orderBy('i.id')
            ->get(['i.enrollment_id', 'i.grade_section_id', 'r.attendance_date']);
        $taken = $visible = [];
        foreach ($snapshots as $s) {
            $d = $s->attendance_date;
            if (isset($taken[$s->enrollment_id][$d])) {
                continue;
            }
            $taken[$s->enrollment_id][$d] = true;
            foreach ($periods->get($s->grade_section_id, []) as $p) {
                if ($p->start_date->toDateString() <= $d && (! $p->end_date || $p->end_date->toDateString() >= $d)) {
                    $visible[$s->enrollment_id] = true;
                }
            }
        }
        foreach (DB::table('attendance_days')->whereIn('enrollment_id', $ids)->whereNotNull('closed_at')->get(['enrollment_id', 'date']) as $day) {
            $taken[$day->enrollment_id][substr($day->date, 0, 10)] = true;
        }
        foreach ($batch as $e) {
            if (isset($visible[$e->id]) || $e->status !== EnrollmentStatus::Enrolled) {
                continue;
            }
            foreach ($periods->get($e->grade_section_id, []) as $p) {
                $d = max($from, $p->start_date->toDateString(), $e->enrollment_date->toDateString());
                $last = min($to, $p->end_date?->toDateString() ?? $to);
                for ($cursor = CarbonImmutable::parse($d); $cursor->toDateString() <= $last; $cursor = $cursor->addDay()) {
                    if (! isset($taken[$e->id][$cursor->toDateString()])) {
                        $visible[$e->id] = true;

                        continue 3;
                    }
                }
            }
        }

        return $visible;
    }

    private function photo(int $student): ?string
    {
        $path = "student-photos/{$student}.jpg";
        $disk = Storage::disk('local');
        if (! $disk->exists($path) || $disk->size($path) > 524288) {
            return null;
        }
        $raw = $disk->get($path);
        if (! $raw || (@getimagesizefromstring($raw)[2] ?? 0) !== IMAGETYPE_JPEG) {
            return null;
        }

        return 'data:image/jpeg;base64,'.base64_encode($raw);
    }
}
