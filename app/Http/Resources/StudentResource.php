<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if ($request->is('api/attendance-days*', 'api/attendance-marks/manual') && !$request->user('api')->can('estudiantes.ver')) {
            return [
                'id' => $this->id,
                'student_code' => $this->student_code,
                'person' => $this->person?->only(['first_names', 'paternal_surname', 'maternal_surname']),
            ];
        }

        return [
            'id' => $this->id,
            $this->mergeWhen($request->is('api/students', 'api/students/*'), fn () => $this->resource->photoInfo()),
            $this->mergeWhen($request->routeIs('enrollments.index'), fn () => ['has_photo' => (bool) $this->photo_path]),
            'person_id' => $this->person_id,
            'student_code' => $this->student_code,
            'status' => $this->status,
            'person' => new PersonResource($this->whenLoaded('person')),
            'qr_status' => $this->whenLoaded(
                'qrCard',
                fn() => $this->qrCard === null
                    ? 'missing'
                    : ($this->qrCard->is_active ? 'active' : 'inactive')
            ),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
