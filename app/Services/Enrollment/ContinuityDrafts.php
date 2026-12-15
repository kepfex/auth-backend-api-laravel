<?php

namespace App\Services\Enrollment;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ContinuityDrafts
{
    public function __construct(private ContinuityPreview $preview, private EnrollmentService $enrollments) {}

    private function owned(int $owner): Builder
    {
        return DB::table('enrollment_batches')->where('type', 'continuity')->where('created_by', $owner);
    }

    public function pending(int $owner): Collection
    {
        return $this->owned($owner)->where('status', 'draft')->orderByDesc('updated_at')
            ->get(['id', 'source_grade_section_id', 'academic_year_id', 'grade_section_id', 'enrollment_date', 'updated_at']);
    }

    private function batch(int $owner, int $id, bool $lock = false): object
    {
        $query = $this->owned($owner)->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? abort(404);
    }

    private function items(int $id): Builder
    {
        return DB::table('enrollment_batch_items')->where('enrollment_batch_id', $id);
    }

    // Una versión representa exactamente las decisiones guardadas y el padrón de origen revisado.
    private function version(object $batch, bool $lock = false): string
    {
        $query = DB::table('enrollments')->where('grade_section_id', $batch->source_grade_section_id)->orderBy('id');
        if ($lock) {
            $query->sharedLock();
        }
        $rows = $query->get(['id', 'student_id', 'academic_year_id', 'status']);

        return hash('sha256', $batch->request_key.'|'.$rows->toJson());
    }

    private function check(object $batch, string $version): void
    {
        abort_if($batch->status !== 'draft', 409, 'Esta operación ya se confirmó.');
        abort_unless(hash_equals($this->version($batch, true), $version), 409, 'Cambió el borrador o la lista de origen. Vuelve a revisarlos.');
    }

    public function read(int $owner, int $id): array
    {
        return DB::transaction(fn () => $this->detail($this->batch($owner, $id, true)));
    }

    private function detail(object $batch): array
    {
        $items = $this->items($batch->id)->orderBy('student_id')->get([
            'source_enrollment_id', 'student_id', 'decision', 'grade_section_id', 'enrollment_id',
        ]);
        $result = ['id' => $batch->id, 'status' => $batch->status, 'source_grade_section_id' => $batch->source_grade_section_id,
            'academic_year_id' => $batch->academic_year_id, 'grade_section_id' => $batch->grade_section_id,
            'enrollment_date' => $batch->enrollment_date, 'items' => $items,
            'summary' => ['total' => $items->count(), 'created' => $items->whereNotNull('enrollment_id')->count()] + $items->countBy('decision')->all()];
        if ($batch->status === 'draft') {
            $result['version'] = $this->version($batch);
        }

        return $result;
    }

    private function reviewed(array $data): Collection
    {
        $rows = $this->preview->build($data)['items'];
        // En la vista previa se admiten excepciones. Al guardar, cada decisión debe ser explícita.
        if ($rows->count() !== count($data['items'])) {
            throw ValidationException::withMessages(['items' => 'Revisa y envía una decisión por cada matrícula de origen.']);
        }

        return $rows;
    }

    public function save(int $owner, array $data, ?int $id = null, ?string $version = null): array
    {
        return DB::transaction(function () use ($owner, $data, $id, $version) {
            if ($id !== null) {
                $batch = $this->batch($owner, $id, true);
                $this->check($batch, $version);
            }
            $rows = $this->reviewed($data);
            $values = ['request_key' => (string) Str::uuid(), 'source_grade_section_id' => $data['source_grade_section_id'],
                'academic_year_id' => $data['academic_year_id'], 'grade_section_id' => $data['grade_section_id'] ?? null,
                'enrollment_date' => $data['enrollment_date'], 'updated_at' => now()];
            if ($id === null) {
                $id = DB::table('enrollment_batches')->insertGetId($values + ['type' => 'continuity', 'created_by' => $owner, 'created_at' => now()]);
            } else {
                $this->owned($owner)->where('id', $id)->update($values);
                $this->items($id)->delete();
            }
            foreach ($rows->chunk(100) as $chunk) {
                DB::table('enrollment_batch_items')->insert($chunk->map(fn ($r) => [
                    'enrollment_batch_id' => $id, 'student_id' => $r['student_id'], 'source_enrollment_id' => $r['source_enrollment_id'],
                    'grade_section_id' => $r['grade_section_id'], 'decision' => $r['decision'],
                    'status' => 'reviewed_'.$r['source_status'], 'created_at' => now(), 'updated_at' => now(),
                ])->values()->all());
            }

            return $this->detail($this->batch($owner, $id));
        }, 3);
    }

    public function discard(int $owner, int $id, string $version): void
    {
        DB::transaction(function () use ($owner, $id, $version) {
            $this->check($this->batch($owner, $id, true), $version);
            $this->owned($owner)->where('id', $id)->delete();
        });
    }

    public function confirm(int $owner, int $id, string $version): array
    {
        return DB::transaction(function () use ($owner, $id, $version) {
            $batch = $this->batch($owner, $id, true);
            if ($batch->status === 'completed') {
                return $this->detail($batch);
            }
            $this->check($batch, $version);
            $items = $this->items($id)->orderBy('student_id')->get();
            $rows = $this->reviewed([
                'source_grade_section_id' => $batch->source_grade_section_id, 'academic_year_id' => $batch->academic_year_id,
                'grade_section_id' => $batch->grade_section_id,
                'items' => $items->map(fn ($item) => (array) $item)->all(),
            ])->keyBy('source_enrollment_id');
            if (! $items->contains(fn ($item) => in_array($item->decision, ['promote', 'repeat'], true))) {
                throw ValidationException::withMessages(['items' => 'Selecciona al menos un estudiante para matricular.']);
            }
            foreach ($items as $item) {
                $row = $rows->get($item->source_enrollment_id);
                abort_if(! $row || $row['student_id'] != $item->student_id, 409, 'Cambió la matrícula de origen.');
                if (! in_array($item->decision, ['promote', 'repeat'], true)) {
                    continue;
                }
                abort_if($item->status !== 'reviewed_'.$row['source_status'], 409,
                    'Cambió el estado de una matrícula de origen. Revisa y vuelve a guardar el borrador.');
                $new = $this->enrollments->create(['academic_year_id' => $batch->academic_year_id,
                    'student_id' => $item->student_id, 'grade_section_id' => $item->grade_section_id,
                    'enrollment_date' => $batch->enrollment_date]);
                $this->items($id)->where('id', $item->id)->update(['enrollment_id' => $new->id, 'status' => 'enrolled', 'updated_at' => now()]);
            }
            $this->items($id)->whereNull('enrollment_id')->update(['status' => 'skipped', 'updated_at' => now()]);
            $this->owned($owner)->where('id', $id)->update(['status' => 'completed', 'confirmed_at' => now(), 'finished_at' => now(), 'updated_at' => now()]);

            return $this->detail($this->batch($owner,$id));
        }, 3);
    }
}
