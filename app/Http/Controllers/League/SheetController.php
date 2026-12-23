<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Goal;
use App\Models\MatchLineup;
use App\Models\MatchPenaltyKick;
use App\Models\MatchSanction;
use App\Models\MatchSheet;
use App\Models\MatchTeamSheet;
use App\Models\PlayerPayment;
use App\Models\Team;
use App\Models\TeamFine;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Models\TournamentRoster;
use App\Services\FinanceService;
use App\Services\KnockoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Planilla de juego digital. La llena la mesa técnica (o un admin) durante o después del partido.
 * El marcador del partido sale de los goles registrados: nunca se escribe a mano mientras haya planilla.
 */
class SheetController extends Controller
{
    private const TIME_RULE = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';

    public function __construct(private FinanceService $finance, private KnockoutService $knockout)
    {
    }

    // ---------------------------------------------------------------
    // Listado de partidos de un día
    // ---------------------------------------------------------------

    public function matches(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => 'required|date_format:Y-m-d']);
        $isAdmin = $this->isAdmin($request);

        $games = Game::whereDate('scheduled_at', $validated['date'])
            ->whereHas('round', function ($q) use ($isAdmin) {
                // La mesa técnica solo trabaja con jornadas publicadas
                if (!$isAdmin) {
                    $q->whereNotNull('published_at');
                }
            })
            ->with(array_merge(Game::CALENDAR_RELATIONS, [
                'round:id,tournament_id,round_number,name',
                'round.tournament:id,name,edition',
                'sheet:id,match_id,closed_at',
            ]))
            ->orderBy('scheduled_at')
            ->get();

        return response()->json($games);
    }

    // ---------------------------------------------------------------
    // Planilla completa
    // ---------------------------------------------------------------

    public function show(Request $request, Game $game): JsonResponse
    {
        $this->authorizeGame($request, $game);

        return $this->respond($game, $request);
    }

    /** Datos generales: árbitros, mesa técnica, horas y observaciones. */
    public function update(Request $request, Game $game): JsonResponse
    {
        $this->authorizeEditing($request, $game);

        $validated = $request->validate([
            'referee_1'         => 'nullable|string|max:255',
            'referee_2'         => 'nullable|string|max:255',
            'table_official'    => 'nullable|string|max:255',
            'first_half_start'  => ['nullable', 'regex:' . self::TIME_RULE],
            'first_half_end'    => ['nullable', 'regex:' . self::TIME_RULE],
            'second_half_start' => ['nullable', 'regex:' . self::TIME_RULE],
            'second_half_end'   => ['nullable', 'regex:' . self::TIME_RULE],
            'observations'      => 'nullable|string|max:5000',
        ]);

        MatchSheet::updateOrCreate(['match_id' => $game->id], $validated);

        // Al marcar el inicio del primer tiempo, el partido pasa a "en juego"
        if (!empty($validated['first_half_start']) && in_array($game->status, ['scheduled', 'postponed'], true)) {
            $game->update(['status' => 'in_progress']);
        }

        return $this->respond($game, $request);
    }

    /** Datos de un equipo: saque, colores, faltas por tiempo, tiempos solicitados, delegado y notas. */
    public function updateTeam(Request $request, Game $game, TournamentRegistration $registration): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        $this->assertInGame($game, $registration->id);

        $validated = $request->validate([
            'kicks_off'           => 'sometimes|boolean',
            'uniform_color'       => 'sometimes|nullable|string|max:50',
            'fouls_first_half'    => 'sometimes|integer|min:0|max:99',
            'fouls_second_half'   => 'sometimes|integer|min:0|max:99',
            'timeout_first_half'  => 'sometimes|boolean',
            'timeout_second_half' => 'sometimes|boolean',
            'delegate_name'       => 'sometimes|nullable|string|max:255',
            'pending_notes'       => 'sometimes|nullable|string|max:2000',
        ]);

        DB::transaction(function () use ($game, $registration, $validated) {
            // Solo un equipo puede sacar
            if (!empty($validated['kicks_off'])) {
                MatchTeamSheet::where('match_id', $game->id)
                    ->where('registration_id', '!=', $registration->id)
                    ->update(['kicks_off' => false]);
            }

            MatchTeamSheet::updateOrCreate(
                ['match_id' => $game->id, 'registration_id' => $registration->id],
                $validated
            );
        });

        return $this->respond($game, $request);
    }

    /** Jugadores que participan por equipo: reemplaza la lista completa. */
    public function updateLineup(Request $request, Game $game, TournamentRegistration $registration): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        $this->assertInGame($game, $registration->id);

        $validated = $request->validate([
            'players'                 => 'present|array|max:30',
            'players.*.player_id'     => 'required|integer|distinct',
            'players.*.jersey_number' => 'nullable|integer|min:0|max:99',
            'players.*.is_starter'    => 'sometimes|boolean',
            'players.*.is_goalkeeper' => 'sometimes|boolean',
        ]);

        $entries = collect($validated['players']);
        $ids = $entries->pluck('player_id')->map(fn ($id) => (int) $id)->all();

        // Solo jugadores de la plantilla del equipo en este torneo
        // Los jugadores dados de baja ya no se pueden alinear
        $rosterIds = TournamentRoster::where('tournament_registration_id', $registration->id)->where('is_active', true)->pluck('player_id')->all();
        if (array_diff($ids, $rosterIds)) {
            return response()->json(['message' => 'Hay jugadores que no pertenecen a la plantilla de este equipo.'], 422);
        }

        // Un jugador no puede estar en la lista del otro equipo
        $inOtherTeam = MatchLineup::where('match_id', $game->id)
            ->where('registration_id', '!=', $registration->id)
            ->whereIn('player_id', $ids)
            ->exists();
        if ($inOtherTeam) {
            return response()->json(['message' => 'Un jugador ya está en la lista del otro equipo.'], 422);
        }

        // No se puede sacar de la lista a quien ya tiene goles o tarjetas
        $removed = MatchLineup::where('match_id', $game->id)
            ->where('registration_id', $registration->id)
            ->whereNotIn('player_id', $ids)
            ->pluck('player_id');

        if ($removed->isNotEmpty()) {
            $hasEvents = Goal::where('match_id', $game->id)->whereIn('player_id', $removed)->exists()
                || MatchSanction::where('match_id', $game->id)->whereIn('player_id', $removed)->exists();

            if ($hasEvents) {
                return response()->json(['message' => 'No puedes quitar de la lista a un jugador que tiene goles o tarjetas. Elimina primero esos registros.'], 422);
            }
        }

        DB::transaction(function () use ($game, $registration, $entries, $ids) {
            MatchLineup::where('match_id', $game->id)
                ->where('registration_id', $registration->id)
                ->whereNotIn('player_id', $ids)
                ->delete();

            foreach ($entries as $entry) {
                MatchLineup::updateOrCreate(
                    ['match_id' => $game->id, 'player_id' => (int) $entry['player_id']],
                    [
                        'registration_id' => $registration->id,
                        'jersey_number'   => $entry['jersey_number'] ?? null,
                        'is_starter'      => (bool) ($entry['is_starter'] ?? false),
                        'is_goalkeeper'   => (bool) ($entry['is_goalkeeper'] ?? false),
                    ]
                );
            }
        });

        return $this->respond($game, $request);
    }

    // ---------------------------------------------------------------
    // Goles y tarjetas
    // ---------------------------------------------------------------

    public function storeGoal(Request $request, Game $game): JsonResponse
    {
        $this->authorizeEditing($request, $game);

        $validated = $request->validate([
            'player_id' => 'required|integer',
            'half'      => 'required|integer|in:1,2',
            'minute'    => 'nullable|integer|min:0|max:99',
            'type'      => ['nullable', Rule::in(['normal', 'penalty', 'own_goal'])],
        ]);

        $teamId = $this->teamIdOfPlayer($game, (int) $validated['player_id']);
        if ($teamId === null) {
            return response()->json(['message' => 'El jugador no está en la lista de este partido.'], 422);
        }

        // team_id es el equipo del jugador; si es autogol, el gol se acredita al rival
        Goal::create([
            'match_id'  => $game->id,
            'team_id'   => $teamId,
            'player_id' => $validated['player_id'],
            'half'      => $validated['half'],
            'minute'    => $validated['minute'] ?? null,
            'type'      => $validated['type'] ?? 'normal',
        ]);

        $this->syncScore($game);

        return $this->respond($game, $request);
    }

    public function destroyGoal(Request $request, Game $game, Goal $goal): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        abort_unless((int) $goal->match_id === (int) $game->id, 404);

        $goal->delete();
        $this->syncScore($game);

        return $this->respond($game, $request);
    }

    public function storeCard(Request $request, Game $game): JsonResponse
    {
        $this->authorizeEditing($request, $game);

        $validated = $request->validate([
            'player_id' => 'required|integer',
            'card_type' => ['required', Rule::in(['yellow', 'red', 'blue'])],
            'half'      => 'required|integer|in:1,2',
            'minute'    => 'nullable|integer|min:0|max:99',
        ]);

        $teamId = $this->teamIdOfPlayer($game, (int) $validated['player_id']);
        if ($teamId === null) {
            return response()->json(['message' => 'El jugador no está en la lista de este partido.'], 422);
        }

        // La multa de la tarjeta sale de los montos del torneo; el admin puede cambiarla después
        $tournament = Tournament::find($game->round->tournament_id);
        $fine = (float) match ($validated['card_type']) {
            'yellow' => $tournament->yellow_fine,
            'red'    => $tournament->red_fine,
            default  => $tournament->blue_fine,
        };

        MatchSanction::create([
            'match_id'    => $game->id,
            'team_id'     => $teamId,
            'player_id'   => $validated['player_id'],
            'card_type'   => $validated['card_type'],
            'half'        => $validated['half'],
            'minute'      => $validated['minute'] ?? null,
            'fine_amount' => $fine,
        ]);

        return $this->respond($game, $request);
    }

    public function destroyCard(Request $request, Game $game, MatchSanction $sanction): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        abort_unless((int) $sanction->match_id === (int) $game->id, 404);

        $sanction->delete();

        return $this->respond($game, $request);
    }

    // ---------------------------------------------------------------
    // Tanda de penales (solo partidos de eliminatoria)
    // ---------------------------------------------------------------

    /** Registra el siguiente tiro de un equipo: convertido o fallado. */
    public function storePenalty(Request $request, Game $game): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        abort_unless($game->decides_winner, 422, 'Este partido no es una eliminatoria.');

        $validated = $request->validate([
            'registration_id' => 'required|integer',
            'player_id'       => 'nullable|integer',
            'scored'          => 'required|boolean',
        ]);

        $registrationId = (int) $validated['registration_id'];
        $this->assertInGame($game, $registrationId);

        if (!empty($validated['player_id'])) {
            $inLineup = MatchLineup::where('match_id', $game->id)
                ->where('registration_id', $registrationId)
                ->where('player_id', $validated['player_id'])
                ->exists();

            if (!$inLineup) {
                return response()->json(['message' => 'El jugador no está en la lista de este equipo.'], 422);
            }
        }

        if ($this->knockout->shootout($game)['decided']) {
            return response()->json(['message' => 'La tanda de penales ya está definida. Si hubo un error, deshaz el último tiro.'], 422);
        }

        MatchPenaltyKick::create([
            'match_id'        => $game->id,
            'registration_id' => $registrationId,
            'player_id'       => $validated['player_id'] ?? null,
            'sequence'        => (int) MatchPenaltyKick::where('match_id', $game->id)->where('registration_id', $registrationId)->max('sequence') + 1,
            'scored'          => $validated['scored'],
        ]);

        $this->knockout->syncPenaltyScore($game);

        return $this->respond($game, $request);
    }

    /** Deshace un tiro: solo el último de ese equipo, para no dejar huecos en la secuencia. */
    public function destroyPenalty(Request $request, Game $game, MatchPenaltyKick $kick): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        abort_unless((int) $kick->match_id === (int) $game->id, 404);

        $last = (int) MatchPenaltyKick::where('match_id', $game->id)->where('registration_id', $kick->registration_id)->max('sequence');
        if ((int) $kick->sequence !== $last) {
            return response()->json(['message' => 'Solo se puede deshacer el último tiro de cada equipo.'], 422);
        }

        $kick->delete();
        $this->knockout->syncPenaltyScore($game);

        return $this->respond($game, $request);
    }

    // ---------------------------------------------------------------
    // Arbitraje ("Canceló") y multas del equipo en este partido
    // ---------------------------------------------------------------

    /**
     * Cobra un pago a un equipo del partido (la mesa técnica o un admin): arbitraje, inscripción, multas o tarjetas.
     * Sin `concept` se asume el arbitraje de este partido, como antes.
     */
    public function storePayment(Request $request, Game $game, TournamentRegistration $registration): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        $this->assertInGame($game, $registration->id);

        $validated = $request->validate(array_merge([
            'concept'  => ['nullable', Rule::in(FinanceService::PAYABLE_CONCEPTS)],
            'match_id' => 'nullable|integer',
        ], FinanceService::lineRules()));

        $concept = $validated['concept'] ?? 'referee_fee';

        // Solo el arbitraje se ata a un partido: por defecto, este
        $matchId = null;
        if ($concept === 'referee_fee') {
            $matchId = (int) ($validated['match_id'] ?? $game->id);

            $teamPlays = Game::where('id', $matchId)
                ->where(fn ($q) => $q->where('home_registration_id', $registration->id)->orWhere('away_registration_id', $registration->id))
                ->exists();
            if (!$teamPlays) {
                return response()->json(['message' => 'El partido indicado no corresponde a este equipo.'], 422);
            }
        }

        $this->finance->registerPayment($registration, $concept, $validated['lines'], $request->user()->id, $matchId, (int) $game->id);

        return $this->respond($game, $request);
    }

    /**
     * Anula un cobro de esta planilla (queda rechazado, no se borra).
     * La mesa técnica solo puede anular lo que ella misma registró hoy; un admin, cualquiera.
     */
    public function voidPayment(Request $request, Game $game, int $payment): JsonResponse
    {
        $this->authorizeEditing($request, $game);

        $isCard = $request->query('kind') === 'card';

        $record = $isCard
            ? PlayerPayment::where('collected_match_id', $game->id)->findOrFail($payment)
            : TeamPayment::where(function ($q) use ($game) {
                $q->where('collected_match_id', $game->id)
                    ->orWhere(fn ($legacy) => $legacy->where('match_id', $game->id)->where('concept', 'referee_fee'));
            })->findOrFail($payment);

        abort_unless(
            $this->isAdmin($request) || ((int) $record->registered_by === (int) $request->user()->id && $record->payment_date?->isToday()),
            403,
            'Solo un administrador puede anular este pago.'
        );

        $record->update(['status' => 'rejected']);

        if ($isCard) {
            $this->finance->refreshSanctionPaid($record->sanction);
        }

        return $this->respond($game, $request);
    }

    /** Multa al equipo en este partido (por ejemplo, multa de balón). El monto va en dólares. */
    public function storeFine(Request $request, Game $game, TournamentRegistration $registration): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        $this->assertInGame($game, $registration->id);

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
            'amount' => 'required|numeric|gt:0|max:99999999',
            'notes'  => 'nullable|string|max:2000',
        ]);

        TeamFine::create($validated + [
            'tournament_registration_id' => $registration->id,
            'match_id'                   => $game->id,
            'created_by'                 => $request->user()->id,
        ]);

        return $this->respond($game, $request);
    }

    public function destroyFine(Request $request, Game $game, TeamFine $fine): JsonResponse
    {
        $this->authorizeEditing($request, $game);
        abort_unless((int) $fine->match_id === (int) $game->id, 404);

        $fine->delete();

        return $this->respond($game, $request);
    }

    // ---------------------------------------------------------------
    // Cierre
    // ---------------------------------------------------------------

    /** Cierra la planilla: el partido queda finalizado con el marcador de los goles registrados. */
    public function close(Request $request, Game $game): JsonResponse
    {
        $this->authorizeEditing($request, $game);

        // Una eliminatoria necesita ganador: si el marcador está empatado, deben definirlo los penales
        if ($game->decides_winner) {
            $score = $this->computeScore($game, Goal::where('match_id', $game->id)->get(['team_id', 'half', 'type']));

            if ($score['home'] === $score['away'] && !$this->knockout->shootout($game)['decided']) {
                return response()->json([
                    'message' => 'Es una eliminatoria y el partido terminó empatado: registra los penales para definir al ganador.',
                ], 422);
            }
        }

        DB::transaction(function () use ($request, $game) {
            $this->syncScore($game, 'completed');

            MatchSheet::updateOrCreate(
                ['match_id' => $game->id],
                ['closed_at' => now(), 'closed_by' => $request->user()->id]
            );
        });

        return $this->respond($game, $request);
    }

    /** Reabre una planilla cerrada (solo admin: la ruta lo exige). */
    public function reopen(Request $request, Game $game): JsonResponse
    {
        MatchSheet::where('match_id', $game->id)->update(['closed_at' => null, 'closed_by' => null]);
        $game->update(['status' => 'in_progress']);

        return $this->respond($game, $request);
    }

    // ---------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------

    private function isAdmin(Request $request): bool
    {
        return $request->user()->hasRole('admin');
    }

    /** La mesa técnica solo ve partidos de jornadas publicadas. */
    private function authorizeGame(Request $request, Game $game): void
    {
        $game->loadMissing('round');

        abort_unless($this->isAdmin($request) || $game->round->published_at, 403, 'Esta jornada aún no está publicada.');
    }

    /** Además, una planilla cerrada solo la modifica un admin. */
    private function authorizeEditing(Request $request, Game $game): void
    {
        $this->authorizeGame($request, $game);

        $closed = MatchSheet::where('match_id', $game->id)->whereNotNull('closed_at')->exists();
        abort_if($closed && !$this->isAdmin($request), 403, 'La planilla ya está cerrada. Solo un administrador puede modificarla.');
    }

    private function assertInGame(Game $game, int $registrationId): void
    {
        abort_unless(
            in_array($registrationId, [(int) $game->home_registration_id, (int) $game->away_registration_id], true),
            404
        );
    }

    /** Equipo (teams.id) del jugador según la lista de este partido; null si no está en ella. */
    private function teamIdOfPlayer(Game $game, int $playerId): ?int
    {
        $lineup = MatchLineup::where('match_id', $game->id)->where('player_id', $playerId)->first();
        if (!$lineup) {
            return null;
        }

        return (int) TournamentRegistration::where('id', $lineup->registration_id)->value('team_id');
    }

    /**
     * Marcador a partir de los goles. Un autogol suma al rival del jugador.
     * Devuelve también el parcial de cada tiempo.
     */
    private function computeScore(Game $game, $goals): array
    {
        $homeTeamId = (int) $game->homeRegistration->team_id;
        $score = [
            'home' => 0,
            'away' => 0,
            'first_half'  => ['home' => 0, 'away' => 0],
            'second_half' => ['home' => 0, 'away' => 0],
        ];

        foreach ($goals as $goal) {
            $byHomePlayer = (int) $goal->team_id === $homeTeamId;
            $creditedToHome = $byHomePlayer !== ($goal->type === 'own_goal');
            $side = $creditedToHome ? 'home' : 'away';

            $score[$side]++;

            if ((int) $goal->half === 1) {
                $score['first_half'][$side]++;
            } elseif ((int) $goal->half === 2) {
                $score['second_half'][$side]++;
            }
        }

        return $score;
    }

    /** Guarda el marcador calculado en el partido. Con $status lo cambia; si no, lo pone "en juego" al haber actividad. */
    private function syncScore(Game $game, ?string $status = null): void
    {
        $score = $this->computeScore($game, Goal::where('match_id', $game->id)->get(['team_id', 'half', 'type']));

        $updates = ['home_score' => $score['home'], 'away_score' => $score['away']];

        if ($status !== null) {
            $updates['status'] = $status;
        } elseif (in_array($game->status, ['scheduled', 'postponed'], true)) {
            $updates['status'] = 'in_progress';
        }

        $game->update($updates);
    }

    private function respond(Game $game, Request $request): JsonResponse
    {
        return response()->json($this->payload($game, $this->isAdmin($request), (int) $request->user()->id));
    }

    private function playerName($player): string
    {
        return $player ? trim($player->first_name . ' ' . $player->last_name) : 'Jugador';
    }

    private function payload(Game $game, bool $isAdmin, int $userId): array
    {
        $game = Game::with(array_merge(Game::CALENDAR_RELATIONS, [
            'round:id,tournament_id,round_number,name',
            'round.tournament:id,name,edition,referee_fee_per_match',
            'sheet',
        ]))->findOrFail($game->id);

        $sheet = $game->sheet;
        $time = fn ($value) => $value ? substr((string) $value, 0, 5) : null;

        $teamModels = Team::with('delegate:id,name,last_name')
            ->whereIn('id', [$game->homeRegistration->team_id, $game->awayRegistration->team_id])
            ->get()
            ->keyBy('id');

        $teams = [];
        foreach (['home' => $game->homeRegistration, 'away' => $game->awayRegistration] as $side => $registration) {
            $team = $registration->team;
            $delegate = $teamModels[$registration->team_id]->delegate ?? null;
            $stats = MatchTeamSheet::firstOrNew(['match_id' => $game->id, 'registration_id' => $registration->id]);

            $roster = TournamentRoster::where('tournament_registration_id', $registration->id)
                ->where('is_active', true)
                ->with('player:id,first_name,last_name')
                ->get()
                ->map(fn ($r) => [
                    'player_id'     => (int) $r->player_id,
                    'name'          => $this->playerName($r->player),
                    'jersey_number' => $r->jersey_number,
                ])
                ->sortBy('name')
                ->values();

            $lineup = MatchLineup::where('match_id', $game->id)
                ->where('registration_id', $registration->id)
                ->get()
                ->map(fn ($l) => [
                    'player_id'     => (int) $l->player_id,
                    'jersey_number' => $l->jersey_number,
                    'is_starter'    => (bool) $l->is_starter,
                    'is_goalkeeper' => (bool) $l->is_goalkeeper,
                ])
                ->values();

            $teams[] = [
                'side'             => $side,
                'registration_id'  => (int) $registration->id,
                'team'             => [
                    'id'              => (int) $team->id,
                    'name'            => $team->name,
                    'logo_url'        => $team->logo_url,
                    'logo_path'       => $team->logo_path,
                    'primary_color'   => $team->primary_color,
                    'secondary_color' => $team->secondary_color,
                ],
                'delegate_default' => $delegate ? trim($delegate->name . ' ' . $delegate->last_name) : '',
                'stats'            => [
                    'kicks_off'           => (bool) $stats->kicks_off,
                    'uniform_color'       => $stats->uniform_color,
                    'fouls_first_half'    => (int) ($stats->fouls_first_half ?? 0),
                    'fouls_second_half'   => (int) ($stats->fouls_second_half ?? 0),
                    'timeout_first_half'  => (bool) $stats->timeout_first_half,
                    'timeout_second_half' => (bool) $stats->timeout_second_half,
                    'delegate_name'       => $stats->delegate_name,
                    'pending_notes'       => $stats->pending_notes,
                ],
                'roster'           => $roster,
                'lineup'           => $lineup,
                'finance'          => $this->finance->matchFinance($game->round->tournament, $game, (int) $registration->id, $userId, $isAdmin),
            ];
        }

        $goals = Goal::with('player:id,first_name,last_name')->where('match_id', $game->id)->orderBy('id')->get();
        $cards = MatchSanction::with('player:id,first_name,last_name')->where('match_id', $game->id)->orderBy('id')->get();

        return [
            'game' => [
                'id'               => $game->id,
                'status'           => $game->status,
                'scheduled_at'     => $game->scheduled_at?->format('Y-m-d\TH:i:s'),
                'venue'            => $game->venue,
                'round_number'     => $game->round->round_number,
                'round_name'       => $game->round->name,
                'tournament_name'  => $game->round->tournament->name,
                'tournament_edition' => $game->round->tournament->edition,
                'group_name'       => $game->group?->name,
                'decides_winner'   => (bool) $game->decides_winner,
            ],
            'sheet' => [
                'referee_1'         => $sheet?->referee_1,
                'referee_2'         => $sheet?->referee_2,
                'table_official'    => $sheet?->table_official,
                'first_half_start'  => $time($sheet?->first_half_start),
                'first_half_end'    => $time($sheet?->first_half_end),
                'second_half_start' => $time($sheet?->second_half_start),
                'second_half_end'   => $time($sheet?->second_half_end),
                'observations'      => $sheet?->observations,
            ],
            'teams' => $teams,
            'goals' => $goals->map(fn ($g) => [
                'id'          => $g->id,
                'team_id'     => (int) $g->team_id,
                'player_id'   => (int) $g->player_id,
                'player_name' => $this->playerName($g->player),
                'half'        => $g->half !== null ? (int) $g->half : null,
                'minute'      => $g->minute !== null ? (int) $g->minute : null,
                'type'        => $g->type,
            ])->values(),
            'cards' => $cards->map(fn ($c) => [
                'id'          => $c->id,
                'team_id'     => (int) $c->team_id,
                'player_id'   => (int) $c->player_id,
                'player_name' => $this->playerName($c->player),
                'half'        => $c->half !== null ? (int) $c->half : null,
                'minute'      => $c->minute !== null ? (int) $c->minute : null,
                'card_type'   => $c->card_type,
            ])->values(),
            'score'      => $this->computeScore($game, $goals),
            'penalties'  => $game->decides_winner ? $this->knockout->penaltyPayload($game) : null,
            'closed'     => (bool) $sheet?->closed_at,
            'can_reopen' => $isAdmin,
        ];
    }
}