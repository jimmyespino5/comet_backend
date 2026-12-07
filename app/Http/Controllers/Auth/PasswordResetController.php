<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

/**
 * "Olvidé mi contraseña": envía por correo un enlace de un solo uso (vence según config/auth.php)
 * que lleva a la pantalla del frontend donde se crea la contraseña nueva.
 */
class PasswordResetController extends Controller
{
    /**
     * Pide el enlace. La respuesta es siempre la misma exista o no el correo,
     * para que nadie pueda averiguar qué correos están registrados.
     */
    public function sendLink(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => 'required|email|max:255']);

        $generic = response()->json([
            'message' => 'Si el correo está registrado, te enviamos un enlace para crear una contraseña nueva. Revisa también la carpeta de spam.',
        ]);

        try {
            Password::sendResetLink(['email' => $validated['email']], function (User $user, string $token) {
                // Cuentas desactivadas o con correos que no existen (los creados automáticamente) no reciben nada
                if ($user->is_active === false || str_ends_with(strtolower($user->email), '.local')) {
                    return null;
                }

                $base = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
                $url = $base . '/reset-password?token=' . urlencode($token) . '&email=' . urlencode($user->email);

                Mail::to($user->email)->send(new ResetPasswordMail(
                    trim($user->name . ' ' . $user->last_name),
                    $url,
                    (int) config('auth.passwords.users.expire', 60)
                ));

                return null;
            });
        } catch (\Throwable $e) {
            // Si el correo no está bien configurado, el error queda en los logs; la persona ve la respuesta neutra
            report($e);
        }

        return $generic;
    }

    /** Crea la contraseña nueva con el enlace recibido por correo. */
    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token'    => 'required|string',
            'email'    => 'required|email',
            'password' => ['required', 'string', 'min:8', 'confirmed', 'not_in:12345678,123456789,password,password123'],
        ], [
            'password.confirmed' => 'Las contraseñas no coinciden.',
            'password.min'       => 'La contraseña debe tener al menos 8 caracteres.',
            'password.not_in'    => 'Esa contraseña es demasiado común. Elige otra.',
        ]);

        $status = Password::reset(
            [
                'email'                 => $validated['email'],
                'password'              => $validated['password'],
                'password_confirmation' => $request->input('password_confirmation'),
                'token'                 => $validated['token'],
            ],
            function (User $user, string $password) {
                if ($user->is_active === false) {
                    return;
                }

                $user->forceFill([
                    'password'             => Hash::make($password),
                    'must_change_password' => false,
                ])->save();

                // Por seguridad se cierran todas las sesiones abiertas de la cuenta
                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'El enlace no es válido o ya venció. Solicita uno nuevo.',
            ], 422);
        }

        return response()->json(['message' => 'Contraseña actualizada. Ya puedes iniciar sesión.']);
    }
}