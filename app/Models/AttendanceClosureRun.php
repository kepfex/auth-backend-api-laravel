<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class AttendanceClosureRun extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'attendance_date' => 'immutable_date',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(AttendanceClosureItem::class, 'run_id');
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by_user_id');
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(GradeSection::class, 'grade_section_id');
    }
}
