<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

/**
 * Prepara una base de datos nueva (por ejemplo, la del servidor): crea los roles del sistema
 * y el primer administrador. Se puede ejecutar más de una vez: los roles existentes no se duplican.
 *
 *   php artisan app:create-admin
 */
class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {--name=} {--last_name=} {--email=} {--dni=}';

    protected $description = 'Crea los roles del sistema y el primer administrador';

    public function handle(): int
    {
        // Guard "web": el mismo que usa el modelo User (ver UserController::GUARD)
        foreach (['admin', 'delegate', 'table_staff'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        $this->info('Roles listos: admin, delegate y table_staff.');

        $name = $this->option('name') ?: $this->ask('Nombre');
        $lastName = $this->option('last_name') ?: $this->ask('Apellido');
        $email = $this->option('email') ?: $this->ask('Correo electrónico');
        $dni = $this->option('dni') ?: $this->ask('Cédula (solo números)');
        $password = $this->secret('Contraseña (mínimo 8 caracteres)');
        $confirmation = $this->secret('Repite la contraseña');

        $validator = Validator::make(
            compact('name', 'lastName', 'email', 'dni', 'password') + ['password_confirmation' => $confirmation],
            [
                'name'     => 'required|string|max:255',
                'lastName' => 'required|string|max:255',
                'email'    => 'required|email|max:255|unique:users,email',
                'dni'      => 'required|integer|unique:users,dni',
                'password' => 'required|string|min:8|confirmed',
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $role = Role::findOrCreate('admin', 'web');

        $user = User::create([
            'name'                 => $name,
            'last_name'            => $lastName,
            'email'                => $email,
            'dni'                  => $dni,
            'password'             => Hash::make($password),
            'role_id'              => $role->id,
            'is_active'            => true,
            // La contraseña la acaba de elegir la propia persona: no hace falta pedir otra
            'must_change_password' => false,
        ]);
        $user->assignRole($role);

        $this->info("Administrador creado: {$user->email}");

        return self::SUCCESS;
    }
}