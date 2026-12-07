<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TournamentRegistrationController extends Controller
{
    /**
     * Inscripciones de un torneo (opcionalmente de un equipo).
     * Un delegado solo ve las inscripciones de SUS equipos.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'tournament_id' => 'required|exists:tournaments,id',
            'team_id'       => 'nullable|exists:teams,id',
        ]);

        $user = $request->user();

        $query = TournamentRegistration::with([
                'team.delegate:id,name,last_name,email,phone,dni',
                'group',
                'roster.player',
            ])
            ->where('tournament_id', $request->tournament_id)
            ->when($request->filled('team_id'), fn ($q) => $q->where('team_id', $request->team_id));

        if (!$user->hasRole('admin')) {
            $query->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id));
        }

        return response()->json($query->get());
    }

    /**
     * Inscribir un equipo en un torneo.
     * Admin: cualquier equipo. Delegado: solo sus equipos y solo en torneos abiertos.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tournament_id' => 'required|exists:tournaments,id',
            'team_id'       => 'required|exists:teams,id',
            'group_id'      => 'nullable|exists:groups,id',
        ]);

        $team = Team::findOrFail($validated['team_id']);
        Gate::authorize('update', $team); // dueño del equipo o admin

        if (!$request->user()->hasRole('admin')) {
            $tournament = Tournament::findOrFail($validated['tournament_id']);

            if (!in_array($tournament->status, TournamentController::OPEN_STATUSES, true)) {
                return response()->json([
                    'message' => 'Este torneo no está abierto para inscripciones.'
                ], 422);
            }
        }

        $existing = TournamentRegistration::where('tournament_id', $validated['tournament_id'])
            ->where('team_id', $validated['team_id'])
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Este equipo ya está inscrito en el torneo seleccionado.'
            ], 422);
        }

        $registration = TournamentRegistration::create([
            'tournament_id'  => $validated['tournament_id'],
            'team_id'        => $validated['team_id'],
            'payment_status' => 'pending',
        ]);

        return response()->json([
            'message'      => 'Equipo inscrito exitosamente en el torneo.',
            'registration' => $registration->load(['tournament', 'team', 'group'])
        ], 201);
    }

    /**
     * Asignar o cambiar de grupo a un equipo inscrito (solo admin: la ruta lo exige).
     */
    public function updateGroup(Request $request, TournamentRegistration $registration): JsonResponse
    {
        $validated = $request->validate([
            'group_id' => [
                'nullable',
                Rule::exists('groups', 'id')->where('tournament_id', $registration->tournament_id),
            ],
        ], ['group_id.exists' => 'El grupo no pertenece al torneo de esta inscripción.']);

        $registration->update(['group_id' => $validated['group_id'] ?? null]);

        return response()->json([
            'message'      => 'Grupo actualizado correctamente.',
            'registration' => $registration->load('group')
        ]);
    }

    /**
     * Cancelar la inscripción de un equipo (solo admin: la ruta lo exige).
     */
    public function destroy(TournamentRegistration $registration): JsonResponse
    {
        $registration->delete();

        return response()->json([
            'message' => 'Inscripción del equipo eliminada del torneo.'
        ]);
    }
}
