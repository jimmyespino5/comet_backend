<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Models\Team;
use App\Models\TournamentRegistration;
use App\Models\TournamentRoster;
use App\Services\RosterRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Cambios sobre un jugador DENTRO de la plantilla de un equipo en un torneo:
 *  - su dorsal;
 *  - darlo de baja (deja de contar en la plantilla; su historial se conserva) o reactivarlo.
 * Admin: cualquier equipo. Delegado: solo los suyos.
 */
class RosterController extends Controller
{
    public function update(Request $request, Team $team, Player $player): JsonResponse
    {
        Gate::authorize('update', $team);

        $validated = $request->validate([
            'tournament_id' => 'required|exists:tournaments,id',
            'jersey_number' => 'sometimes|nullable|integer|min:1|max:99',
            'is_active'     => 'sometimes|boolean',
        ]);

        $registration = TournamentRegistration::where('team_id', $team->id)
            ->where('tournament_id', $validated['tournament_id'])
            ->first();

        if (!$registration) {
            return response()->json(['message' => 'El equipo no está inscrito en ese torneo.'], 422);
        }

        $roster = TournamentRoster::where('tournament_registration_id', $registration->id)
            ->where('player_id', $player->id)
            ->first();

        if (!$roster) {
            return response()->json(['message' => 'Ese jugador no está en la plantilla de este equipo en este torneo.'], 404);
        }

        $isAdmin = $request->user()->hasRole('admin');
        $notes = [];

        // ---- Dorsal ----
        if (array_key_exists('jersey_number', $validated)) {
            $newNumber = $validated['jersey_number'];

            if ($newNumber !== $roster->jersey_number) {
                // Igual que el resto de los datos: el delegado completa lo vacío; cambiar uno ya asignado es del admin
                if (!$isAdmin && $roster->jersey_number !== null) {
                    return response()->json([
                        'message' => 'El dorsal ya está asignado y solo un administrador puede cambiarlo.',
                    ], 403);
                }

                if ($newNumber !== null) {
                    $taken = RosterRules::jerseyTakenBy($registration, $newNumber, (int) $player->id);
                    if ($taken) {
                        return response()->json(['message' => RosterRules::jerseyMessage($newNumber, $taken)], 422);
                    }
                }

                $roster->jersey_number = $newNumber;
            }
        }

        // ---- Baja o reactivación ----
        if (array_key_exists('is_active', $validated)) {
            $active = (bool) $validated['is_active'];

            if ($active && !$roster->is_active) {
                $conflict = RosterRules::activeElsewhere($player, $registration);
                if ($conflict) {
                    return response()->json(['message' => RosterRules::conflictMessage($player, $conflict)], 422);
                }

                // Si mientras estuvo de baja otro jugador tomó su dorsal, vuelve sin dorsal
                if ($roster->jersey_number !== null && RosterRules::jerseyTakenBy($registration, (int) $roster->jersey_number, (int) $player->id)) {
                    $roster->jersey_number = null;
                    $notes[] = 'Su dorsal anterior ya lo usa otro jugador: asígnale uno nuevo.';
                }
            }

            $roster->is_active = $active;
        }

        $roster->save();

        $message = array_key_exists('is_active', $validated)
            ? ($roster->is_active ? 'Jugador reactivado en la plantilla.' : 'Jugador dado de baja de la plantilla. Su historial se conserva.')
            : 'Dorsal actualizado.';

        return response()->json([
            'message' => trim($message . ' ' . implode(' ', $notes)),
            'player'  => [
                'id'            => (int) $player->id,
                'jersey_number' => $roster->jersey_number,
                'is_active'     => (bool) $roster->is_active,
            ],
        ]);
    }
}