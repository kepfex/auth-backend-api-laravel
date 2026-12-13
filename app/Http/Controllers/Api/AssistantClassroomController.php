<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttendanceScheduleResource;
use App\Http\Resources\GradeSectionResource;
use App\Models\Enrollment;
use App\Services\Attendance\ScheduleResolver;
use App\Services\Auth\AssistantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AssistantClassroomController extends Controller
{
    public function index(Request $request, AssistantAccess $access): AnonymousResourceCollection
    {
        $rooms = $access->classrooms($request->user('api'), today()->toDateString())
            ->with(['academicYear', 'grade.educationalLevel', 'section'])->get();

        return GradeSectionResource::collection($rooms);
    }

    public function students(
        Request $request,
        string $classroom,
        AssistantAccess $access,
        ScheduleResolver $resolver
    ): JsonResponse {
        $today = today();
        $room = $access->classrooms($request->user('api'), $today->toDateString())
            ->findOrFail($classroom);
        $enrollments = $room->enrollments()
            ->where('status', EnrollmentStatus::Enrolled->value)
            ->where('academic_year_id', $room->academic_year_id)
            ->whereDate('enrollment_date', '<=', $today)
            ->whereHas('student.person')
            ->with('student.person')->get();

        $schedule = $enrollments->isEmpty() ? null : $resolver->resolve($enrollments->first(), $today);

        return response()->json([
            'data' => $enrollments->map(function (Enrollment $enrollment) {
                $student = $enrollment->student;
                return [
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $student->id,
                    'student_code' => $student->student_code,
                    'first_names' => $student->person->first_names,
                    'paternal_surname' => $student->person->paternal_surname,
                    'maternal_surname' => $student->person->maternal_surname,
                ];
            }),
            'schedule' => $schedule ? new AttendanceScheduleResource($schedule->load('events')) : null,
        ]);
    }
}
