<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\JWTGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');

        if (!$user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'La cuenta está deshabilitada.'], 403);
        }

        /** @var JWTGuard $guard */
        $guard = Auth::guard('api');
        if ($guard->getToken()) {
            $payload = $guard->payload();
            // Los JWT anteriores a la migración pertenecen a la versión inicial.
            abort_unless((int) $payload->get('session_version') === (int) $user->session_version, 401);
            $id = $payload->get('guardian_sid');
            if ($id !== null) {
                abort_unless($request->is('api/auth/me', 'api/guardian/students', 'api/guardian/students/*', 'api/guardian/push-device'), 403);
                $person = $user->person;
                $guardian = $person?->guardian;
                abort_unless($person?->is_active && $guardian?->is_active, 403);

                $valid = DB::table('guardian_sessions')
                    ->where('id', $id)
                    ->where('user_id', $user->id)
                    ->where('guardian_id', $guardian->id)
                    ->where('generation', $payload->get('generation'))
                    ->where('expires_at', '>', now())
                    ->where(fn ($q) => $q->whereNull('absolute_expires_at')->orWhere('absolute_expires_at', '>', now()))
                    ->exists();
                abort_unless($valid, 401);
                $request->attributes->set('guardian_session', true);
            }
        }

        return $next($request);
    }
}
