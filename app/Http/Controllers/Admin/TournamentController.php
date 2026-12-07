<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tournament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TournamentController extends Controller
{
    /** Estados en los que un torneo acepta inscripciones de equipos. */
    public const OPEN_STATUSES = ['in_progress'];

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Tournament::withCount('registrations')
            ->orderBy('created_at', 'desc');

        // Un delegado solo ve los torneos donde alguno de sus equipos está inscrito
        if (!$user->hasRole('admin')) {
            $query->whereHas('registrations.team', fn ($q) => $q->where('delegate_id', $user->id));
        }

        $tournaments = $query->paginate(10);

        return response()->json($tournaments);
    }

    /**
     * Torneos que aceptan inscripciones (datos mínimos, para el formulario de inscripción).
     * Existe aparte porque un delegado todavía no está inscrito y, por tanto, no los vería en index().
     */
    public function openForRegistration(): JsonResponse
    {
        $tournaments = Tournament::whereIn('status', self::OPEN_STATUSES)
            ->orderBy('created_at', 'desc')
            ->get(['id', 'name', 'edition', 'status', 'start_date', 'end_date', 'entry_fee']);

        return response()->json($tournaments);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'edition' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'entry_fee' => 'required|numeric|min:0',
            'referee_fee_per_match' => 'required|numeric|min:0',
            'status' => 'required|in:draft,in_progress,completed,cancelled',
        ]);

        $tournament = DB::transaction(function () use ($validated) {
            // Igual que en updateStatus(): solo puede haber un torneo "en proceso",
            // así que si este se crea activo, el anterior pasa a completado.
            if ($validated['status'] === 'in_progress') {
                Tournament::where('status', 'in_progress')->update(['status' => 'completed']);
            }

            return Tournament::create($validated);
        });

        return response()->json([
            'message' => 'Torneo creado exitosamente.',
            'tournament' => $tournament
        ], 201);
        //return redirect()->route('admin.tournaments.index')
         //   ->with('success', 'Torneo creado exitosamente.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Tournament $tournament)
    {
        $user = $request->user();

        if (!$user->hasRole('admin')) {
            $enrolled = $tournament->registrations()
                ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
                ->exists();

            if (!$enrolled) {
                return response()->json(['message' => 'No estás inscrito en este torneo.'], 403);
            }
        }

        $tournament->load(['groups', 'registrations.team', 'rounds']);

        return response()->json($tournament);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Tournament $tournament)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Tournament $tournament)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Tournament $tournament)
    {
        //
    }

    // Método general para actualizar el estado del torneo
    public function updateStatus(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:draft,in_progress,completed,cancelled',
        ]);

        // Si se está activando este torneo ('in_progress'), opcionalmente puedes pasar los demás a 'completed' o 'draft'
        if ($validated['status'] === 'in_progress') {
            Tournament::where('id', '!=', $tournament->id)
                    ->where('status', 'in_progress')
                    ->update(['status' => 'completed']);
        }

        $tournament->update(['status' => $validated['status']]);

        return response()->json([
            'message' => 'Estado del torneo actualizado exitosamente.',
            'tournament' => $tournament
        ]);
    }
}
