<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceJustification;
use App\Models\AttendanceMark;
use App\Services\Attendance\Reports\AttendanceClassificationService;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

class AttendanceClassificationTest extends TestCase
{
    private function classify(string $state, array $approvals = [], array $marks = [], bool $closed = true): array
    {
        $day = (new AttendanceDay)->forceFill(['status' => $state, 'closed_at' => $closed ? now() : null]);
        $day->setRelation('marks', new Collection(array_map(fn ($id, $status) => (new AttendanceMark)->forceFill(compact('id', 'status')), array_keys($marks), $marks)));
        $day->setRelation('justifications', new Collection(array_map(fn ($data) => new AttendanceJustification(['attendance_mark_id' => $data[0], 'status' => $data[1]]), $approvals)));

        return (new AttendanceClassificationService)->classify($day, true, true);
    }

    public function test_only_closed_enrolled_school_days_are_countable(): void
    {
        $service = new AttendanceClassificationService;
        foreach ([[false, true, 'NM'], [true, false, 'NL'], [true, true, 'PE']] as [$enrolled,$school,$code]) {
            $this->assertSame(['code' => $code, 'countable' => false, 'incidents' => []], $service->classify(null, $enrolled, $school));
        }
        $this->assertSame('PE', $this->classify('present', closed: false)['code']);
        $this->assertSame('PE', $this->classify('pending')['code']);
    }

    public function test_approved_day_justifications_do_not_create_presence(): void
    {
        foreach ([['absent', 'F', 'FJ'], ['partial', 'P', 'PJ']] as [$state,$base,$covered]) {
            $this->assertSame($base, $this->classify($state, [[null, 'pending'], [null, 'rejected'], [42, 'approved']])['code']);
            $this->assertSame($covered, $this->classify($state, [[null, 'approved']])['code']);
        }
    }

    public function test_double_shift_has_one_state_and_independent_incidents(): void
    {
        $result = $this->classify('present', [[1, 'approved'], [3, 'pending']], [1 => 'late', 2 => 'early', 3 => 'late', 4 => 'on_time']);
        $this->assertSame('A', $result['code']);
        $this->assertTrue($result['countable']);
        $this->assertSame(['TJ', 'SA', 'T'], array_column($result['incidents'], 'code'));
        $this->assertSame([true, false, false],array_column($result['incidents'],'justified'));
    }
}
