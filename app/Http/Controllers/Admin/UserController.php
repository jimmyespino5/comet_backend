<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

/**
 * Gestión de usuarios (solo admin: las rutas lo exigen).
 * El rol se indica por nombre: admin, delegate (delegado) o table_staff (mesa técnica).
 * Los usuarios no se eliminan: se desactivan, para conservar su historial (equipos, planillas, pagos).
 */
class UserController extends Controller
{
    private const ROLES = ['admin', 'delegate', 'table_staff'];

    /**
     * Guard de los roles. Debe ser SIEMPRE el mismo que usa el modelo User ("web").
     * En las rutas con auth:sanctum el guard por defecto pasa a ser "sanctum", y sin indicarlo
     * Spatie crearía roles duplicados con ese guard (y luego no se podrían asignar).
     */
    private const GUARD = 'web';

    private const MESSAGES = [
        'email.unique' => 'Ya existe un usuario con ese correo.',
        'dni.unique'   => 'Ya existe un usuario con esa cédula.',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search'   => 'nullable|string|max:100',
            'role'     => ['nullable', Rule::in(self::ROLES)],
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = User::with('roles')->orderBy('name')->orderBy('last_name');

        if (!empty($validated['search'])) {
            $term = $validated['search'];
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('last_name', 'like', "%{$term}%")
                  ->orWhere('email', 'like', "%{$term}%")
                  ->orWhere('dni', 'like', "%{$term}%");
            });
        }

        if (!empty($validated['role'])) {
            $query->whereHas('roles', fn ($q) => $q->where('name', $validated['role']));
        }

        return response()->json($query->paginate($validated['per_page'] ?? 15));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role'      => ['required', Rule::in(self::ROLES)],
            'name'      => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email'     => 'required|string|email|max:255|unique:users',
            'dni'       => 'required|integer|unique:users,dni',
            'phone'     => 'nullable|string|max:255',
            'password'  => 'required|string|min:8',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ], self::MESSAGES);

        $role = Role::findOrCreate($validated['role'], self::GUARD);
        unset($validated['role']);

        // La contraseña la elige el admin: por defecto la persona debe cambiarla en su primer ingreso
        $validated['must_change_password'] = $request->boolean('must_change_password', true);
        $validated['password'] = Hash::make($validated['password']);
        $validated['role_id'] = $role->id;

        $user = User::create($validated);
        $user->assignRole($role);

        return response()->json([
            'message' => 'Usuario creado exitosamente.',
            'user'    => $user->load('roles'),
        ], 201);
    }

    /**
     * Editar un usuario. Todos los campos son opcionales: así también sirve para
     * activar/desactivar o cambiar solo la contraseña.
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'role'      => ['sometimes', Rule::in(self::ROLES)],
            'name'      => 'sometimes|required|string|max:255',
            'last_name' => 'sometimes|required|string|max:255',
            'email'     => 'sometimes|required|string|email|max:255|unique:users,email,' . $user->id,
            'dni'       => 'sometimes|required|integer|unique:users,dni,' . $user->id,
            'phone'     => 'sometimes|nullable|string|max:255',
            'is_active' => 'sometimes|boolean',
            'password'  => 'sometimes|nullable|string|min:8',
            'must_change_password' => 'sometimes|boolean',
        ], self::MESSAGES);

        $isSelf = (int) $user->id === (int) $request->user()->id;
        $isAdmin = $user->hasRole('admin');
        $adminCount = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->count();

        $losesAdmin = isset($validated['role']) && $validated['role'] !== 'admin' && $isAdmin;
        $deactivates = array_key_exists('is_active', $validated) && !$validated['is_active'];

        // Protecciones: nadie se quita el acceso a sí mismo y siempre queda al menos un administrador
        if ($isSelf && ($losesAdmin || $deactivates)) {
            return response()->json(['message' => 'No puedes quitarte el rol de administrador ni desactivar tu propia cuenta.'], 422);
        }
        if ($isAdmin && $adminCount <= 1 && ($losesAdmin || $deactivates)) {
            return response()->json(['message' => 'Debe quedar al menos un administrador activo.'], 422);
        }

        $revokeSessions = $deactivates;

        if (isset($validated['role'])) {
            $role = Role::findOrCreate($validated['role'], self::GUARD);
            $validated['role_id'] = $role->id;
            $user->syncRoles($role);
            unset($validated['role']);
        }

        // Para exigir el cambio a otra persona; con la propia cuenta no tiene sentido
        if ($isSelf) {
            unset($validated['must_change_password']);
        }

        if (!empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
            if (!$isSelf) {
                // Una contraseña asignada por el admin es temporal, salvo que indique lo contrario
                $validated['must_change_password'] = $request->boolean('must_change_password', true);
            }
            // Al cambiar la contraseña de otra persona se cierran sus sesiones abiertas
            $revokeSessions = $revokeSessions || !$isSelf;
        } else {
            unset($validated['password']);
        }

        $user->update($validated);

        if ($revokeSessions && !$isSelf) {
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => 'Usuario actualizado correctamente.',
            'user'    => $user->load('roles'),
        ]);
    }
}