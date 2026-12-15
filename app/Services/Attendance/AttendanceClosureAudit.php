<?php

namespace App\Services\Attendance;

use App\Data\Attendance\DailyClosureSummary;
use App\Enums\AttendanceDayStatus;
use App\Models\AttendanceClosureItem;
use App\Models\AttendanceClosureRun;
use App\Models\Enrollment;
use App\Models\User;
use Carbon\CarbonImmutable;
use RuntimeException;

final class AttendanceClosureAudit
{
    public function start(string $date, ?int $classroomId, ?User $actor, CarbonImmutable $start): int
    {
        return AttendanceClosureRun::query()->insertGetId([
            'attendance_date' => $date,
            'grade_section_id' => $classroomId,
            'source' => $actor ? 'manual' : 'automatic',
            'executed_by_user_id' => $actor?->getKey(),
            'started_at' => $start->format('Y-m-d H:i:s.v'),
            'status' => 'running',
        ]);
    }

    /** Se invoca dentro de la misma transacción que el cierre de la matrícula. */
    public function record(int $runId, Enrollment $candidate, AttendanceDayStatus|string|null $result): void
    {
        $review = is_string($result) && DailyClosureSummary::requiresReview($result);
        $outcome = $result instanceof AttendanceDayStatus ? $result->value : ($result === null ? 'failed' : 'skipped');
        $increments = ['total_enrollments' => 1, $outcome.'_count' => 1];
        if ($review) {
            $increments['review_count'] = 1;
        }
        $item = new AttendanceClosureItem;
        $item->forceFill([
            'run_id' => $runId,
            'enrollment_id' => $candidate->id,
            'grade_section_id' => $candidate->grade_section_id,
            'outcome' => $outcome,
            'reason' => is_string($result) ? $result : ($result === null ? 'enrollment_failed' : null),
            'requires_review' => $review,
            'recorded_at' => now(),
        ]);
        if (! $item->save() || AttendanceClosureRun::query()->whereKey($runId)
            ->where('status', 'running')->toBase()->incrementEach($increments) !== 1) {
            throw new RuntimeException('No se pudo registrar el resultado del cierre.');
        }
    }

    public function finish(int $runId, int $startNs, bool $aborted = false): void
    {
        $run = AttendanceClosureRun::findOrFail($runId);
        $status = match (true) {
            $aborted => 'failed',
            $run->failed_count > 0 => 'completed_with_errors',
            default => 'completed',
        };
        $changed = AttendanceClosureRun::query()->whereKey($runId)->where('status', 'running')->update([
            'status' => $status,
            'error_code' => $aborted ? 'run_interrupted' : null,
            'finished_at' => now()->format('Y-m-d H:i:s.v'),
            'duration_ms' => intdiv(hrtime(true) - $startNs, 1_000_000),
        ]);
        if ($changed !== 1) {
            throw new RuntimeException('No se pudo finalizar el historial de cierre.');
        }
    }
}
