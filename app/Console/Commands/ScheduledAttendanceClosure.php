<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendanceClosureScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class ScheduledAttendanceClosure extends Command
{
    protected $signature = 'attendance:scheduled';

    protected $description = 'Comprueba cierres pendientes según el modo configurado y la fecha inicial';

    public function handle(AttendanceClosureScheduler $scheduler): int
    {
        $mode = config('attendance.scheduler_mode');
        if ($mode === 'disabled') {
            $this->info('Cierre automático desactivado.');

            return self::SUCCESS;
        }
        $start = (string) config('attendance.scheduler_start');
        $days = filter_var(config('attendance.catch_up_days'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 7]]);
        if (! in_array($mode, ['preview', 'live'], true) || $days === false
            || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $start, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->error('Revisa el modo, la fecha inicial AAAA-MM-DD y la recuperación de 0 a 7 días.');

            return self::INVALID;
        }
        $today = CarbonImmutable::today(config('app.timezone'));
        $first = CarbonImmutable::parse($start, config('app.timezone'))->max($today->subDays($days));
        if ($first->gt($today)) {
            $this->info('Todavía no se alcanza la fecha inicial.');

            return self::SUCCESS;
        }
        if (! app()->runningUnitTests() && in_array(config('cache.default'), ['array', 'null'], true)) {
            $this->error('El cierre programado requiere un almacén de bloqueos persistente.');

            return self::INVALID;
        }
        $lock = Cache::lock('attendance:scheduled:lock', 1800);
        if (! $lock->get()) {
            $this->info('Ya existe una ejecución en curso.');

            return self::SUCCESS;
        }
        try {
            return $scheduler->run($first, $today, $mode === 'preview', fn ($text) => $this->line($text))
                ? self::SUCCESS : self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
