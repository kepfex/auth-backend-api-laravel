<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AttendanceClosureItem extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['recorded_at' => 'immutable_datetime', 'requires_review' => 'boolean'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AttendanceClosureRun::class, 'run_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }
}
