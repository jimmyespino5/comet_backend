<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GroupController extends Controller
{
    /**
     * Crear un grupo en un torneo ("Grupo A", "Zona 1"...). Un torneo puede no tener ninguno.
     */
    public function store(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('groups', 'name')->where('tournament_id', $tournament->id),
            ],
        ], ['name.unique' => 'Ya existe un grupo con ese nombre en este torneo.']);

        $group = $tournament->groups()->create($validated);

        return response()->json(['message' => 'Grupo creado.', 'group' => $group], 201);
    }

    /**
     * Renombrar un grupo.
     */
    public function update(Request $request, Group $group): JsonResponse
    {
        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('groups', 'name')
                    ->where('tournament_id', $group->tournament_id)
                    ->ignore($group->id),
            ],
        ], ['name.unique' => 'Ya existe un grupo con ese nombre en este torneo.']);

        $group->update($validated);

        return response()->json(['message' => 'Grupo actualizado.', 'group' => $group]);
    }

    /**
     * Eliminar un grupo: sus equipos y partidos quedan sin grupo.
     */
    public function destroy(Group $group): JsonResponse
    {
        TournamentRegistration::where('group_id', $group->id)->update(['group_id' => null]);

        $group->delete();

        return response()->json(['message' => 'Grupo eliminado. Sus equipos quedaron sin grupo.']);
    }
}
