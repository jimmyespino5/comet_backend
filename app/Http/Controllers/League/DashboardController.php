<?php

namespace App\Http\Controllers\League;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Tournament;
use App\Services\FinanceService;
use App\Services\StandingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Resumen general del torneo para la pantalla de inicio.
 *  - Admin: panorama de todo el torneo, incluidas las deudas y las alertas de gestión.
 *  - Delegado: el torneo (público) más el estado de sus propios equipos.
 * Se guarda unos segundos en caché porque junta varios cálculos.
 */
class DashboardController extends Controller
{
    private const CACHE_SECONDS = 20;

    public function __construct(private StandingsService $standings, private FinanceService $finance)
    {
    }

    public function show(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->hasRole('admin');

        $mine = $tournament->registrations()
            ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (!$isAdmin && empty($mine)) {
            return response()->json(['message' => 'No estás inscrito en este torneo.'], 403);
        }

        $key = 'dashboard:' . $tournament->id . ':' . ($isAdmin ? 'admin' : 'user' . $user->id);
        $data = Cache::remember($key, self::CACHE_SECONDS, fn () => $this->build($tournament, $isAdmin, (int) $user->id, $mine));

        return response()->json($data);
    }

    private function build(Tournament $tournament, bool $isAdmin, int $userId, array $mine): array
    {
        // Partidos de jornadas publicadas: lo único que ven los delegados
        $published = fn () => Game::whereHas('round', fn ($q) => $q->where('tournament_id', $tournament->id)->whereNotNull('published_at'));
        $with = array_merge(Game::CALENDAR_RELATIONS, ['round:id,tournament_id,round_number,name']);

        // ---- Cifras deportivas ----
        $gamesTotal = $published()->count();
        $gamesPlayed = $published()->where('status', 'completed')->count();
        $goals = (int) $published()->where('status', 'completed')->sum(DB::raw('home_score + away_score'));
        $roundsPublished = $tournament->rounds()->whereNotNull('published_at')->count();
        $roundsTotal = $isAdmin ? $tournament->rounds()->count() : $roundsPublished;

        // Jornada actual: la primera publicada con partidos pendientes; si todas terminaron, la última
        $currentRound = $tournament->rounds()
            ->whereNotNull('published_at')
            ->whereHas('games', fn ($q) => $q->where('status', '!=', 'completed'))
            ->orderBy('round_number')
            ->first(['id', 'round_number', 'name'])
            ?? $tournament->rounds()->whereNotNull('published_at')->orderByDesc('round_number')->first(['id', 'round_number', 'name']);

        $standings = $this->standings->build($tournament);
        $statements = $this->finance->statements($tournament, $isAdmin ? null : $userId);

        // ---- Partidos ----
        $live = $published()->where('status', 'in_progress')->with($with)->orderBy('scheduled_at')->get()
            ->map(fn ($game) => $this->gameRow($game, $mine))->values()->all();

        // Próximos: los de hoy en adelante, más los programados con fecha ya pasada que siguen sin jugarse
        // (no deben desaparecer: son justo los que hay que registrar o reprogramar)
        $startOfToday = now()->startOfDay();

        $overdueGames = $published()->where('status', 'scheduled')->where('scheduled_at', '<', $startOfToday)
            ->with($with)->orderByDesc('scheduled_at')->limit(3)->get()->reverse()->values();

        $upcomingGames = $published()->where('status', 'scheduled')->where('scheduled_at', '>=', $startOfToday)
            ->with($with)->orderBy('scheduled_at')->limit(5)->get();

        $upcoming = $overdueGames->concat($upcomingGames)->take(6)
            ->map(fn ($game) => $this->gameRow($game, $mine))->values()->all();

        $recent = $published()->where('status', 'completed')->with($with)->orderByDesc('scheduled_at')->limit(5)->get()
            ->map(fn ($game) => $this->gameRow($game, $mine))->values()->all();

        // ---- Tablas: los primeros de cada grupo ----
        $standingsPreview = array_map(fn ($table) => [
            'group_name' => $table['group']['name'] ?? null,
            'is_final'   => $table['is_final'],
            'rows'       => array_map(fn ($row) => [
                'registration_id' => $row['registration_id'],
                'position'        => $row['position'],
                'team'            => $this->teamInfo($row['team']),
                'played'          => $row['played'],
                'points'          => $row['points'],
                'gd'              => $row['gd'],
                'qualification'   => $row['qualification'],
                'tied'            => $row['tied'],
            ], array_slice($table['rows'], 0, 4)),
        ], $standings['tables']);

        $tieGroups = [];
        foreach ($standings['tables'] as $table) {
            foreach ($table['rows'] as $row) {
                if ($row['tie_group'] !== null) {
                    $tieGroups[$row['tie_group']] = true;
                }
            }
        }

        // ---- Deudas ----
        $totalDue = round((float) collect($statements)->sum('total_due'), 2);
        $pendingVerification = round((float) collect($statements)->sum('pending_verification'), 2);
        $teamsWithDebt = collect($statements)->filter(fn ($s) => $s['total_due'] > 0.005)->count();

        $debtors = $isAdmin
            ? collect($statements)->filter(fn ($s) => $s['total_due'] > 0.005)->sortByDesc('total_due')->take(5)
                ->map(fn ($s) => ['registration_id' => $s['registration_id'], 'team' => $this->teamInfo($s['team']), 'total_due' => $s['total_due']])
                ->values()->all()
            : [];

        // ---- Equipos del delegado ----
        $myTeams = [];
        if (!$isAdmin) {
            foreach ($statements as $statement) {
                $registrationId = $statement['registration_id'];
                $standing = null;
                $groupName = null;

                foreach ($standings['tables'] as $table) {
                    foreach ($table['rows'] as $row) {
                        if ($row['registration_id'] === $registrationId) {
                            $standing = $row;
                            $groupName = $table['group']['name'] ?? null;
                        }
                    }
                }

                $next = $published()->where('status', 'scheduled')
                    ->where(fn ($q) => $q->where('home_registration_id', $registrationId)->orWhere('away_registration_id', $registrationId))
                    ->with($with)->orderBy('scheduled_at')->first();

                $myTeams[] = [
                    'registration_id' => $registrationId,
                    'team'            => $this->teamInfo($statement['team']),
                    'group_name'      => $groupName,
                    'position'        => $standing['position'] ?? null,
                    'played'          => $standing['played'] ?? 0,
                    'points'          => $standing['points'] ?? 0,
                    'qualification'   => $standing['qualification'] ?? null,
                    'total_due'       => $statement['total_due'],
                    'next_game'       => $next ? $this->gameRow($next, $mine) : null,
                ];
            }
        }

        // ---- Avisos ----
        $alerts = [];
        if ($isAdmin) {
            $drafts = $tournament->rounds()->whereNull('published_at')->whereHas('games')->count();
            if ($drafts > 0) {
                $alerts[] = ['level' => 'info', 'tab' => 'matches', 'message' => $drafts === 1 ? 'Hay 1 jornada en borrador lista para publicar.' : "Hay {$drafts} jornadas en borrador listas para publicar."];
            }
            if (count($tieGroups) > 0) {
                $alerts[] = ['level' => 'warning', 'tab' => 'standings', 'message' => count($tieGroups) === 1 ? 'Hay un empate en las tablas que las reglas no resuelven.' : 'Hay ' . count($tieGroups) . ' empates en las tablas que las reglas no resuelven.'];
            }
            $paused = $published()->whereIn('status', ['suspended', 'postponed'])->count();
            if ($paused > 0) {
                $alerts[] = ['level' => 'warning', 'tab' => 'matches', 'message' => $paused === 1 ? 'Hay 1 partido suspendido o aplazado por reprogramar.' : "Hay {$paused} partidos suspendidos o aplazados por reprogramar."];
            }
            $overdue = $published()->where('status', 'scheduled')->where('scheduled_at', '<', $startOfToday)->count();
            if ($overdue > 0) {
                $alerts[] = ['level' => 'warning', 'tab' => 'matches', 'message' => $overdue === 1 ? 'Hay 1 partido con fecha vencida y sin resultado: regístralo o reprográmalo.' : "Hay {$overdue} partidos con fecha vencida y sin resultado: regístralos o reprográmalos."];
            }
            if ($pendingVerification > 0.005) {
                $alerts[] = ['level' => 'info', 'tab' => 'finances', 'message' => 'Hay pagos por verificar por $' . number_format($pendingVerification, 2) . '.'];
            }
        } else {
            if (collect($live)->contains(fn ($game) => $game['is_mine'])) {
                $alerts[] = ['level' => 'info', 'tab' => 'matches', 'message' => 'Tu equipo está jugando ahora mismo.'];
            }
            if ($totalDue > 0.005) {
                $alerts[] = ['level' => 'warning', 'tab' => 'finances', 'message' => 'Tienes un saldo pendiente de $' . number_format($totalDue, 2) . '.'];
            }
        }

        return [
            'tournament' => ['id' => (int) $tournament->id, 'name' => $tournament->name, 'edition' => $tournament->edition, 'status' => $tournament->status],
            'is_admin'   => $isAdmin,
            'kpis'       => [
                'teams'                => $tournament->registrations()->count(),
                'games_played'         => $gamesPlayed,
                'games_total'          => $gamesTotal,
                'goals'                => $goals,
                'goals_per_game'       => $gamesPlayed > 0 ? round($goals / $gamesPlayed, 2) : null,
                'rounds_published'     => $roundsPublished,
                'rounds_total'         => $roundsTotal,
                'current_round'        => $currentRound ? ($currentRound->name ?: 'Jornada ' . $currentRound->round_number) : null,
                'total_due'            => $totalDue,
                'teams_with_debt'      => $teamsWithDebt,
                'pending_verification' => $pendingVerification,
            ],
            'alerts'            => $alerts,
            'live'              => $live,
            'upcoming'          => $upcoming,
            'recent'            => $recent,
            'standings_preview' => $standingsPreview,
            'top_scorers'       => $this->standings->scorers($tournament, 5),
            'debtors'           => $debtors,
            'my_teams'          => $myTeams,
            'generated_at'      => now()->toIso8601String(),
        ];
    }

