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
            'source'   => ['required', Rule::in(['groups', 'round'])],
            'round_id' => 'required_if:source,round|nullable|integer',
            'method'   => ['nullable', Rule::in(KnockoutService::METHODS)],
        ]);

        return response()->json($this->knockout->suggest(
            $tournament,
            $validated['source'],
            $validated['round_id'] ?? null,
            $validated['method'] ?? null
        ));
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

        if (count($ids) !== count(array_unique($ids))) {
            return response()->json(['message' => 'Un equipo no puede aparecer dos veces en la misma ronda.'], 422);
        }

        $valid = $tournament->registrations()->whereIn('id', $ids)->count();
        if ($valid !== count($ids)) {
            return response()->json(['message' => 'Alguno de los equipos no está inscrito en este torneo.'], 422);
        }

        $slotMinutes = $validated['slot_minutes'] ?? 60;

        DB::transaction(function () use ($tournament, $validated, $pairs, $byes, $slotMinutes) {
            $round = Round::create([
                'tournament_id' => $tournament->id,
                'round_number'  => (int) $tournament->rounds()->max('round_number') + 1,
                'name'          => $validated['name'],
            ]);

            $kickoff = Carbon::parse($validated['start_date'])->setTimeFromTimeString($validated['match_time']);

            foreach ($pairs as $index => $pair) {
                Game::create([
                    'round_id'             => $round->id,
                    'home_registration_id' => $pair['home_registration_id'],
                    'away_registration_id' => $pair['away_registration_id'],
                    'group_id'             => null,
                    'scheduled_at'         => $kickoff->copy()->addMinutes($index * $slotMinutes),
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