<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AvailableProfilesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\JWTGuard;

class GuardianSessionController extends Controller
{
    public function __construct(private AvailableProfilesService $profiles) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'installation_key' => ['sometimes', 'required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $user = User::where('email', $data['email'])->first();
        if (!$user?->is_active || !Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Credenciales inválidas.'], 401);
        }

        $person = $user->person;
        $guardian = $person?->guardian;
        abort_unless($person?->is_active && $guardian?->is_active, 403);

        $installation = isset($data['installation_key']) ? hash('sha256', $data['installation_key']) : null;

        return DB::transaction(function () use ($user, $guardian, $installation) {
            // Un reset concurrente invalida la comprobación de contraseña anterior.
            $current = User::lockForUpdate()->findOrFail($user->id);
            abort_unless($current->is_active && $current->password === $user->password
                && $current->session_version === $user->session_version, 401);

            if ($installation !== null) {
                DB::table('guardian_sessions')->where('installation_hash', $installation)->delete();
            }
            $id = (string) Str::uuid();
            $now = now();
            $absolute = $installation === null ? null : $now->copy()->addDays(
                max(1, min(365, (int) config('guardian.sessions.max_days', 365)))
            );
            DB::table('guardian_sessions')->insert([
                'id' => $id,
                'user_id' => $user->id,
                'guardian_id' => $guardian->id,
                'generation' => 1,
                'installation_hash' => $installation,
                'expires_at' => $absolute === null
                    ? $now->copy()->addMinutes(max(1, (int) config('jwt.refresh_ttl', 20160)))
                    : $this->mobileExpiry($now, $absolute),
                'absolute_expires_at' => $absolute,
            ]);

            return $this->issue($user, $id, 1);
        }, 3);
    }

    public function refresh(Request $request): JsonResponse
    {
        $digest = $this->digest($request);

        return DB::transaction(function () use ($digest) {
            $old = DB::table('guardian_refresh_tokens')->where('digest', $digest)->first();
            abort_unless($old, 401);
            $query = DB::table('guardian_sessions')->where('id', $old->session_id);
            $session = $query->lockForUpdate()->first();
            abort_unless($session, 401);

            $now = now();
            $absolute = $session->absolute_expires_at === null
                ? null : Carbon::parse($session->absolute_expires_at);
            // Devolver la respuesta dentro de la transacción conserva la revocación.
            if ($old->generation !== $session->generation || $now->gte($session->expires_at)
                || ($absolute !== null && $now->gte($absolute))) {
                $query->delete();
                return response()->json(['message' => 'Sesión inválida.'], 401);
            }

            $user = User::find($session->user_id);
            $person = $user?->person;
            $guardian = $person?->guardian;
            if (!$user?->is_active || !$person?->is_active || !$guardian?->is_active
                || $guardian->id != $session->guardian_id) {
                $query->delete();
                return response()->json(['message' => 'Perfil inactivo.'], 403);
            }

            $changes = ['generation' => $session->generation + 1];
            if ($absolute !== null) {
                $changes['expires_at'] = $this->mobileExpiry($now, $absolute);
            }
            $query->update($changes);
            return $this->issue($user, $session->id, $session->generation + 1);
        }, 3);
    }

    private function mobileExpiry(Carbon $now, Carbon $absolute): Carbon
    {
        $days = max(1, min(365, (int) config('guardian.sessions.idle_days', 90)));
        $candidate = $now->copy()->addDays($days);

        return $candidate->lt($absolute) ? $candidate : $absolute;
    }

    public function logout(Request $request): JsonResponse
    {
        $id = DB::table('guardian_refresh_tokens')->where('digest', $this->digest($request))
            ->value('session_id');
        if ($id) {
            DB::table('guardian_sessions')->where('id', $id)->delete();
        }

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    private function digest(Request $request): string
    {
        $secret = $request->bearerToken();
        abort_unless(is_string($secret) && preg_match('/^[a-f0-9]{64}$/D', $secret), 401);
        return hash('sha256', $secret);
    }

    private function issue(User $user, string $id, int $generation): JsonResponse
    {
        $secret = bin2hex(random_bytes(32));
        DB::table('guardian_refresh_tokens')->insert([
            'session_id' => $id,
            'generation' => $generation,
            'digest' => hash('sha256', $secret),
        ]);

        /** @var JWTGuard $guard */
        $guard = Auth::guard('api');
        $token = $guard->claims(['guardian_sid' => $id, 'generation' => $generation])->login($user);

        return response()->json([
            'email' => $user->email,
            'available_profiles' => $this->profiles->forUser($user),
            'guardian_profile' => $this->profiles->guardianContact($user),
            'token' => $token,
            'refresh_token' => $secret,
            'expires_in' => $guard->factory()->getTTL() * 60,
        ])->header('Cache-Control', 'no-store');
    }
}
