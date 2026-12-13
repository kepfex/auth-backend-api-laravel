<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected string $guard_name = 'api';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'person_id',
        'is_active',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_version',
        'roles',
        'permissions',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Obtener el identificador que se almacenará en la reclamación de sujeto del JWT.
     *
     * @return mixed
     */    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims(): array
    {
        return ['session_version' => (int) $this->session_version];
    }

    // La cuenta puede existir sin identidad institucional vinculada.
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    // Relaciones

    /* User - Marcas de asistencia registradas */
    public function recordedAttendanceMarks(): HasMany
    {
        return $this->hasMany(
            AttendanceMark::class,
            'recorded_by_user_id'
        );
    }

    // Relaciones con justificaciones de asistencia
    public function submittedAttendanceJustifications(): HasMany
    {
        return $this->hasMany(
            AttendanceJustification::class,
            'submitted_by_user_id'
        );
    }

    // Relaciones con justificaciones de asistencia revisadas
    public function reviewedAttendanceJustifications(): HasMany
    {
        return $this->hasMany(
            AttendanceJustification::class,
            'reviewed_by_user_id'
        );
    }
}
