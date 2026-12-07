<?php

namespace App\Policies;

use App\Models\Player;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class PlayerPolicy
{
    /** El admin puede hacer todo sobre cualquier jugador. */
    public function before(User $user, string $ability): ?bool
    {
        return $user->hasRole('admin') ? true : null;
    }

    public function view(User $user, Player $player): Response
    {
        return $this->isOnOwnTeam($user, $player);
    }

    /**
     * Un delegado solo toca jugadores que están en la plantilla de alguno de sus equipos.
     * Qué datos puede cambiar lo decide PlayerController (solo completar los que faltan).
     */
    public function update(User $user, Player $player): Response
    {
        return $this->isOnOwnTeam($user, $player);
    }

    // viewAny, create, delete: sin método = solo el admin

    private function isOnOwnTeam(User $user, Player $player): Response
    {
        $belongs = $player->rosters()
            ->whereHas('registration.team', fn ($q) => $q->where('delegate_id', $user->id))
            ->exists();

        return $belongs
            ? Response::allow()
            : Response::deny('Este jugador no pertenece a ninguno de tus equipos.');
    }
}
