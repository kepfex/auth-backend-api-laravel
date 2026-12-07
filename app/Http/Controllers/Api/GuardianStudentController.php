<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\GuardianStudentResource;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
