<?php

namespace App\Console\Commands;

use App\Models\Guardian;
use App\Services\Push\FcmConfigurationException;
use App\Services\Push\GuardianPushSender;
use Illuminate\Console\Command;

class TestGuardianPush extends Command
{
    protected $signature = 'push:test-guardian {codigo : Código institucional del apoderado}';

    protected $description = 'Envía un aviso ficticio a las instalaciones vigentes del apoderado';

    public function handle(GuardianPushSender $sender): int
    {
        $guardian = Guardian::where('guardian_code', trim($this->argument('codigo')))->first();
        if (! $guardian) {
            $this->error('Código de apoderado desconocido.');

            return self::FAILURE;
        }

        try {
            $result = $sender->sendTest($guardian);
        } catch (FcmConfigurationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line("Apoderado {$guardian->guardian_code} | Elegibles: {$result['eligible']} | Aceptados por FCM: {$result['accepted']} | Omitidos: {$result['skipped']} | Fallidos: {$result['failed']}");
        foreach (array_unique($result['errors']) as $error) {
            $this->warn($error);
        }

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
