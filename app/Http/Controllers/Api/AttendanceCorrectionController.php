<?php

namespace App\Http\Controllers\Api;

use App\Models\AttendanceClosureRun;
use App\Services\Attendance\AttendanceCorrectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AttendanceCorrectionController
{
    public function __invoke(Request $request, AttendanceClosureRun $run, int $item, AttendanceCorrectionService $service): JsonResponse
    {
        $input = null;
        if ($request->isMethod('post')) {
            $rules = [
                'event_id' => 'required|integer|min:1',
                'time' => 'required|date_format:H:i',
                'reason' => 'required|string|min:10|max:500',
                'version' => 'required|integer|min:0',
                'confirm' => 'required|accepted',
            ];
            if (array_diff_key($request->all(), $rules)) {
                throw ValidationException::withMessages(['event_id' => 'La solicitud contiene campos no permitidos.']);
            }
            $input = $request->validate($rules);
        }
        $entry = $run->items()->whereIn('outcome', ['present', 'partial', 'absent'])->findOrFail($item);

        return response()->json(['data' => $service->handle($entry, $request->user('api'), $input)])
            ->header('Cache-Control', 'private, no-store');
    }
}
