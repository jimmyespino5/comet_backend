<?php

namespace App\Policies;

use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class TeamPolicy
{
    /** El admin puede hacer todo sobre cualquier equipo. */
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasRole('admin') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        // Cada controlador filtra el listado según el rol
        return true;
    }

    public function view(User $user, Team $team): Response
    {
        return $this->owns($user, $team);
    }

    /** Un delegado puede crear uno o varios equipos. */
    public function create(User $user): Response
    {
        return $user->hasRole('delegate')
            ? Response::allow()
            : Response::deny('Tu cuenta no tiene permisos para crear equipos.');
    }

    /** Editar el equipo, agregarle jugadores o inscribirlo en un torneo. */
    public function update(User $user, Team $team): Response
    {
        return $this->owns($user, $team);
    }

    // delete: sin método = solo el admin (lo concede before())

    private function owns(User $user, Team $team): Response
    {
        return (int) $team->delegate_id === (int) $user->id
            ? Response::allow()
            : Response::deny('Este equipo no te pertenece.');
    }
}
