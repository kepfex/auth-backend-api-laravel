<?php

namespace App\Services\Push;

use App\Models\AttendanceMark;
use App\Models\Guardian;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class GuardianPushSender
{
    public function __construct(private FcmCredentials $credentials) {}

    private function devices(): Builder
    {
        return DB::table('guardian_push_devices as d')
            ->join('guardian_sessions as s', 's.id', '=', 'd.session_id')
            ->join('guardians as g', 'g.id', '=', 's.guardian_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->join('persons as p', 'p.id', '=', 'g.person_id')
            ->whereColumn('u.person_id', 'g.person_id')
            ->where('s.expires_at', '>', now())
            ->where(fn ($q) => $q->whereNull('s.absolute_expires_at')->orWhere('s.absolute_expires_at', '>', now()))
            ->where('u.is_active', true)->where('g.is_active', true)->where('p.is_active', true)
            ->whereNull('g.deleted_at')->whereNull('p.deleted_at');
    }

    /** @return array{eligible:int,accepted:int,skipped:int,failed:int,errors:list<string>} */
    public function sendTest(Guardian $guardian): array
    {
        return $this->send($this->devices()->where('g.id', $guardian->id), 'Aviso de prueba enviado desde el colegio.');
    }

    public function attendanceDevices(int $studentId): Builder
    {
        return $this->devices()
            ->join('student_guardians as sg', 'sg.guardian_id', '=', 'g.id')
            ->where('sg.student_id', $studentId)
            ->where('sg.receives_notifications', true);
    }

    public function sendAttendance(AttendanceMark $mark, string $sessionId, int $guardianId): array
    {
        $student = $mark->attendanceDay->enrollment->student;
        $devices = $this->attendanceDevices($student->id)
            ->where('s.id', $sessionId)->where('g.id', $guardianId);
        $body = sprintf('%s de %s registrada el %s.',
            $mark->event_type->label(), $student->student_code, $mark->recorded_at->format('d/m/Y H:i'));

        return $this->send($devices, $body);
    }

    private function send(Builder $devices, string $body): array
    {
        $sessions = $devices->pluck('d.session_id');
        $result = ['eligible' => $sessions->count(), 'accepted' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];
        if ($sessions->isEmpty()) {
            return $result;
        }
        $auth = $this->credentials->authorize();
        $url = "https://fcm.googleapis.com/v1/projects/{$auth['project']}/messages:send";

        foreach ($sessions as $id) {
            $device = (clone $devices)->where('d.session_id', $id)
                ->first(['d.fcm_token', 'd.token_hash']);
            if (! $device) {
                $result['skipped']++;

                continue;
            }
            try {
                $response = Http::withToken($auth['access'])->acceptJson()
                    ->withoutRedirecting()->connectTimeout(5)->timeout(15)
                    ->post($url, ['message' => [
                        'token' => Crypt::decryptString($device->fcm_token),
                        'notification' => ['title' => 'Aula Familias', 'body' => $body],
                        'android' => ['ttl' => '60s'],
                    ]]);
                if ($response->successful() && is_string($response->json('name')) && $response->json('name') !== '') {
                    $result['accepted']++;

                    continue;
                }
                $error = 'FCM HTTP '.$response->status();
                foreach ((array) $response->json('error.details') as $detail) {
                    if (($detail['@type'] ?? '') === 'type.googleapis.com/google.firebase.fcm.v1.FcmError'
                        && ($detail['errorCode'] ?? '') === 'UNREGISTERED' && $response->status() === 404) {
                        DB::table('guardian_push_devices')->where('session_id', $id)
                            ->where('token_hash', $device->token_hash)->delete();
                        $error = 'UNREGISTERED: token dado de baja por FCM.';
                        break;
                    }
                }
            } catch (ConnectionException) {
                $error = 'Fallo de conexión. La aceptación por FCM quedó sin confirmar.';
            } catch (DecryptException) {
                $error = 'No se pudo descifrar el token. Revisa la APP_KEY del servidor.';
            }
            $result['failed']++;
            $result['errors'][] = $error;
        }

        return $result;
    }
}
