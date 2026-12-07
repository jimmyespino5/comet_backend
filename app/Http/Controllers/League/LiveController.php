<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Goal;
use App\Models\MatchLineup;
use App\Models\MatchPenaltyKick;
use App\Models\MatchSanction;
use App\Models\MatchTeamSheet;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Services\KnockoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Partidos en vivo y crónica de un partido, para que los delegados los sigan sin recargar la página.
 * Solo se muestra información pública del juego: nunca pagos, multas, árbitros ni observaciones de la mesa técnica.
 * Las respuestas se guardan unos segundos en caché para que muchos delegados consultando a la vez no pesen.
 */
class LiveController extends Controller
{
    private const CACHE_SECONDS = 5;

    public function __construct(private KnockoutService $knockout)
    {
    }

    /** Partidos en juego del torneo (resumen liviano para actualizar el calendario). */
    public function live(Request $request, Tournament $tournament): JsonResponse
    {
        $this->authorizeTournament($request, $tournament->id);

        $games = Cache::remember("live:tournament:{$tournament->id}", self::CACHE_SECONDS, function () use ($tournament) {
            return Game::whereHas('round', fn ($q) => $q->where('tournament_id', $tournament->id)->whereNotNull('published_at'))
                ->where('status', 'in_progress')
                ->with(array_merge(Game::CALENDAR_RELATIONS, ['sheet', 'round:id,tournament_id,round_number,name']))
                ->orderBy('scheduled_at')
                ->get()
                ->map(fn (Game $game) => [
                    'id'             => (int) $game->id,
                    'status'         => $game->status,
                    'home_score'     => (int) $game->home_score,
                    'away_score'     => (int) $game->away_score,
                    'home_penalties' => $game->home_penalties !== null ? (int) $game->home_penalties : null,
                    'away_penalties' => $game->away_penalties !== null ? (int) $game->away_penalties : null,
                    'decides_winner' => (bool) $game->decides_winner,
                    'phase'          => $this->phase($game),
                    'round_name'     => $game->round->name ?: 'Jornada ' . $game->round->round_number,
                    'scheduled_at'   => $game->scheduled_at?->format('Y-m-d\TH:i:s'),
                    'venue'          => $game->venue,
                    'home_team'      => $this->teamInfo($game->homeRegistration->team),
                    'away_team'      => $this->teamInfo($game->awayRegistration->team),
                ])
                ->values()
                ->all();
        });

        return response()->json(['games' => $games, 'generated_at' => now()->toIso8601String()]);
    }

    /** Crónica completa de un partido. */
    public function chronicle(Request $request, Game $game): JsonResponse
    {
        $game->loadMissing('round');
        $this->authorizeTournament($request, (int) $game->round->tournament_id);

        // Quien no es admin solo ve partidos de jornadas ya publicadas
        abort_unless($game->round->published_at || $request->user()->hasRole('admin'), 403, 'Esta jornada aún no está publicada.');

        $data = Cache::remember("chronicle:game:{$game->id}", self::CACHE_SECONDS, fn () => $this->buildChronicle((int) $game->id));

        return response()->json($data);
    }

    // ---------------------------------------------------------------
    // Construcción de la crónica
    // ---------------------------------------------------------------

