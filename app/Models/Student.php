<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Student extends Model
{
    protected $fillable = ['person_id', 'student_code', 'status'];

    protected $hidden = ['photo_path', 'photo_thumbnail_path', 'photo_updated_at'];

    protected $casts = ['photo_updated_at' => 'datetime'];

    public function photoInfo(): array
    {
        return [
            'has_photo' => (bool) $this->photo_path,
            'photo_version' => $this->photo_path ? hash('sha256', $this->photo_path) : null,
            'photo_updated_at' => $this->photo_updated_at?->toISOString(),
        ];
    }

    // Relación con la tabla persons
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    // Relación con la tabla intermedia student_guardians
    public function studentGuardians(): HasMany
    {
        return $this->hasMany(StudentGuardian::class);
    }

    // Relación con apoderados a través de la tabla intermedia student_guardians
    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(
            Guardian::class,
            'student_guardians'
        )
            ->withPivot([
                'relationship',
                'is_primary',
                'receives_notifications',
            ])
            ->withTimestamps();
    }

    // estudiante puede tener muchas matriculas, pero solo una por año académico
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * Código QR único asociado al estudiante.
     */
    public function qrCard(): HasOne
    {
        return $this->hasOne(QrCard::class);
    }
}
