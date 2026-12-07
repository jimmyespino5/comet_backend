<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Round;
use App\Models\TournamentRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GameController extends Controller
{
    /** Partidos que ya empezaron o terminaron: su resultado cuenta en la tabla. */
    private const STARTED_STATUSES = ['in_progress', 'completed'];

    /**
     * Programar un partido dentro de una jornada.
     */
    public function store(Request $request, Round $round): JsonResponse
    {
        $data = $this->validateGame($request, $round);

        $game = $round->games()->create($data);

        return response()->json([
            'message' => 'Partido programado.',
            'game'    => $game->load(Game::CALENDAR_RELATIONS),
        ], 201);
    }

    /**
     * Reprogramar un partido (fecha, cancha, equipos o grupo).
     * Si el partido ya empezó o terminó, solo se puede cambiar la fecha y la cancha.
     */
    public function update(Request $request, Game $game): JsonResponse
    {
        $data = $this->validateGame($request, $game->round, $game);

        if (in_array($game->status, self::STARTED_STATUSES, true)) {
            $sameTeams = (int) $data['home_registration_id'] === (int) $game->home_registration_id
                && (int) $data['away_registration_id'] === (int) $game->away_registration_id;

            if (!$sameTeams) {
                return response()->json([
                    'message' => 'Este partido ya empezó: no se pueden cambiar los equipos. Pon el partido como "programado" si fue un error.'
                ], 422);
            }
        }

        $game->update($data);

        return response()->json([
            'message' => 'Partido actualizado.',
            'game'    => $game->load(Game::CALENDAR_RELATIONS),
        ]);
    }

    /**
     * Registrar el resultado y el estado del partido.
     * La tabla de posiciones solo cuenta los partidos con estado "completed".
     */
    public function updateResult(Request $request, Game $game): JsonResponse
    {
        $validated = $request->validate([
            'status'     => ['required', Rule::in(Game::STATUSES)],
            'home_score' => 'nullable|integer|min:0|max:99',
            'away_score' => 'nullable|integer|min:0|max:99',
        ]);

        $status = $validated['status'];
        $updates = ['status' => $status];

        if (in_array($status, self::STARTED_STATUSES, true)) {
            if (!isset($validated['home_score']) || !isset($validated['away_score'])) {
                throw ValidationException::withMessages([
                    'home_score' => 'Indica el marcador de los dos equipos.',
                ]);
            }

            $updates['home_score'] = $validated['home_score'];
            $updates['away_score'] = $validated['away_score'];
        } elseif (in_array($status, ['scheduled', 'postponed'], true)) {
            // Si se vuelve a "programado" o se aplaza, no debe quedar un marcador viejo
            $updates['home_score'] = 0;
            $updates['away_score'] = 0;
        }
        // "suspended": se conserva el marcador parcial que tuviera

        $game->update($updates);

        return response()->json([
            'message' => 'Resultado guardado.',
            'game'    => $game->load(Game::CALENDAR_RELATIONS),
        ]);
    }

    /**
     * Eliminar un partido que todavía no se ha jugado.
     */
    public function destroy(Game $game): JsonResponse
    {
        if (in_array($game->status, self::STARTED_STATUSES, true)) {
            return response()->json([
                'message' => 'Este partido ya empezó o terminó. Ponlo primero como "programado" para poder eliminarlo.'
            ], 422);
        }

        $game->delete();

        return response()->json(['message' => 'Partido eliminado.']);
    }

    /**
     * Reglas comunes de crear y editar un partido.
     */
    private function validateGame(Request $request, Round $round, ?Game $ignore = null): array
    {
        $validated = $request->validate([
            'home_registration_id' => 'required|integer|different:away_registration_id|exists:tournament_registrations,id',
            'away_registration_id' => 'required|integer|exists:tournament_registrations,id',
            'scheduled_at'         => 'required|date',
            'venue'                => 'nullable|string|max:255',
            'group_id'             => [
                'nullable', 'integer',
                Rule::exists('groups', 'id')->where('tournament_id', $round->tournament_id),
            ],
        ], [
            'home_registration_id.different' => 'Un equipo no puede jugar contra sí mismo.',
            'group_id.exists'                => 'El grupo no pertenece a este torneo.',
        ]);

        $ids = [$validated['home_registration_id'], $validated['away_registration_id']];

        // Los dos equipos deben estar inscritos en el torneo de esta jornada
        $registrations = TournamentRegistration::whereIn('id', $ids)
            ->where('tournament_id', $round->tournament_id)
            ->get();

        if ($registrations->count() !== 2) {
            throw ValidationException::withMessages([
                'home_registration_id' => 'Los dos equipos deben estar inscritos en este torneo.',
            ]);
        }

        // Un equipo juega una sola vez por jornada
        $alreadyPlaying = Game::where('round_id', $round->id)
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore->id))
            ->where(function ($q) use ($ids) {
                $q->whereIn('home_registration_id', $ids)->orWhereIn('away_registration_id', $ids);
            })
            ->exists();

        if ($alreadyPlaying) {
            throw ValidationException::withMessages([
                'home_registration_id' => 'Alguno de los equipos ya juega en esta jornada.',
            ]);
        }

        $validated['group_id'] = $this->resolveGroupId($validated['group_id'] ?? null, $registrations);

        // Un partido dentro de una ronda de eliminatoria también debe definir un ganador
        $validated['decides_winner'] = $ignore
            ? (bool) $ignore->decides_winner
            : ($round->games()->where('decides_winner', true)->exists() || $round->byes()->exists());

        return $validated;
    }

    /**
     * Con grupo indicado, ambos equipos deben pertenecer a él.
     * Sin grupo indicado: si los dos están en el mismo grupo se asigna solo; si vienen de grupos
     * distintos (cruces de fase final) el partido queda sin grupo.
     */
    private function resolveGroupId(?int $groupId, Collection $registrations): ?int
    {
        if ($groupId) {
            if ($registrations->contains(fn ($r) => (int) $r->group_id !== (int) $groupId)) {
                throw ValidationException::withMessages([
                    'group_id' => 'Los dos equipos deben pertenecer al grupo seleccionado.',
                ]);
            }

            return $groupId;
        }

        $groups = $registrations->pluck('group_id')->unique();

        return $groups->count() === 1 ? $groups->first() : null;
    }
}