    private function buildChronicle(int $gameId): array
    {
        $game = Game::with(array_merge(Game::CALENDAR_RELATIONS, [
            'round:id,tournament_id,round_number,name',
            'round.tournament:id,name,edition',
            'sheet',
        ]))->findOrFail($gameId);

        $home = $game->homeRegistration;
        $away = $game->awayRegistration;
        $sheet = $game->sheet;
        $time = fn ($value) => $value ? substr((string) $value, 0, 5) : null;

        $teamName = [(int) $home->team_id => $home->team->name, (int) $away->team_id => $away->team->name];
        $sideOfTeam = [(int) $home->team_id => 'home', (int) $away->team_id => 'away'];

        $goals = Goal::with('player:id,first_name,last_name')->where('match_id', $game->id)->orderBy('id')->get();
        $cards = MatchSanction::with('player:id,first_name,last_name')->where('match_id', $game->id)->orderBy('id')->get();
        $kicks = $game->decides_winner
            ? MatchPenaltyKick::with('player:id,first_name,last_name')->where('match_id', $game->id)->orderBy('id')->get()
            : collect();

        // ---- Cronología: marcadores de tiempo, goles, tarjetas y penales, en orden ----
        $events = [];
        $marker = fn (string $type, array $sort, ?string $at) => [
            'key' => $type, 'type' => $type, 'half' => null, 'minute' => null, 'time' => $at, 'sort' => $sort,
        ];

        if ($sheet?->first_half_start) {
            $events[] = $marker('kickoff', [1, -1, 0], $time($sheet->first_half_start));
        }
        if ($sheet?->first_half_end) {
            $events[] = $marker('half_time', [1, 1000, 0], $time($sheet->first_half_end));
        }
        if ($sheet?->second_half_start) {
            $events[] = $marker('second_half', [2, -1, 0], $time($sheet->second_half_start));
        }
        if ($sheet?->second_half_end) {
            $events[] = $marker('full_time', [2, 1000, 0], $time($sheet->second_half_end));
        }

        foreach ($goals as $goal) {
            $half = $goal->half !== null ? (int) $goal->half : null;
            $minute = $goal->minute !== null ? (int) $goal->minute : null;

            $events[] = [
                'key'         => 'goal-' . $goal->id,
                'type'        => 'goal',
                'half'        => $half,
                'minute'      => $minute,
                'side'        => $sideOfTeam[(int) $goal->team_id] ?? null,
                'team_name'   => $teamName[(int) $goal->team_id] ?? '',
                'player_name' => $this->playerName($goal->player),
                'detail'      => $goal->type,
                '_goal'       => $goal,
                'sort'        => [$half ?? 3, $minute ?? 500, (int) $goal->id],
            ];
        }

        foreach ($cards as $card) {
            $half = $card->half !== null ? (int) $card->half : null;
            $minute = $card->minute !== null ? (int) $card->minute : null;

            $events[] = [
                'key'         => 'card-' . $card->id,
                'type'        => 'card',
                'half'        => $half,
                'minute'      => $minute,
                'side'        => $sideOfTeam[(int) $card->team_id] ?? null,
                'team_name'   => $teamName[(int) $card->team_id] ?? '',
                'player_name' => $this->playerName($card->player),
                'detail'      => $card->card_type,
                'sort'        => [$half ?? 3, $minute ?? 500, (int) $card->id],
            ];
        }

        if ($kicks->isNotEmpty()) {
            $events[] = $marker('penalties_start', [4, 0, 0], null);
        }
        foreach ($kicks as $kick) {
            $kickTeamId = (int) $kick->registration_id === (int) $home->id ? (int) $home->team_id : (int) $away->team_id;
            $events[] = [
                'key'         => 'kick-' . $kick->id,
                'type'        => 'penalty_kick',
                'half'        => null,
                'minute'      => null,
                'side'        => $sideOfTeam[$kickTeamId] ?? null,
                'team_name'   => $teamName[$kickTeamId] ?? '',
                'player_name' => $this->playerName($kick->player, null),
                'scored'      => (bool) $kick->scored,
                'sort'        => [5, (int) $kick->id, 0],
            ];
        }

        usort($events, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        // Marcador después de cada gol
        $running = ['home' => 0, 'away' => 0];
        foreach ($events as $index => $event) {
            if ($event['type'] === 'goal') {
                $goal = $event['_goal'];
                $byHome = ($sideOfTeam[(int) $goal->team_id] ?? null) === 'home';
                $creditedToHome = $byHome !== ($goal->type === 'own_goal');
                $running[$creditedToHome ? 'home' : 'away']++;
                $events[$index]['score_after'] = $running;
            }
            unset($events[$index]['_goal'], $events[$index]['sort']);
        }

        // ---- Marcador y parciales ----
        $score = ['home' => $running['home'], 'away' => $running['away'], 'first_half' => ['home' => 0, 'away' => 0], 'second_half' => ['home' => 0, 'away' => 0]];
        foreach ($goals as $goal) {
            $byHome = ($sideOfTeam[(int) $goal->team_id] ?? null) === 'home';
            $side = ($byHome !== ($goal->type === 'own_goal')) ? 'home' : 'away';
            if ((int) $goal->half === 1) {
                $score['first_half'][$side]++;
            } elseif ((int) $goal->half === 2) {
                $score['second_half'][$side]++;
            }
        }

        // ---- Equipos: faltas, tiempos solicitados y alineaciones ----
        $teamSheets = MatchTeamSheet::where('match_id', $game->id)->get()->keyBy('registration_id');
        $lineups = MatchLineup::with('player:id,first_name,last_name')->where('match_id', $game->id)->get()->groupBy('registration_id');

        $teams = [];
        foreach (['home' => $home, 'away' => $away] as $side => $registration) {
            $stats = $teamSheets->get($registration->id);

            $lineup = ($lineups->get($registration->id) ?? collect())
                ->map(fn ($l) => [
                    'player_id'     => (int) $l->player_id,
                    'name'          => $this->playerName($l->player),
                    'jersey_number' => $l->jersey_number,
                    'is_starter'    => (bool) $l->is_starter,
                    'is_goalkeeper' => (bool) $l->is_goalkeeper,
                ])
                ->sort(fn ($a, $b) => [!$a['is_starter'], $a['jersey_number'] ?? 999] <=> [!$b['is_starter'], $b['jersey_number'] ?? 999])
                ->values()
                ->all();

            $teams[] = [
                'side'            => $side,
                'registration_id' => (int) $registration->id,
                'team'            => $this->teamInfo($registration->team),
                'stats'           => [
                    'fouls_first_half'    => (int) ($stats->fouls_first_half ?? 0),
                    'fouls_second_half'   => (int) ($stats->fouls_second_half ?? 0),
                    'timeout_first_half'  => (bool) ($stats->timeout_first_half ?? false),
                    'timeout_second_half' => (bool) ($stats->timeout_second_half ?? false),
                    'kicks_off'           => (bool) ($stats->kicks_off ?? false),
                    'uniform_color'       => $stats->uniform_color ?? null,
                ],
                'lineup'          => $lineup,
            ];
        }

        return [
            'game' => [
                'id'                 => (int) $game->id,
                'status'             => $game->status,
                'scheduled_at'       => $game->scheduled_at?->format('Y-m-d\TH:i:s'),
                'venue'              => $game->venue,
                'round_name'         => $game->round->name ?: 'Jornada ' . $game->round->round_number,
                'tournament_name'    => $game->round->tournament->name,
                'tournament_edition' => $game->round->tournament->edition,
                'group_name'         => $game->group?->name,
                'decides_winner'     => (bool) $game->decides_winner,
            ],
            'phase'        => $this->phase($game),
            'score'        => $score,
            'penalties'    => $kicks->isNotEmpty() ? $this->shootoutSummary($game) : null,
            'teams'        => $teams,
            'events'       => array_values($events),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function shootoutSummary(Game $game): array
    {
        $state = $this->knockout->shootout($game);

        return [
            'home'                   => $state['home'],
            'away'                   => $state['away'],
            'decided'                => $state['decided'],
            'winner_registration_id' => $state['winner_registration_id'],
        ];
    }

    // ---------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------

    /** En qué momento está el partido, según el estado y las horas anotadas en la planilla. */
    private function phase(Game $game): string
    {
        $sheet = $game->sheet;

        if ($game->status === 'completed' || $sheet?->second_half_end) {
            return 'finished';
        }
        if ($sheet?->second_half_start) {
            return 'second_half';
        }
        if ($sheet?->first_half_end) {
            return 'half_time';
        }
        if ($sheet?->first_half_start || $game->status === 'in_progress') {
            return 'first_half';
        }

        return 'not_started';
    }

    private function teamInfo($team): array
    {
        return [
            'id'              => (int) $team->id,
            'name'            => $team->name,
            'logo_url'        => $team->logo_url,
            'logo_path'       => $team->logo_path,
            'primary_color'   => $team->primary_color,
            'secondary_color' => $team->secondary_color ?? null,
        ];
    }

    private function playerName($player, ?string $fallback = 'Jugador'): ?string
    {
        return $player ? trim($player->first_name . ' ' . $player->last_name) : $fallback;
    }

    /** Admin y mesa técnica ven todo; un delegado solo los torneos donde está inscrito. */
    private function authorizeTournament(Request $request, int $tournamentId): void
    {
        $user = $request->user();

        if ($user->hasAnyRole(['admin', 'table_staff'])) {
            return;
        }

        $enrolled = TournamentRegistration::where('tournament_id', $tournamentId)
            ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
            ->exists();

        abort_unless($enrolled, 403, 'No estás inscrito en este torneo.');
    }
}