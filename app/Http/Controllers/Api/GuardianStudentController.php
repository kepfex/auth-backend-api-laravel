<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\GuardianStudentResource;
use App\Models\AttendanceDay;
use App\Models\AttendanceMark;
use App\Services\Push\AttendanceNoticeDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class GuardianStudentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $students = $this->students($request)->orderBy('students.id')->get();

        return GuardianStudentResource::collection($students);
    }

    public function show(Request $request, string $student): GuardianStudentResource
    {
        return new GuardianStudentResource($this->students($request)->findOrFail($student));
    }

    public function attendance(Request $request, string $student, string $period, string $date): JsonResponse
    {
        $id = $this->students($request)->findOrFail($student)->id;
        validator(['date' => $date], ['date' => 'required|date_format:Y-m-d|after_or_equal:1900-01-01|before_or_equal:today'])->validate();
        $anchor = CarbonImmutable::parse($date);
        [$from, $end] = match ($period) {
            'week' => [$anchor->startOfWeek(1), $anchor->startOfWeek(1)->addDays(6)],
            'month' => [$anchor->startOfMonth(), $anchor->endOfMonth()],
            default => [$anchor, $anchor],
        };
        $to = min($end->toDateString(), today()->toDateString());
        $days = AttendanceDay::whereHas('enrollment', fn ($q) => $q->where('student_id', $id))
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to)->with('marks')->orderByDesc('date')->get()
            ->map(fn ($day) => [
                'date' => $day->date->toDateString(),
                'status' => $day->status->value,
                'label' => $day->status->label(),
                'closed' => $day->isClosed(),
                'marks' => $day->marks->map(fn ($mark) => [
                    'time' => $mark->recorded_at->format('H:i:s'),
                    'event' => $mark->event_type->label(),
                    'status' => $mark->status->value,
                    'label' => $mark->status->label(),
                ]),
            ]);

        return response()->json(['from' => $from->toDateString(), 'to' => $to, 'data' => $days])
            ->header('Cache-Control', 'private, no-store');
    }

    private function inbox(Request $request): Builder
    {
        $ids = $this->students($request)->pluck('students.id');

        return DB::table('guardian_notices as n')
            ->join('student_guardians as sg', 'sg.id', '=', 'n.student_guardian_id')
            ->where('sg.guardian_id', $request->user('api')->person->guardian->id)
            ->whereIn('sg.student_id', $ids)->where('sg.receives_notifications', true);
    }

    public function notices(Request $request, ?string $before = null): JsonResponse
    {
        $query = $this->inbox($request);
        $unread = (clone $query)->whereNull('n.read_at')->count();
        $rows = $query->when($before !== null, fn ($q) => $q->where('n.id', '<', $before))
            ->orderByDesc('n.id')->limit(31)
            ->get(['n.id', 'sg.student_id', 'n.attendance_mark_id', 'n.event', 'n.recorded_at', 'n.read_at']);
        $page = $rows->take(30);
        // Enriquecer solo la página ya autorizada, sin alterar la bandeja ni su paginación.
        $marks = AttendanceMark::with(AttendanceNoticeDetails::RELATIONS)
            ->whereIn('id', $page->pluck('attendance_mark_id'))->get()->keyBy('id');
        $data = $page->map(function ($row) use ($marks) {
            $mark = $marks->get($row->attendance_mark_id);
            unset($row->attendance_mark_id);
            // Comprobar que la marcación corresponde al estudiante del vínculo.
            if (!$mark || $mark->attendanceDay->enrollment->student_id != $row->student_id) {
                return (array) $row;
            }

            return [...(array) $row, ...AttendanceNoticeDetails::fromMark($mark)];
        });

        return response()->json(['data' => $data, 'unread' => $unread,
            'next' => $rows->count() > 30 ? $page->last()->id : null])
            ->header('Cache-Control', 'private, no-store');
    }

    public function readNotice(Request $request, string $notice): JsonResponse
    {
        $query = $this->inbox($request)->where('n.id', $notice);
        abort_unless((clone $query)->exists(), 404);
        $query->whereNull('n.read_at')->update(['read_at' => now()]);

        return response()->json(['read' => true]);
    }

    private function students(Request $request): BelongsToMany
    {
        $person = $request->user('api')->person;
        $guardian = $person?->guardian;

        abort_unless($person?->is_active && $guardian?->is_active, 403);

        return $guardian->students()
            ->whereHas('person')
            ->with('person:id,first_names,paternal_surname,maternal_surname');
    }
}
