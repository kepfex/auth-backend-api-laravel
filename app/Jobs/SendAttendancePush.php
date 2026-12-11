<?php

namespace App\Jobs;

use App\Enums\AttendanceMarkSource;
use App\Models\AttendanceMark;
use App\Services\Push\GuardianPushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class SendAttendancePush implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public function __construct(public int $markId, public string $sessionId, public int $guardianId)
    {
        $this->onConnection('attendance');
    }

    public function handle(GuardianPushSender $sender): void
    {
        $mark = AttendanceMark::with('attendanceDay.enrollment.student')->find($this->markId);
        if ($mark?->source !== AttendanceMarkSource::Qr) {
            return;
        }

        $result = $sender->sendAttendance($mark, $this->sessionId, $this->guardianId);
        if ($result['failed'] > 0) {
            throw new RuntimeException(implode(' ', $result['errors']));
        }
    }
}