    private function gameRow(Game $game, array $mine): array
    {
        return [
            'id'             => (int) $game->id,
            'status'         => $game->status,
            'scheduled_at'   => $game->scheduled_at?->format('Y-m-d\TH:i:s'),
            'venue'          => $game->venue,
            'round_name'     => $game->round->name ?: 'Jornada ' . $game->round->round_number,
            'decides_winner' => (bool) $game->decides_winner,
            'home_score'     => (int) $game->home_score,
            'away_score'     => (int) $game->away_score,
            'home_penalties' => $game->home_penalties !== null ? (int) $game->home_penalties : null,
            'away_penalties' => $game->away_penalties !== null ? (int) $game->away_penalties : null,
            'home_team'      => $this->teamInfo($game->homeRegistration->team),
            'away_team'      => $this->teamInfo($game->awayRegistration->team),
            'is_mine'        => in_array((int) $game->home_registration_id, $mine, true) || in_array((int) $game->away_registration_id, $mine, true),
            // Programado pero con una fecha anterior a hoy: sigue pendiente de jugarse o reprogramarse
            'is_overdue'     => $game->status === 'scheduled' && $game->scheduled_at !== null && $game->scheduled_at->lt(now()->startOfDay()),
        ];
    }

    /** Datos públicos de un equipo (acepta el modelo o el arreglo que arman los servicios). */
    private function teamInfo($team): array
    {
        $get = fn (string $key) => is_array($team) ? ($team[$key] ?? null) : ($team->{$key} ?? null);

        return [
            'id'            => (int) $get('id'),
            'name'          => (string) $get('name'),
            'logo_url'      => $get('logo_url'),
            'logo_path'     => $get('logo_path'),
            'primary_color' => $get('primary_color'),
        ];
    }
}