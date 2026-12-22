<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\JWTGuard;

class GuardianPushDeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fcm_token' => ['required', 'string', 'max:4096', 'regex:/^\S+$/D'],
            'guardian_id' => ['prohibited'],
            'session_id' => ['prohibited'],
        ]);
        try {
            DB::transaction(function () use ($data) {
                $session = $this->lockSession();
                $token = $data['fcm_token'];
                $digest = hash('sha256', $token);
                $existing = DB::table('guardian_push_devices')->where('session_id', $session)->first();
                if ($existing && hash_equals($existing->token_hash, $digest)) {
                    // Última confirmación del token por la app, no de entrega de avisos.
                    DB::table('guardian_push_devices')->where('session_id', $session)
                        ->update(['updated_at' => now()]);
                    return;
                }
                DB::table('guardian_push_devices')->updateOrInsert(['session_id' => $session], [
                    'token_hash' => $digest,
                    'fcm_token' => Crypt::encryptString($token),
                    'updated_at' => now(),
                    'created_at' => $existing?->created_at ?? now(),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'El token ya está asociado a otra instalación.');
        }
        return response()->json(['registered' => true]);
    }

    public function destroy(): JsonResponse
    {
        DB::transaction(function () {
            DB::table('guardian_push_devices')->where('session_id', $this->lockSession())->delete();
        }, 3);
        return response()->json(['registered' => false]);
    }

    private function lockSession(): string
    {
        /** @var JWTGuard $guard */
        $guard = Auth::guard('api');
        $payload = $guard->payload();
        $id = $payload->get('guardian_sid');
        abort_unless($id, 403);
        $session = DB::table('guardian_sessions')->where('id', $id)
            ->where('user_id', $guard->id())->where('generation', $payload->get('generation'))
            ->where('expires_at', '>', now())
            ->where(fn ($q) => $q->whereNull('absolute_expires_at')->orWhere('absolute_expires_at', '>', now()))
            ->lockForUpdate()->first();
        abort_unless($session, 401);
        abort_unless($session->installation_hash, 412, 'Vuelve a iniciar sesión para vincular el celular.');
        return $id;
    }
}
