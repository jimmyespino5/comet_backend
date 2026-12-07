<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    /**
     * Registro público: SIEMPRE crea un delegado. El rol nunca se toma del request,
     * así nadie puede registrarse como admin.
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name'      => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'dni'       => 'required|integer|unique:users,dni',
            'phone'     => 'nullable|string|max:30',
            'email'     => 'required|string|email|max:255|unique:users,email',
            'password'  => 'required|string|min:8|confirmed',
        ]);

        $role = Role::findOrCreate('delegate', 'web'); // guard fijo: ver UserController::GUARD

        $user = User::create([
            'name'      => $validated['name'],
            'last_name' => $validated['last_name'],
            'dni'       => $validated['dni'],
            'phone'     => $validated['phone'] ?? null,
            'email'     => $validated['email'],
            'password'  => Hash::make($validated['password']),
            'role_id'   => $role->id,
            'is_active' => true,
        ]);

        $user->assignRole($role);
        $user->load('roles');

        $token = $user->createToken('auth_token')->plainTextToken;

        // Misma forma que /login: el frontend inicia sesión directamente
        return response()->json([
            'message'      => 'Cuenta creada. ¡Bienvenido, ' . $user->name . '!',
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => $user,
        ], 201);
    }

    public function login(Request $request)
    {
        if (!Auth::attempt($request->only('email', 'password'))) {
            return response()->json(['message' => 'Credenciales inválidas'], 401);
        }

        $user = User::where('email', $request->email)->firstOrFail();

        // Una cuenta desactivada por el admin no puede entrar
        if ($user->is_active === false) {
            return response()->json(['message' => 'Tu cuenta está desactivada. Contacta al organizador.'], 403);
        }
        
        // Cargamos los roles para que React sepa qué permisos tiene el usuario
        $user->load('roles'); 

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Hola ' . $user->name,
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    /**
     * Cambiar la contraseña propia. También es la salida de la contraseña temporal obligatoria.
     * Al cambiarla se cierran las demás sesiones abiertas de la cuenta.
     */
    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password'         => ['required', 'string', 'min:8', 'confirmed', 'different:current_password', 'not_in:12345678,123456789,password,password123'],
        ], [
            'current_password.current_password' => 'La contraseña actual no es correcta.',
            'password.confirmed'                => 'Las contraseñas no coinciden.',
            'password.min'                      => 'La contraseña debe tener al menos 8 caracteres.',
            'password.different'                => 'La contraseña nueva debe ser distinta de la actual.',
            'password.not_in'                   => 'Esa contraseña es demasiado común. Elige otra.',
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        $user->update([
            'password'             => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        // Se conserva solo la sesión actual
        $current = $user->currentAccessToken();
        $user->tokens()
            ->when($current && isset($current->id), fn ($query) => $query->where('id', '!=', $current->id))
            ->delete();

        return response()->json([
            'message' => 'Contraseña actualizada correctamente.',
            'user'    => $user->load('roles'),
        ]);
    }

    public function logout(Request $request)
    {
        //auth()->user()->tokens()->delete();
        // Revocar el token que se está usando actualmente
        //Auth::user()->currentAccessToken()->delete();

        /** @var \App\Models\User $user */
        $user = $request->user();

        // 2. Verificamos que el usuario exista y tenga un token actual
        if ($user && $user->currentAccessToken()) {
            /** @var \Laravel\Sanctum\PersonalAccessToken $token */
            $token = $user->currentAccessToken();
            $token->delete();
        }

        return response()->json(['message' => 'Sesión cerrada correctamente']);
    }
}