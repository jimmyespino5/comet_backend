<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Round;
use App\Models\Tournament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoundController extends Controller
{
    /** Partidos que ya empezaron o terminaron: su resultado cuenta, así que no se borran ni se ocultan. */
    private const STARTED_STATUSES = ['in_progress', 'completed'];

    /**
     * Calendario completo de un torneo (jornadas con sus partidos).
     *  - Admin: todas las jornadas, incluidas las que están en borrador.
     *  - Delegado inscrito: solo las jornadas publicadas.
     */
    public function calendar(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->hasRole('admin');

        // Inscripciones de los equipos de este usuario: el frontend resalta sus partidos
        $myRegistrationIds = $tournament->registrations()
            ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
            ->pluck('id');

        if (!$isAdmin && $myRegistrationIds->isEmpty()) {
            return response()->json(['message' => 'No estás inscrito en este torneo.'], 403);
        }

        $with = array_merge(
            ['games' => fn ($q) => $q->orderBy('scheduled_at')],
            array_map(fn ($relation) => "games.$relation", Game::CALENDAR_RELATIONS),
            ['byes:id,round_id,registration_id,bracket_slot', 'byes.registration:id,team_id', 'byes.registration.team:id,name,logo_path,primary_color']
        );

        $rounds = $tournament->rounds()
            ->when(!$isAdmin, fn ($q) => $q->whereNotNull('published_at'))
            ->with($with)
            ->orderBy('round_number')
            ->get();

        return response()->json([
            'tournament'          => $tournament->only(['id', 'name', 'edition', 'status']),
            'groups'              => $tournament->groups()->orderBy('name')->get(['id', 'name']),
            'rounds'              => $rounds,
            'my_registration_ids' => $myRegistrationIds->values(),
            'can_manage'          => $isAdmin,
        ]);
    }

    /**
     * Crear una jornada (nace en borrador).
     */
    public function store(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'round_number' => [
                'nullable', 'integer', 'min:1',
                Rule::unique('rounds', 'round_number')->where('tournament_id', $tournament->id),
            ],
            'name' => 'nullable|string|max:255',
        ], ['round_number.unique' => 'Ya existe una jornada con ese número en este torneo.']);

        $number = $validated['round_number'] ?? ((int) $tournament->rounds()->max('round_number') + 1);

        $round = $tournament->rounds()->create([
            'round_number' => $number,
            'name'         => $validated['name'] ?? null,
        ]);

        return response()->json([
            'message' => 'Jornada creada (en borrador).',
            'round'   => $round->load('games'),
        ], 201);
    }

    /**
     * Cambiar el número o el nombre de una jornada.
     */
    public function update(Request $request, Round $round): JsonResponse
    {
        $validated = $request->validate([
            'round_number' => [
                'sometimes', 'integer', 'min:1',
                Rule::unique('rounds', 'round_number')
                    ->where('tournament_id', $round->tournament_id)
                    ->ignore($round->id),
            ],
            'name' => 'nullable|string|max:255',
        ], ['round_number.unique' => 'Ya existe una jornada con ese número en este torneo.']);

        $round->update($validated);

        return response()->json(['message' => 'Jornada actualizada.', 'round' => $round]);
    }

    /**
     * Eliminar una jornada con todos sus partidos (si ninguno se ha jugado).
     */
    public function destroy(Round $round): JsonResponse
    {
        if ($round->games()->whereIn('status', self::STARTED_STATUSES)->exists()) {
            return response()->json([
                'message' => 'La jornada tiene partidos en juego o finalizados y no se puede eliminar.'
            ], 422);
        }

        $round->delete();

        return response()->json(['message' => 'Jornada eliminada.']);
    }

    /**
     * Liberar la jornada: desde ahora los delegados la ven.
     */
    public function publish(Round $round): JsonResponse
    {
        if (!$round->games()->exists()) {
            return response()->json(['message' => 'La jornada no tiene partidos todavía.'], 422);
        }

        if (!$round->published_at) {
            $round->update(['published_at' => now()]);
        }

        return response()->json(['message' => 'Jornada publicada.', 'round' => $round]);
    }

    /**
     * Volver a ocultar la jornada (solo si no tiene resultados en juego o finalizados).
     */
    public function unpublish(Round $round): JsonResponse
    {
        if ($round->games()->whereIn('status', self::STARTED_STATUSES)->exists()) {
            return response()->json([
                'message' => 'No se puede ocultar una jornada que ya tiene partidos en juego o finalizados.'
            ], 422);
        }

        $round->update(['published_at' => null]);

        return response()->json(['message' => 'Jornada oculta (borrador).', 'round' => $round]);
    }

    /**
     * Generar el calendario completo: todos contra todos, dentro de cada grupo (o entre todos si no hay grupos).
     * Todas las jornadas nacen en borrador; el admin las ajusta y las va liberando.
     */
    public function generate(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'start_date'          => 'required|date',
            'match_time'          => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'slot_minutes'        => 'nullable|integer|min:15|max:240',
            'days_between_rounds' => 'nullable|integer|min:1|max:60',
            'double_round'        => 'nullable|boolean',
            'venue'               => 'nullable|string|max:255',
        ]);

        if ($tournament->rounds()->exists()) {
            return response()->json([
                'message' => 'Este torneo ya tiene jornadas. Elimínalas antes de generar el calendario automático.'
            ], 422);
        }

        $registrations = $tournament->registrations()->get(['id', 'group_id']);
        if ($registrations->count() < 2) {
            return response()->json([
                'message' => 'Se necesitan al menos 2 equipos inscritos para generar el calendario.'
            ], 422);
        }

        $slotMinutes = $validated['slot_minutes'] ?? 60;
        $daysBetween = $validated['days_between_rounds'] ?? 7;
        $doubleRound = (bool) ($validated['double_round'] ?? false);

        // Cada grupo se juega por separado y sus jornadas se juntan por número (la 1 de todos los grupos, etc.)
        $calendar = [];
        foreach ($registrations->groupBy(fn ($r) => $r->group_id ?? 0) as $groupId => $pool) {
            if ($pool->count() < 2) {
                continue;
            }

            $rounds = $this->roundRobin($pool->pluck('id')->all());

            if ($doubleRound) {
                // Vuelta: los mismos cruces con la localía invertida
                $rounds = array_merge(
                    $rounds,
                    array_map(fn ($pairs) => array_map(fn ($pair) => [$pair[1], $pair[0]], $pairs), $rounds)
                );
            }

            foreach ($rounds as $index => $pairs) {
                foreach ($pairs as [$home, $away]) {
                    $calendar[$index][] = ['home' => $home, 'away' => $away, 'group_id' => $groupId ?: null];
                }
            }
        }

        if (empty($calendar)) {
            return response()->json([
                'message' => 'Ningún grupo tiene al menos 2 equipos inscritos para generar partidos.'
            ], 422);
        }

        ksort($calendar);
        $gamesCount = 0;

        DB::transaction(function () use ($calendar, $tournament, $validated, $slotMinutes, $daysBetween, &$gamesCount) {
            foreach ($calendar as $index => $matches) {
                $number = $index + 1;

                $round = Round::create([
                    'tournament_id' => $tournament->id,
                    'round_number'  => $number,
                    'name'          => 'Jornada ' . $number,
                ]);

                $kickoff = Carbon::parse($validated['start_date'])
                    ->addDays($index * $daysBetween)
                    ->setTimeFromTimeString($validated['match_time']);

                foreach ($matches as $slot => $match) {
                    Game::create([
                        'round_id'             => $round->id,
                        'home_registration_id' => $match['home'],
                        'away_registration_id' => $match['away'],
                        'group_id'             => $match['group_id'],
                        'scheduled_at'         => $kickoff->copy()->addMinutes($slot * $slotMinutes),
                        'venue'                => $validated['venue'] ?? null,
                    ]);
                    $gamesCount++;
                }
            }
        });

        return response()->json([
            'message' => 'Calendario generado: ' . count($calendar) . " jornadas y {$gamesCount} partidos (en borrador).",
        ], 201);
    }

    /**
     * Método del círculo: devuelve las jornadas de un todos contra todos como listas de [local, visitante].
     * Con cantidad impar de equipos, uno descansa en cada jornada.
     */
    private function roundRobin(array $ids): array
    {
        $teams = array_values($ids);
        if (count($teams) % 2 === 1) {
            $teams[] = null; // descanso
        }

        $n = count($teams);
        $rounds = [];

        for ($r = 0; $r < $n - 1; $r++) {
            $pairs = [];

            for ($i = 0; $i < $n / 2; $i++) {
                $a = $teams[$i];
                $b = $teams[$n - 1 - $i];

                if ($a === null || $b === null) {
                    continue;
                }

                // Alternamos la localía para que nadie juegue siempre de local
                $pairs[] = (($r + $i) % 2 === 0) ? [$a, $b] : [$b, $a];
            }

            $rounds[] = $pairs;

            // Rotación: el primero queda fijo y el último pasa al segundo lugar
            $last = array_pop($teams);
            array_splice($teams, 1, 0, [$last]);
        }

        return $rounds;
    }
}