<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Models\Player;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Services\StandingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StandingsController extends Controller
{
    public function __construct(private StandingsService $standings)
    {
    }

    /**
     * Tablas de posiciones del torneo (admin, o delegado inscrito).
     */
    public function show(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->hasRole('admin');

        $myRegistrationIds = $tournament->registrations()
            ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
            ->pluck('id');

        if (!$isAdmin && $myRegistrationIds->isEmpty()) {
            return response()->json(['message' => 'No estás inscrito en este torneo.'], 403);
        }

        return response()->json(array_merge($this->standings->build($tournament), [
            'my_registration_ids' => $myRegistrationIds->values(),
            'can_manage'          => $isAdmin,
        ]));
    }

    /**
     * Tabla de goleadores del torneo (admin, o delegado inscrito).
     * Sale de los goles registrados en las planillas; los autogoles no cuentan para el jugador.
     */
    public function scorers(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();

        $isEnrolled = $tournament->registrations()
            ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
            ->exists();

        if (!$user->hasRole('admin') && !$isEnrolled) {
            return response()->json(['message' => 'No estás inscrito en este torneo.'], 403);
        }

        $totals = Goal::query()
            ->join('matches', 'matches.id', '=', 'goals.match_id')
            ->join('rounds', 'rounds.id', '=', 'matches.round_id')
            ->where('rounds.tournament_id', $tournament->id)
            ->whereNotNull('rounds.published_at')
            ->where('goals.type', '!=', 'own_goal')
            ->groupBy('goals.player_id', 'goals.team_id')
            ->selectRaw('goals.player_id, goals.team_id, COUNT(*) as total')
            ->get();

        $players = Player::whereIn('id', $totals->pluck('player_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $teams = Team::whereIn('id', $totals->pluck('team_id'))->get()->keyBy('id');

        $rows = $totals
            ->map(fn ($row) => [
                'player_id' => (int) $row->player_id,
                'name'      => trim(($players[$row->player_id]->first_name ?? '') . ' ' . ($players[$row->player_id]->last_name ?? '')),
                'team'      => [
                    'id'            => (int) $row->team_id,
                    'name'          => $teams[$row->team_id]->name ?? '',
                    'logo_url'      => $teams[$row->team_id]->logo_url ?? null,
                    'logo_path'     => $teams[$row->team_id]->logo_path ?? null,
                    'primary_color' => $teams[$row->team_id]->primary_color ?? null,
                ],
                'goals'     => (int) $row->total,
            ])
            ->sort(fn ($a, $b) => [$b['goals'], $a['name']] <=> [$a['goals'], $b['name']])
            ->values()
            ->take(30);

        // Mismo número de goles = misma posición
        $rank = 0;
        $previous = null;
        $ranked = $rows->map(function ($row, $index) use (&$rank, &$previous) {
            if ($row['goals'] !== $previous) {
                $rank = $index + 1;
                $previous = $row['goals'];
            }
            $row['rank'] = $rank;

            return $row;
        });

        return response()->json(['scorers' => $ranked->values()]);
    }

    /**
     * Reglas del torneo: cuántos clasifican y en qué orden se desempata (solo admin).
     */
    public function updateRules(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'advance_per_group' => 'required|integer|min:1|max:16',
            'wildcard_count'    => 'required|integer|min:0|max:16',
            'tiebreakers'       => 'present|array|max:' . count(Tournament::TIEBREAKERS),
            'tiebreakers.*'     => ['string', 'distinct', Rule::in(Tournament::TIEBREAKERS)],
        ]);

        $tournament->update($validated);

        return response()->json([
            'message'    => 'Reglas del torneo actualizadas.',
            'tournament' => $tournament,
        ]);
    }

    /**
     * Orden manual para empates que las reglas no resuelven (solo admin).
     * `registration_ids` va de mejor a peor. Con `clear` se quita el orden manual de esos equipos.
     * `scope`: "group" para empates dentro del grupo, "wildcard" para la comparación entre grupos.
     */
    public function updateTiebreakOrder(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'registration_ids'   => 'required|array|min:1',
            'registration_ids.*' => 'integer|distinct',
            'scope'              => ['nullable', Rule::in(['group', 'wildcard'])],
            'clear'              => 'nullable|boolean',
        ]);

        $ids = $validated['registration_ids'];
        $column = ($validated['scope'] ?? 'group') === 'wildcard' ? 'wildcard_rank' : 'tiebreak_rank';
        $clear = (bool) ($validated['clear'] ?? false);

        $valid = TournamentRegistration::where('tournament_id', $tournament->id)
            ->whereIn('id', $ids)
            ->count();

        if ($valid !== count($ids)) {
            return response()->json(['message' => 'Alguno de los equipos no está inscrito en este torneo.'], 422);
        }

        DB::transaction(function () use ($ids, $column, $clear) {
            foreach ($ids as $index => $id) {
                TournamentRegistration::where('id', $id)->update([$column => $clear ? null : $index + 1]);
            }
        });

        return response()->json([
            'message' => $clear ? 'Orden manual eliminado.' : 'Orden de desempate guardado.',
        ]);
    }
}