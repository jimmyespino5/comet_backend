<?php
namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Models\Team;
use App\Models\TournamentRegistration;
use App\Models\TournamentRoster;
use App\Services\RosterRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class PlayerController extends Controller
{
    private const FIELD_LABELS = [
        'dni'        => 'cédula',
        'first_name' => 'nombre',
        'last_name'  => 'apellido',
        'birth_date' => 'fecha de nacimiento',
        'position'   => 'posición',
        'photo'      => 'fotografía',
    ];

    /**
     * Listar todos los jugadores (solo admin: la ruta lo exige).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Player::with('user');

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('dni', 'like', "%{$search}%");
            });
        }

        if ($request->has('position') && !empty($request->position)) {
            $query->where('position', $request->position);
        }

        $players = $query->orderBy('last_name', 'asc')->paginate(15);

        return response()->json($players);
    }

    /**
     * Crear un jugador suelto (solo admin: la ruta lo exige). Los delegados usan storeForTeam.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id'    => 'nullable|exists:users,id|unique:players,user_id',
            'dni'        => 'required|string|max:20|unique:players,dni',
            'first_name' => 'required|string|max:255',
            'last_name'  => 'required|string|max:255',
            'birth_date' => 'required|date|before:today',
            'photo'      => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'position'   => 'nullable|in:goalkeeper,defender,winger,pivot',
        ]);

        if ($request->hasFile('photo')) {
            $validated['photo_path'] = $request->file('photo')->store('players', 'public');
        }

        $player = Player::create($validated);

        return response()->json([
            'message' => 'Jugador registrado exitosamente.',
            'player'  => $player->load('user')
        ], 201);
    }

    /**
     * Perfil de un jugador (admin, o delegado si el jugador está en uno de sus equipos).
     */
    public function show(Request $request, Player $player): JsonResponse
    {
        Gate::authorize('view', $player);

        $relations = [
            'rosters.registration.tournament',
            'rosters.registration.team',
            'goals',
            'sanctions',
        ];
        if ($request->user()->hasRole('admin')) {
            $relations[] = 'user';
        }

        return response()->json($player->load($relations));
    }

    /**
     * Actualizar un jugador.
     *  - Admin: puede editar cualquier dato.
     *  - Delegado (de un equipo donde juega): solo puede COMPLETAR datos que faltan;
     *    lo que ya está cargado únicamente lo cambia un admin.
     */
    public function update(Request $request, Player $player): JsonResponse
    {
        Gate::authorize('update', $player);

        return $request->user()->hasRole('admin')
            ? $this->updateAsAdmin($request, $player)
            : $this->completeMissingData($request, $player);
    }

    private function updateAsAdmin(Request $request, Player $player): JsonResponse
    {
        $validated = $request->validate([
            'user_id'    => 'nullable|exists:users,id|unique:players,user_id,' . $player->id,
            'dni'        => 'required|string|max:20|unique:players,dni,' . $player->id,
            'first_name' => 'required|string|max:255',
            'last_name'  => 'required|string|max:255',
            'birth_date' => 'nullable|date|before:today', // los delegados pueden inscribir sin fecha
            'photo'      => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'position'   => 'nullable|in:goalkeeper,defender,winger,pivot',
        ]);

        if ($request->hasFile('photo')) {
            if ($player->photo_path && Storage::disk('public')->exists($player->photo_path)) {
                Storage::disk('public')->delete($player->photo_path);
            }
            $validated['photo_path'] = $request->file('photo')->store('players', 'public');
        }

        $player->update($validated);

        return response()->json([
            'message' => 'Datos del jugador actualizados correctamente.',
            'player'  => $player->load('user')
        ]);
    }

    private function completeMissingData(Request $request, Player $player): JsonResponse
    {
        $request->validate([
            'birth_date' => 'nullable|date|before:today',
            'position'   => 'nullable|in:goalkeeper,defender,winger,pivot',
            'photo'      => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        // 1) Datos ya cargados: el delegado no puede cambiarlos
        $locked = [];

        foreach (['dni', 'first_name', 'last_name'] as $field) {
            if ($request->has($field) && trim((string) $request->input($field)) !== (string) $player->{$field}) {
                $locked[] = $field;
            }
        }
        if ($request->filled('birth_date') && $player->birth_date
            && Carbon::parse($request->input('birth_date'))->toDateString() !== $player->birth_date->toDateString()) {
            $locked[] = 'birth_date';
        }
        if ($request->filled('position') && $player->position && $request->input('position') !== $player->position) {
            $locked[] = 'position';
        }
        if ($request->hasFile('photo') && $player->photo_path) {
            $locked[] = 'photo';
        }

        if ($locked) {
            $labels = array_map(fn ($field) => self::FIELD_LABELS[$field], $locked);

            return response()->json([
                'message'       => 'Estos datos ya están registrados y solo un administrador puede modificarlos: ' . implode(', ', $labels) . '.',
                'locked_fields' => $locked,
            ], 403);
        }

        // 2) Completar únicamente los campos que están vacíos
        $updates = [];
        if ($request->filled('birth_date') && !$player->birth_date) {
            $updates['birth_date'] = $request->input('birth_date');
        }
        if ($request->filled('position') && !$player->position) {
            $updates['position'] = $request->input('position');
        }
        if ($request->hasFile('photo') && !$player->photo_path) {
            $updates['photo_path'] = $request->file('photo')->store('players', 'public');
        }

        if ($updates) {
            $player->update($updates);
        }

        return response()->json([
            'message' => $updates ? 'Datos del jugador completados correctamente.' : 'No había datos nuevos que guardar.',
            'player'  => $player,
        ]);
    }

    /**
     * Eliminar un jugador (solo admin: la ruta lo exige).
     */
    public function destroy(Player $player): JsonResponse
    {
        if ($player->photo_path && Storage::disk('public')->exists($player->photo_path)) {
            Storage::disk('public')->delete($player->photo_path);
        }

        $player->delete();

        return response()->json([
            'message' => 'Jugador eliminado del sistema.'
        ]);
    }

    /**
     * Crear o buscar un jugador e inscribirlo en la plantilla de un equipo.
     * Admin: cualquier equipo. Delegado: solo los suyos. Nunca se pisan datos ya cargados.
     */
    public function storeForTeam(Request $request, Team $team): JsonResponse
    {
        Gate::authorize('update', $team);

        $isAdmin = $request->user()->hasRole('admin');

        $validated = $request->validate([
            'dni'           => 'required|string|max:20',
            'first_name'    => 'required|string|max:255',
            'last_name'     => 'required|string|max:255',
            'birth_date'    => 'nullable|date|before:today',
            'position'      => 'nullable|in:goalkeeper,defender,winger,pivot',
            'photo'         => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'jersey_number' => 'nullable|integer|min:1|max:99',
            'tournament_id' => 'required|exists:tournaments,id',
        ]);

        // Primero verificamos la inscripción: así no se crean jugadores ni fotos si la petición va a fallar
        $registration = TournamentRegistration::where('team_id', $team->id)
            ->where('tournament_id', $validated['tournament_id'])
            ->first();

        if (!$registration) {
            return response()->json([
                'message' => 'El equipo no está inscrito en el torneo especificado.'
            ], 422);
        }

        // Un jugador no puede estar activo en dos equipos del mismo torneo, ni repetir dorsal dentro del equipo.
        // Se revisa antes de crear o modificar nada.
        $existing = Player::where('dni', $validated['dni'])->first();

        if ($existing) {
            $conflict = RosterRules::activeElsewhere($existing, $registration);
            if ($conflict) {
                return response()->json(['message' => RosterRules::conflictMessage($existing, $conflict)], 422);
            }

            $alreadyHere = TournamentRoster::where('tournament_registration_id', $registration->id)
                ->where('player_id', $existing->id)
                ->where('is_active', true)
                ->exists();
            if ($alreadyHere) {
                return response()->json(['message' => RosterRules::fullName($existing) . ' ya está en la plantilla de este equipo.'], 422);
            }
        }

        $jersey = $validated['jersey_number'] ?? null;
        if ($jersey !== null) {
            $taken = RosterRules::jerseyTakenBy($registration, (int) $jersey, $existing?->id);
            if ($taken) {
                return response()->json(['message' => RosterRules::jerseyMessage((int) $jersey, $taken)], 422);
            }
        }

        return DB::transaction(function () use ($request, $validated, $registration, $isAdmin) {
            // Buscar al jugador por su cédula o crearlo
            $player = Player::firstOrCreate(
                ['dni' => $validated['dni']],
                [
                    'first_name' => $validated['first_name'],
                    'last_name'  => $validated['last_name'],
                    'birth_date' => $validated['birth_date'] ?? null,
                    'position'   => $validated['position'] ?? null,
                ]
            );

            // Si ya existía, solo se rellenan los datos que le faltan (nunca se pisan los existentes)
            if (!$player->wasRecentlyCreated) {
                $missing = [];
                if (!$player->birth_date && !empty($validated['birth_date'])) {
                    $missing['birth_date'] = $validated['birth_date'];
                }
                if (!$player->position && !empty($validated['position'])) {
                    $missing['position'] = $validated['position'];
                }
                if ($missing) {
                    $player->update($missing);
                }
            }

            // La foto se guarda solo si el jugador todavía no tiene una (evita archivos huérfanos)
            if ($request->hasFile('photo') && !$player->photo_path) {
                $player->update([
                    'photo_path' => $request->file('photo')->store('players', 'public'),
                ]);
            }

            // Inscribir en la plantilla del torneo. El dorsal se asigna si no tenía; solo el admin lo cambia.
            $roster = TournamentRoster::firstOrNew([
                'tournament_registration_id' => $registration->id,
                'player_id'                  => $player->id,
            ]);

            // Si regresa de una baja y otro jugador tomó su dorsal mientras tanto, vuelve sin dorsal
            if ($roster->exists && !$roster->is_active && $roster->jersey_number !== null
                && RosterRules::jerseyTakenBy($registration, (int) $roster->jersey_number, (int) $player->id)) {
                $roster->jersey_number = null;
            }

            $incomingNumber = $validated['jersey_number'] ?? null;
            if ($incomingNumber !== null && ($isAdmin || $roster->jersey_number === null)) {
                $roster->jersey_number = $incomingNumber;
            }
            $roster->is_active = true;
            $roster->save();

            return response()->json([
                'message' => 'Jugador registrado e inscrito en la plantilla correctamente.',
                'player'  => array_merge($player->toArray(), [
                    'jersey_number'   => $roster->jersey_number,
                    'is_active'       => $roster->is_active,
                    'registration_id' => (int) $registration->id,
                    'tournament_id'   => (int) $registration->tournament_id,
                ]),
            ], 201);
        });
    }
}