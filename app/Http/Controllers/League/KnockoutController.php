<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Round;
use App\Models\RoundBye;
use App\Models\Tournament;
use App\Services\KnockoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Fase final (solo admin). El sistema propone los cruces y el admin los confirma o los ajusta.
 */
class KnockoutController extends Controller
{
    public function __construct(private KnockoutService $knockout)
    {
    }

    /** Propuesta de cruces: desde los clasificados de la fase de grupos o desde los ganadores de una ronda. */
    public function suggestion(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'source'   => ['required', Rule::in(['groups', 'round', 'third_place'])],
            'round_id' => 'required_if:source,round|required_if:source,third_place|nullable|integer',
            'method'   => ['nullable', Rule::in(KnockoutService::METHODS)],
        ]);

        return response()->json($this->knockout->suggest(
            $tournament,
            $validated['source'],
            $validated['round_id'] ?? null,
            $validated['method'] ?? null
        ));
    }

    /**
     * Crea solo el partido por el tercer puesto (opcional), en cualquier momento tras las semifinales.
     * Con round_id se agrega a esa ronda (por ejemplo, la de la final); si no, se crea una ronda aparte.
     */
    public function createThirdPlace(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'home_registration_id' => 'required|integer',
            'away_registration_id' => 'required|integer|different:home_registration_id',
            'round_id'             => 'nullable|integer',
            'name'                 => 'nullable|string|max:255',
            'start_date'           => 'required|date',
            'match_time'           => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'venue'                => 'nullable|string|max:255',
        ], ['away_registration_id.different' => 'Un equipo no puede jugar contra sí mismo.']);

        if ($this->knockout->thirdPlaceExists($tournament)) {
            return response()->json(['message' => 'Ya existe un partido por el tercer puesto en este torneo.'], 422);
        }

        $count = $tournament->registrations()
            ->whereIn('id', [$validated['home_registration_id'], $validated['away_registration_id']])
            ->count();
        if ($count !== 2) {
            return response()->json(['message' => 'Alguno de los equipos no está inscrito en este torneo.'], 422);
        }

        $targetRound = null;
        if (!empty($validated['round_id'])) {
            $targetRound = Round::where('tournament_id', $tournament->id)->find($validated['round_id']);
            if (!$targetRound || !$targetRound->games()->where('decides_winner', true)->exists()) {
                return response()->json(['message' => 'La ronda indicada no es una ronda de la fase final.'], 422);
            }
        }

        DB::transaction(function () use ($tournament, $validated, $targetRound) {
            $round = $targetRound ?? Round::create([
                'tournament_id' => $tournament->id,
                'round_number'  => (int) $tournament->rounds()->max('round_number') + 1,
                'name'          => $validated['name'] ?: 'Partido por el tercer puesto',
            ]);

            Game::create([
                'round_id'             => $round->id,
                'home_registration_id' => $validated['home_registration_id'],
                'away_registration_id' => $validated['away_registration_id'],
                'group_id'             => null,
                'scheduled_at'         => Carbon::parse($validated['start_date'])->setTimeFromTimeString($validated['match_time']),
                'venue'                => $validated['venue'] ?? null,
                'decides_winner'       => true,
                'is_third_place'       => true,
            ]);
        });

        return response()->json([
            'message' => $targetRound
                ? 'Partido por el tercer puesto agregado a «' . ($targetRound->name ?: 'la ronda') . '».'
                : 'Partido por el tercer puesto creado en una ronda nueva (en borrador). Publícala cuando esté lista.',
        ], 201);
    }

    /** Crea la ronda con los cruces confirmados. Nace en borrador, como el resto de las jornadas. */
    public function createRound(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'name'                         => 'required|string|max:255',
            'pairs'                        => 'required|array|min:1|max:32',
            'pairs.*.home_registration_id' => 'required|integer',
            'pairs.*.away_registration_id' => 'required|integer',
            'pairs.*.slot'                 => 'nullable|integer|min:0|max:255',
            'byes'                         => 'nullable|array|max:32',
            'byes.*.registration_id'       => 'required|integer',
            'byes.*.slot'                  => 'nullable|integer|min:0|max:255',
            // Partido por el tercer puesto (opcional): se programa una franja antes de la final
            'third_place'                      => 'nullable|array',
            'third_place.home_registration_id' => 'required_with:third_place|integer',
            'third_place.away_registration_id' => 'required_with:third_place|integer',
            'start_date'                   => 'required|date',
            'match_time'                   => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'slot_minutes'                 => 'nullable|integer|min:15|max:240',
            'venue'                        => 'nullable|string|max:255',
        ]);

        $pairs = $validated['pairs'];
        $byes = $validated['byes'] ?? [];

        $ids = [];
        foreach ($pairs as $pair) {
            if ((int) $pair['home_registration_id'] === (int) $pair['away_registration_id']) {
                return response()->json(['message' => 'Un equipo no puede jugar contra sí mismo.'], 422);
            }
            $ids[] = (int) $pair['home_registration_id'];
            $ids[] = (int) $pair['away_registration_id'];
        }
        foreach ($byes as $bye) {
            $ids[] = (int) $bye['registration_id'];
        }

        $thirdPlace = $validated['third_place'] ?? null;
        if ($thirdPlace) {
            if ((int) $thirdPlace['home_registration_id'] === (int) $thirdPlace['away_registration_id']) {
                return response()->json(['message' => 'Un equipo no puede jugar contra sí mismo.'], 422);
            }
            if ($this->knockout->thirdPlaceExists($tournament)) {
                return response()->json(['message' => 'Ya existe un partido por el tercer puesto en este torneo.'], 422);
            }
            $ids[] = (int) $thirdPlace['home_registration_id'];
            $ids[] = (int) $thirdPlace['away_registration_id'];
        }

        if (count($ids) !== count(array_unique($ids))) {
            return response()->json(['message' => 'Un equipo no puede aparecer dos veces en la misma ronda.'], 422);
        }

        $valid = $tournament->registrations()->whereIn('id', $ids)->count();
        if ($valid !== count($ids)) {
            return response()->json(['message' => 'Alguno de los equipos no está inscrito en este torneo.'], 422);
        }

        $slotMinutes = $validated['slot_minutes'] ?? 60;

        DB::transaction(function () use ($tournament, $validated, $pairs, $byes, $slotMinutes, $thirdPlace) {
            $round = Round::create([
                'tournament_id' => $tournament->id,
                'round_number'  => (int) $tournament->rounds()->max('round_number') + 1,
                'name'          => $validated['name'],
            ]);

            $kickoff = Carbon::parse($validated['start_date'])->setTimeFromTimeString($validated['match_time']);

            // El tercer puesto se juega primero; los demás partidos de la ronda (la final) van después
            $offset = 0;
            if ($thirdPlace) {
                Game::create([
                    'round_id'             => $round->id,
                    'home_registration_id' => $thirdPlace['home_registration_id'],
                    'away_registration_id' => $thirdPlace['away_registration_id'],
                    'group_id'             => null,
                    'scheduled_at'         => $kickoff->copy(),
                    'venue'                => $validated['venue'] ?? null,
                    'decides_winner'       => true,
                    'is_third_place'       => true,
                ]);
                $offset = 1;
            }

            foreach ($pairs as $index => $pair) {
                Game::create([
                    'round_id'             => $round->id,
                    'home_registration_id' => $pair['home_registration_id'],
                    'away_registration_id' => $pair['away_registration_id'],
                    'group_id'             => null,
                    'scheduled_at'         => $kickoff->copy()->addMinutes(($index + $offset) * $slotMinutes),
                    'venue'                => $validated['venue'] ?? null,
                    'decides_winner'       => true,
                    'bracket_slot'         => $pair['slot'] ?? $index,
                ]);
            }

            foreach ($byes as $index => $bye) {
                RoundBye::create([
                    'round_id'        => $round->id,
                    'registration_id' => $bye['registration_id'],
                    'bracket_slot'    => $bye['slot'] ?? $index,
                ]);
            }
        });

        return response()->json([
            'message' => 'Ronda "' . $validated['name'] . '" creada en borrador con ' . count($pairs) . ' partido(s). Publícala cuando esté lista.',
        ], 201);
    }
}