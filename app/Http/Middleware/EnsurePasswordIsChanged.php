<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mientras una cuenta tenga la contraseña temporal, la API solo permite cambiarla o cerrar sesión.
 * Se aplica en el servidor para que no baste con "saltarse" la pantalla del frontend.
 */
class EnsurePasswordIsChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->must_change_password) {
            return response()->json([
                'message' => 'Debes cambiar tu contraseña antes de continuar.',
                'code'    => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}