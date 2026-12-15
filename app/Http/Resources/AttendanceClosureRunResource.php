<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceClosureRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $room = $this->classroom;

        return [
            'id' => $this->id,
            'attendance_date' => $this->attendance_date->toDateString(),
            'scope' => $this->grade_section_id === null ? 'institution' : 'classroom',
            'grade_section_id' => $this->grade_section_id,
            'classroom' => $room ? [
                'grade' => $room->grade?->name,
                'section' => $room->section?->name,
                'shift' => $room->shift,
            ] : null,
            'source' => $this->source,
            'status' => $this->status,
            'executed_by' => $this->executedBy?->only(['id', 'name']),
            'started_at' => $this->started_at->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'duration_ms' => $this->duration_ms,
            'total_enrollments' => $this->total_enrollments,
            'closed_count' => $this->present_count + $this->partial_count + $this->absent_count,
            'present_count' => $this->present_count,
            'partial_count' => $this->partial_count,
            'absent_count' => $this->absent_count,
            'skipped_count' => $this->skipped_count,
            'review_count' => $this->review_count,
            'failed_count' => $this->failed_count,
            'error_code' => $this->when($request->user('api')->can('cierres.ver_errores'), $this->error_code),
        ];
    }
}
