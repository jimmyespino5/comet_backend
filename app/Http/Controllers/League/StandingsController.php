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

        return response()->json(['scorers' => $this->standings->scorers($tournament, 30)]);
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