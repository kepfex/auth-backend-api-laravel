<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\IndexInstitutionalUserRequest;
use App\Http\Requests\User\StoreInstitutionalUserRequest;
use App\Http\Resources\InstitutionalUserResource;
use App\Models\User;
use App\Services\User\InstitutionalUserAccess;
use App\Services\User\InstitutionalUserRegistrationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class InstitutionalUserController extends Controller
{
    private const RELATIONS = ['person.employee', 'person.student', 'person.guardian', 'roles'];

    public function index(IndexInstitutionalUserRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = User::with(self::RELATIONS);
        $term = trim($filters['search'] ?? '');
        if ($term !== '') {
            $pattern = '%'.$term.'%';
            $query->where(function (Builder $users) use ($pattern) {
                $users->whereLike('email', $pattern)->orWhereLike('name', $pattern)
                    ->orWhereHas('person', function (Builder $people) use ($pattern) {
                        $people->whereLike('document_number', $pattern)
                            ->orWhereLike('first_names', $pattern)
                            ->orWhereLike('paternal_surname', $pattern)
                            ->orWhereLike('maternal_surname', $pattern)
                            ->orWhereHas('employee', fn ($q) => $q->whereLike('employee_code', $pattern))
                            ->orWhereHas('student', fn ($q) => $q->whereLike('student_code', $pattern))
                            ->orWhereHas('guardian', fn ($q) => $q->whereLike('guardian_code', $pattern));
                    });
            });
        }
        if (isset($filters['is_active'])) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if (isset($filters['role'])) {
            $query->whereHas('roles', fn ($q) => $q->where('guard_name', 'api')->where('name', $filters['role']));
        }
        if (isset($filters['profile_type'])) {
            $profile = $filters['profile_type'];
            $query->whereHas('person', fn ($person) => $person->where('is_active', true)
                ->whereHas($profile, fn ($q) => $q->when($profile !== 'student', fn ($q) => $q->where('is_active', true))));
        }

        return InstitutionalUserResource::collection(
            $query->orderByDesc('id')->paginate($filters['per_page'] ?? 15)->withQueryString()
        );
    }

    public function show(User $user): InstitutionalUserResource
    {
        return new InstitutionalUserResource($user->load(self::RELATIONS));
    }

    public function store(
        StoreInstitutionalUserRequest $request,
        InstitutionalUserRegistrationService $registration
    ): JsonResponse {
        $data = $request->validated();
        $user = $registration->create($data['person_id'], $data['profile_type'], $data['password']);

        return $this->show($user)->response()->setStatusCode(201);
    }

    public function status(Request $request, User $user, InstitutionalUserAccess $access): InstitutionalUserResource
    {
        $request->validate(['is_active' => ['required', 'boolean']]);

        return $this->show($access->setStatus($user, $request->boolean('is_active')));
    }

    public function password(Request $request, User $user, InstitutionalUserAccess $access): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed', Password::min(10)->letters()->numbers()],
        ]);
        $access->resetPassword($user, $data['password']);

        return response()->json(['message' => 'Contraseña actualizada y sesiones revocadas.']);
    }

    public function roles(): JsonResponse
    {
        $roles = Role::where('guard_name', 'api')->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => $roles]);
    }

    public function updateRoles(Request $request, User $user, InstitutionalUserAccess $access): InstitutionalUserResource
    {
        $data = $request->validate([
            'roles' => ['present', 'array', 'list'],
            'roles.*' => ['required', 'string', 'distinct:strict', 'max:255'],
        ]);

        return $this->show($access->syncRoles($user, $data['roles']));
    }
}
