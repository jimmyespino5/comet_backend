<?php
namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\TournamentRegistration;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TeamController extends Controller
{
    private const DELEGATE_COLUMNS = 'delegate:id,name,last_name,email,phone,dni';

    /**
     * Listar equipos. El admin ve todos; un delegado solo los suyos (puede tener varios).
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Team::with([self::DELEGATE_COLUMNS, 'registrations.players'])
            ->withCount('registrations');

        if (!$user->hasRole('admin')) {
            $query->where('delegate_id', $user->id);
        }

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $teams = $query->orderBy('name', 'asc')->paginate(15);

        // El frontend espera `players` en cada equipo: reunimos los jugadores de todas sus inscripciones (sin repetir).
        // De cada jugador se toma la plantilla del torneo pedido (tournament_id); si no está en ese, la más reciente.
        // Se exponen el dorsal, si sigue activo en la plantilla y a qué torneo corresponden esos datos.
        $preferred = $request->filled('tournament_id') ? (int) $request->query('tournament_id') : null;

        $teams->getCollection()->transform(function (Team $team) use ($preferred) {
            $chosen = [];

            foreach ($team->registrations->sortByDesc('id') as $registration) {
                $isPreferred = $preferred !== null && (int) $registration->tournament_id === $preferred;

                foreach ($registration->players as $player) {
                    if (!isset($chosen[$player->id]) || ($isPreferred && !$chosen[$player->id]['preferred'])) {
                        $chosen[$player->id] = ['player' => $player, 'registration' => $registration, 'preferred' => $isPreferred];
                    }
                }
            }

            $players = collect($chosen)->map(function (array $entry) {
                $player = $entry['player'];
                $player->setAttribute('jersey_number', $player->pivot->jersey_number ?? null);
                $player->setAttribute('is_active', (bool) ($player->pivot->is_active ?? true));
                $player->setAttribute('registration_id', (int) $entry['registration']->id);
                $player->setAttribute('tournament_id', (int) $entry['registration']->tournament_id);

                return $player;
            })->values();

            $team->setRelation('players', $players);
            $team->unsetRelation('registrations');

            return $team;
        });

        return response()->json($teams);
    }

    /**
     * Crear un equipo.
     *  - Delegado: el equipo siempre queda a su nombre.
     *  - Admin: indica la cédula de un delegado que ya tenga cuenta.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Team::class);

        $user = $request->user();
        $isAdmin = $user->hasRole('admin');

        $validated = $request->validate([
            'name'            => 'required|string|max:255',
            'delegate_cedula' => [Rule::requiredIf($isAdmin), 'nullable', 'string'],
            'primary_color'   => 'nullable|string|size:7',
            'secondary_color' => 'nullable|string|size:7',
            'logo_path'       => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        if ($isAdmin) {
            $delegate = User::where('dni', $validated['delegate_cedula'])->first();
            if (!$delegate) {
                return $this->delegateNotFound();
            }
        } else {
            $delegate = $user;
        }

        $logoPath = null;
        if ($request->hasFile('logo_path')) {
            $logoPath = $request->file('logo_path')->store('teams', 'public');
        }

        $team = Team::create([
            'name'            => $validated['name'],
            'delegate_id'     => $delegate->id,
            'primary_color'   => $validated['primary_color'] ?? null,
            'secondary_color' => $validated['secondary_color'] ?? null,
            'logo_path'       => $logoPath,
        ]);

        return response()->json([
            'message' => '¡Equipo registrado con éxito!',
            'team'    => $team->load(self::DELEGATE_COLUMNS),
        ], 201);
    }

    /**
     * Detalle de un equipo (solo su delegado o un admin).
     */
    public function show(Team $team): JsonResponse
    {
        Gate::authorize('view', $team);

        $team->load([
            'delegate:id,name,last_name,email,phone',
            'registrations.tournament',
            'registrations.group',
            'registrations.roster.player',
        ]);

        return response()->json($team);
    }

    /**
     * Actualizar el equipo. El delegado edita nombre, colores y escudo de SUS equipos;
     * solo el admin puede reasignar el equipo a otro delegado.
     */
    public function update(Request $request, Team $team): JsonResponse
    {
        Gate::authorize('update', $team);

        $isAdmin = $request->user()->hasRole('admin');

        $validated = $request->validate([
            'name'            => 'required|string|max:255',
            'delegate_cedula' => 'nullable|string',
            'primary_color'   => 'nullable|string|size:7',
            'secondary_color' => 'nullable|string|size:7',
            'logo_path'       => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        $delegateId = $team->delegate_id;
        if ($isAdmin && !empty($validated['delegate_cedula'])) {
            $delegate = User::where('dni', $validated['delegate_cedula'])->first();
            if (!$delegate) {
                return $this->delegateNotFound();
            }
            $delegateId = $delegate->id;
        }

        $logoPath = $team->logo_path;
        if ($request->hasFile('logo_path')) {
            if ($team->logo_path && Storage::disk('public')->exists($team->logo_path)) {
                Storage::disk('public')->delete($team->logo_path);
            }
            $logoPath = $request->file('logo_path')->store('teams', 'public');
        }

        $team->update([
            'name'            => $validated['name'],
            'delegate_id'     => $delegateId,
            'primary_color'   => $validated['primary_color'] ?? $team->primary_color,
            'secondary_color' => $validated['secondary_color'] ?? $team->secondary_color,
            'logo_path'       => $logoPath,
        ]);

        return response()->json([
            'message' => '¡Equipo actualizado con éxito!',
            'team'    => $team->load(self::DELEGATE_COLUMNS),
        ]);
    }

    /**
     * Eliminar un equipo (solo admin: la ruta lo exige).
     */
    public function destroy(Team $team): JsonResponse
    {
        if ($team->logo_path && Storage::disk('public')->exists($team->logo_path)) {
            Storage::disk('public')->delete($team->logo_path);
        }

        $team->delete();

        return response()->json([
            'message' => 'Equipo eliminado correctamente del sistema.'
        ]);
    }

    /**
     * Plantilla de un equipo en un torneo (solo su delegado o un admin).
     */
    public function getTeamRoster(Request $request, int $teamId): JsonResponse
    {
        $team = Team::findOrFail($teamId);
        Gate::authorize('view', $team);

        $request->validate([
            'tournament_id' => 'required|exists:tournaments,id',
        ]);

        $registration = TournamentRegistration::where('team_id', $team->id)
            ->where('tournament_id', $request->query('tournament_id'))
            ->with('players')
            ->first();

        if (!$registration) {
            return response()->json(['players' => []]);
        }

        return response()->json($registration);
    }

    private function delegateNotFound(): JsonResponse
    {
        return response()->json([
            'message' => 'No hay un delegado registrado con esa cédula. Pídele que cree su cuenta primero.'
        ], 422);
    }
}