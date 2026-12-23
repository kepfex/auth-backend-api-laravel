<?php

namespace App\Services\Push;

use App\Models\AttendanceMark;

final class AttendanceNoticeDetails
{
    // El aula corresponde a la matrícula de la marcación, no al año activo actual.
    public const RELATIONS = [
        'attendanceDay.enrollment.student.person',
        'attendanceDay.enrollment.gradeSection.grade',
        'attendanceDay.enrollment.gradeSection.section',
    ];

    public static function fromMark(AttendanceMark $mark): array
    {
        $mark->loadMissing(self::RELATIONS);
        $enrollment = $mark->attendanceDay->enrollment;
        $student = $enrollment->student;
        $person = $student->person;
        $room = $enrollment->gradeSection;
        $name = implode(' ', array_filter(array_map(
            fn($part) => trim((string) $part),
            [$person?->first_names, $person?->paternal_surname, $person?->maternal_surname]
        ), fn($part) => $part !== ''));

        return [
            'student_name' => $name !== '' ? $name : $student->student_code,
            'grade' => $room?->grade?->name,
            'section' => $room?->section?->name,
            'status' => $mark->status->value,
            'status_label' => $mark->status->label(),
        ];
    }

    public static function body(AttendanceMark $mark): string
    {
        $details = self::fromMark($mark);

        $classroom = implode('  ', array_filter([
            $details['grade'],
            $details['section'],
        ]));

        $student = $details['student_name']
            . ($classroom !== '' ? ' - ' . $classroom : '');

        return sprintf(
            '%s de %s. Registrada el %s a las %s. Estado: %s.',
            $mark->event_type->label(),
            $student,
            $mark->recorded_at->format('d/m/Y'),
            $mark->recorded_at->format('H:i'),
            $details['status_label']
        );
    }
}
