<?php

namespace App\Services;

use App\Models\Game;
use App\Models\MatchPenaltyKick;
use App\Models\Round;
use App\Models\RoundBye;
use App\Models\Tournament;

/**
 * Fase final (eliminatorias):
 *  - propone los cruces a partir de los equipos clasificados (o de los ganadores de la ronda anterior)
 *  - calcula el ganador de cada partido, usando la tanda de penales si terminó empatado
 *
 * Las propuestas son solo una sugerencia: el admin las revisa y las ajusta antes de crear la ronda.
 */
class KnockoutService
{
    public const METHODS = ['seeded', 'cross_groups'];

    /** Tiros de la serie inicial de penales por equipo. */
    private const SHOOTOUT_ROUND = 5;

    public function __construct(private StandingsService $standings)
    {
    }

    // ---------------------------------------------------------------
    // Penales y ganador
    // ---------------------------------------------------------------

    /**
     * Estado de la tanda de penales: goles de cada equipo, tiros hechos y si ya hay ganador.
     * Reglas: serie de 5 tiros por equipo (termina antes si uno ya no puede ser alcanzado)
     * y, si siguen igualados, muerte súbita: gana quien convierta más tras tirar los dos el mismo número de veces.
     */
    public function shootout(Game $game): array
    {
        $kicks = MatchPenaltyKick::where('match_id', $game->id)->get(['registration_id', 'scored']);

        $homeId = (int) $game->home_registration_id;
        $awayId = (int) $game->away_registration_id;

        $homeKicks = $kicks->filter(fn ($k) => (int) $k->registration_id === $homeId);
        $awayKicks = $kicks->filter(fn ($k) => (int) $k->registration_id === $awayId);

        $homeTaken = $homeKicks->count();
        $awayTaken = $awayKicks->count();
        $homeGoals = $homeKicks->filter(fn ($k) => $k->scored)->count();
        $awayGoals = $awayKicks->filter(fn ($k) => $k->scored)->count();

        $winner = null;

        // Dentro de los primeros 5 tiros: gana quien ya no puede ser alcanzado
        if ($homeTaken <= self::SHOOTOUT_ROUND && $awayTaken <= self::SHOOTOUT_ROUND) {
            if ($homeGoals > $awayGoals + (self::SHOOTOUT_ROUND - $awayTaken)) {
                $winner = $homeId;
            } elseif ($awayGoals > $homeGoals + (self::SHOOTOUT_ROUND - $homeTaken)) {
                $winner = $awayId;
            }
        }

        // Tras la serie de 5 (o en muerte súbita): mismos tiros y distinta cantidad de goles
        if ($winner === null && $homeTaken === $awayTaken && $homeTaken >= self::SHOOTOUT_ROUND && $homeGoals !== $awayGoals) {
            $winner = $homeGoals > $awayGoals ? $homeId : $awayId;
        }

        return [
            'home'                   => $homeGoals,
            'away'                   => $awayGoals,
            'home_kicks'             => $homeTaken,
            'away_kicks'             => $awayTaken,
            'decided'                => $winner !== null,
            'winner_registration_id' => $winner,
        ];
    }

    /** Detalle de la tanda para la planilla: estado y lista de tiros. */
    public function penaltyPayload(Game $game): array
    {
        $kicks = MatchPenaltyKick::with('player:id,first_name,last_name')
            ->where('match_id', $game->id)
            ->orderBy('registration_id')
            ->orderBy('sequence')
            ->get();

        return $this->shootout($game) + [
            'kicks' => $kicks->map(fn ($k) => [
                'id'              => (int) $k->id,
                'registration_id' => (int) $k->registration_id,
                'player_id'       => $k->player_id ? (int) $k->player_id : null,
                'player_name'     => $k->player ? trim($k->player->first_name . ' ' . $k->player->last_name) : null,
                'sequence'        => (int) $k->sequence,
                'scored'          => (bool) $k->scored,
            ])->values()->all(),
        ];
    }

    /** Guarda en el partido el resultado de los penales (o lo limpia si no hay tiros). */
    public function syncPenaltyScore(Game $game): void
    {
        $state = $this->shootout($game);
        $hasKicks = ($state['home_kicks'] + $state['away_kicks']) > 0;

        $game->update([
            'home_penalties' => $hasKicks ? $state['home'] : null,
            'away_penalties' => $hasKicks ? $state['away'] : null,
        ]);
    }

    /** Inscripción ganadora de un partido finalizado; null si aún no hay ganador. */
    public function winnerId(Game $game): ?int
    {
        if ($game->status !== 'completed') {
            return null;
        }

        $home = (int) $game->home_score;
        $away = (int) $game->away_score;

        if ($home !== $away) {
            return $home > $away ? (int) $game->home_registration_id : (int) $game->away_registration_id;
        }

        return $game->decides_winner ? $this->shootout($game)['winner_registration_id'] : null;
    }

    // ---------------------------------------------------------------
    // Propuesta de cruces
    // ---------------------------------------------------------------

    public function suggest(Tournament $tournament, string $source, ?int $roundId = null, ?string $method = null): array
    {
        return match ($source) {
            'round'       => $this->suggestFromRound($tournament, (int) $roundId),
            'third_place' => $this->suggestThirdPlace($tournament, (int) $roundId),
            default       => $this->suggestFromGroups($tournament, $method),
        };
    }

    /** Equipos clasificados, ordenados por siembra: primero los de mejor posición en su grupo. */
    public function qualified(Tournament $tournament): array
    {
        $data = $this->standings->build($tournament);
        $teams = [];
        $hasTies = false;

        foreach ($data['tables'] as $table) {
            foreach ($table['rows'] as $row) {
                if (!in_array($row['qualification'], ['qualified', 'wildcard'], true)) {
                    continue;
                }

                $hasTies = $hasTies || $row['tied'];
                $teams[] = [
                    'registration_id' => (int) $row['registration_id'],
                    'team'            => $row['team'],
                    'group_id'        => $table['group']['id'] ?? null,
                    'group_name'      => $table['group']['name'] ?? null,
                    'position'        => (int) $row['position'],
                    'points'          => (int) $row['points'],
                    'gd'              => (int) $row['gd'],
                    'gf'              => (int) $row['gf'],
                ];
            }
        }

        // Siembra: posición en el grupo, luego puntos, diferencia de goles y goles a favor
        usort($teams, fn ($a, $b) => [$a['position'], -$a['points'], -$a['gd'], -$a['gf'], $a['team']['name']]
            <=> [$b['position'], -$b['points'], -$b['gd'], -$b['gf'], $b['team']['name']]);

        foreach ($teams as $index => $team) {
            $teams[$index]['seed'] = $index + 1;
        }

        return [
            'teams'       => $teams,
            'provisional' => collect($data['tables'])->contains(fn ($t) => !$t['is_final']),
            'has_ties'    => $hasTies,
            'groups'      => collect($data['tables'])->filter(fn ($t) => $t['group'] !== null)->count(),
            'advance'     => $data['tournament']['advance_per_group'],
            'wildcards'   => $data['wildcards'] ? $data['tournament']['wildcard_count'] : 0,
        ];
    }

    private function suggestFromGroups(Tournament $tournament, ?string $method): array
    {
        $alreadyStarted = Game::whereHas('round', fn ($q) => $q->where('tournament_id', $tournament->id))
            ->where('decides_winner', true)
            ->exists();

        if ($alreadyStarted) {
            return $this->notReady('La primera ronda de la fase final ya fue creada. Para continuar, arma la siguiente fase desde sus ganadores.');
        }

        $q = $this->qualified($tournament);
        $teams = $q['teams'];
        $count = count($teams);

        if ($count < 2) {
            return $this->notReady('Se necesitan al menos 2 equipos clasificados.');
        }

        $messages = [];
        if ($q['provisional']) {
            $messages[] = 'La fase de grupos aún no termina: los clasificados son provisionales.';
        }
        if ($q['has_ties']) {
            $messages[] = 'Hay empates sin resolver que afectan la clasificación. Defínelos en las tablas antes de crear los cruces.';
        }

        // El cruce 1.º de un grupo contra 2.º de otro solo aplica con 2 clasificados por grupo, sin comodines
        $canCross = $q['advance'] === 2
            && $q['wildcards'] === 0
            && $q['groups'] >= 2
            && $count === 2 * $q['groups']
            && ($count & ($count - 1)) === 0;

        $methods = $canCross ? ['cross_groups', 'seeded'] : ['seeded'];
        $method = in_array($method, $methods, true) ? $method : $methods[0];

        $bySeed = [];
        foreach ($teams as $team) {
            $bySeed[$team['seed']] = $team;
        }

        $pairs = [];
        $byes = [];

        if ($method === 'cross_groups') {
            $byGroup = [];
            foreach ($teams as $team) {
                $byGroup[$team['group_id']][$team['position']] = $team;
            }
            $groupIds = array_keys($byGroup);
            usort($groupIds, fn ($a, $b) => strcmp($byGroup[$a][1]['group_name'], $byGroup[$b][1]['group_name']));

            // 1.º de A contra 2.º de B y 1.º de B contra 2.º de A; los grupos A y B no se vuelven a ver hasta la final
            $first = [];
            $second = [];
            for ($i = 0; $i + 1 < count($groupIds); $i += 2) {
                $a = $groupIds[$i];
                $b = $groupIds[$i + 1];
                $first[] = [$byGroup[$a][1], $byGroup[$b][2]];
                $second[] = [$byGroup[$b][1], $byGroup[$a][2]];
            }
            foreach (array_merge($first, $second) as $slot => [$home, $away]) {
                $pairs[] = $this->pair($slot, $home, $away);
            }
        } else {
            $size = $this->nextPowerOfTwo($count);
            $order = $this->bracketOrder($size);

            for ($slot = 0; $slot < $size / 2; $slot++) {
                $topSeed = $order[2 * $slot];
                $lowSeed = $order[2 * $slot + 1];

                if ($lowSeed > $count) {
                    // Sin rival: el equipo pasa directo a la siguiente ronda
                    $byes[] = ['slot' => $slot, 'registration_id' => $bySeed[$topSeed]['registration_id']];
                } else {
                    $pairs[] = $this->pair($slot, $bySeed[$topSeed], $bySeed[$lowSeed]);
                }
            }
        }

        return $this->result(true, [
            'messages'   => $messages,
            'methods'    => $methods,
            'method'     => $method,
            'round_name' => $this->stageName($this->nextPowerOfTwo($count)),
            'pool'       => array_map(fn ($t) => $this->poolEntry($t), $teams),
            'pairs'      => $pairs,
            'byes'       => $byes,
        ]);
    }

    private function suggestFromRound(Tournament $tournament, int $roundId): array
    {
        $round = Round::where('tournament_id', $tournament->id)->find($roundId);
        if (!$round) {
            return $this->notReady('La ronda indicada no existe en este torneo.');
        }

        $games = Game::where('round_id', $round->id)->where('decides_winner', true)->where('is_third_place', false)->orderBy('id')->get();
        if ($games->isEmpty()) {
            return $this->notReady('Esa ronda no es una ronda de eliminatoria.');
        }

        $laterExists = Round::where('tournament_id', $tournament->id)
            ->where('round_number', '>', $round->round_number)
            ->whereHas('games', fn ($q) => $q->where('decides_winner', true)->where('is_third_place', false))
            ->exists();
        if ($laterExists) {
            return $this->notReady('Ya existe una ronda posterior a esta.');
        }

        $registrations = $tournament->registrations()
            ->with('team:id,name,logo_path,primary_color,secondary_color')
            ->get()
            ->keyBy('id');
        $teamOf = fn (int $registrationId) => $this->registrationTeam($registrations->get($registrationId));

        // Todos los partidos deben tener ganador (los empatados necesitan sus penales)
        $pending = [];
        foreach ($games as $game) {
            if ($this->winnerId($game) === null) {
                $home = $teamOf((int) $game->home_registration_id)['name'] ?? 'Local';
                $away = $teamOf((int) $game->away_registration_id)['name'] ?? 'Visitante';
                $detail = $game->status === 'completed' ? 'empatado: faltan los penales' : 'sin finalizar';
                $pending[] = "$home vs $away ($detail)";
            }
        }
        if ($pending) {
            return $this->notReady('Faltan partidos por definir: ' . implode('; ', $pending) . '.');
        }

        // Cada posición del cuadro la ocupa el ganador de su partido o el equipo que pasó directo
        $entries = [];
        foreach ($games as $index => $game) {
            $entries[$game->bracket_slot ?? $index] = $this->winnerId($game);
        }
        foreach (RoundBye::where('round_id', $round->id)->get() as $bye) {
            $entries[(int) $bye->bracket_slot] = (int) $bye->registration_id;
        }
        ksort($entries);
        $list = array_values($entries);

        if (count($list) === 1) {
            return $this->result(false, [
                'messages' => ['La fase final terminó.'],
                'champion' => $teamOf($list[0]),
            ]);
        }

        $pool = array_map(fn ($id) => ['registration_id' => $id, 'team' => $teamOf($id), 'group_name' => null, 'seed' => null, 'position' => null], $list);

        $messages = [];
        if (count($list) % 2 === 1) {
            $messages[] = 'Hay un número impar de equipos: revisa los cruces y agrega o quita equipos a mano.';
        }

        $pairs = [];
        for ($i = 0; $i + 1 < count($list); $i += 2) {
            $pairs[] = [
                'slot'                 => intdiv($i, 2),
                'home_registration_id' => $list[$i],
                'away_registration_id' => $list[$i + 1],
                'warning'              => null,
            ];
        }

        // Si la ronda tiene 2 partidos (semifinales), se ofrece el partido por el tercer puesto entre los perdedores
        $thirdPlace = null;
        if ($games->count() === 2 && !$this->thirdPlaceExists($tournament)) {
            $losers = $games
                ->map(fn ($g) => (int) $this->winnerId($g) === (int) $g->home_registration_id
                    ? (int) $g->away_registration_id
                    : (int) $g->home_registration_id)
                ->values();

            $thirdPlace = [
                'home_registration_id' => $losers[0],
                'away_registration_id' => $losers[1],
                'home'                 => $teamOf($losers[0]),
                'away'                 => $teamOf($losers[1]),
            ];
        }

        return $this->result(true, [
            'messages'    => $messages,
            'round_name'  => $this->stageName(count($list)),
            'pool'        => $pool,
            'pairs'       => $pairs,
            'third_place' => $thirdPlace,
        ]);
    }

    /** ¿Ya hay un partido por el tercer puesto en este torneo? */
    public function thirdPlaceExists(Tournament $tournament): bool
    {
        return Game::whereHas('round', fn ($q) => $q->where('tournament_id', $tournament->id))
            ->where('is_third_place', true)
            ->exists();
    }

    /**
     * Propuesta del partido por el tercer puesto: los perdedores de las semifinales.
     * Es opcional y se puede crear en cualquier momento tras las semifinales.
     */
    private function suggestThirdPlace(Tournament $tournament, int $roundId): array
    {
        $round = Round::where('tournament_id', $tournament->id)->find($roundId);
        if (!$round) {
            return $this->notReady('La ronda indicada no existe en este torneo.');
        }

        if ($this->thirdPlaceExists($tournament)) {
            return $this->notReady('Ya existe un partido por el tercer puesto en este torneo.');
        }

        $games = Game::where('round_id', $round->id)->where('decides_winner', true)->where('is_third_place', false)->orderBy('id')->get();
        if ($games->count() !== 2) {
            return $this->notReady('El partido por el tercer puesto se arma tras las semifinales (una ronda de 2 partidos).');
        }

        $registrations = $tournament->registrations()
            ->with('team:id,name,logo_path,primary_color,secondary_color')
            ->get()
            ->keyBy('id');
        $teamOf = fn (int $registrationId) => $this->registrationTeam($registrations->get($registrationId));

        $losers = [];
        $pending = [];
        foreach ($games as $game) {
            $winner = $this->winnerId($game);
            if ($winner === null) {
                $pending[] = ($teamOf((int) $game->home_registration_id)['name'] ?? 'Local') . ' vs ' . ($teamOf((int) $game->away_registration_id)['name'] ?? 'Visitante');
                continue;
            }
            $losers[] = $winner === (int) $game->home_registration_id ? (int) $game->away_registration_id : (int) $game->home_registration_id;
        }

        if ($pending) {
            return $this->notReady('Faltan semifinales por definir: ' . implode('; ', $pending) . '.');
        }

        // Si la final ya existe, el partido se puede agregar a su misma ronda
        $finalRound = Round::where('tournament_id', $tournament->id)
            ->where('round_number', '>', $round->round_number)
            ->whereHas('games', fn ($q) => $q->where('decides_winner', true)->where('is_third_place', false))
            ->orderBy('round_number')
            ->first(['id', 'round_number', 'name']);

        return $this->result(true, [
            'messages'     => ['Este partido es opcional: úsalo solo si se va a jugar.'],
            'round_name'   => 'Partido por el tercer puesto',
            'pool'         => array_map(fn ($id) => ['registration_id' => $id, 'team' => $teamOf($id), 'group_name' => null, 'seed' => null, 'position' => null], $losers),
            'pairs'        => [[
                'slot'                 => 0,
                'home_registration_id' => $losers[0],
                'away_registration_id' => $losers[1],
                'warning'              => null,
            ]],
            'target_round' => $finalRound ? ['id' => (int) $finalRound->id, 'name' => $finalRound->name ?: 'Ronda ' . $finalRound->round_number] : null,
        ]);
    }

    // ---------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------

    private function result(bool $ready, array $extra = []): array
    {
        return array_merge([
            'ready'      => $ready,
            'messages'   => [],
            'methods'    => [],
            'method'     => null,
            'round_name' => null,
            'pool'       => [],
            'pairs'      => [],
            'byes'       => [],
            'champion'   => null,
            'third_place'  => null,
            'target_round' => null,
        ], $extra);
    }

    private function notReady(string $message): array
    {
        return $this->result(false, ['messages' => [$message]]);
    }

    private function pair(int $slot, array $home, array $away): array
    {
        $sameGroup = $home['group_id'] !== null && $home['group_id'] === $away['group_id'];

        return [
            'slot'                 => $slot,
            'home_registration_id' => $home['registration_id'],
            'away_registration_id' => $away['registration_id'],
            'warning'              => $sameGroup ? 'Ya se enfrentaron en la fase de grupos (' . $home['group_name'] . ').' : null,
        ];
    }

    private function poolEntry(array $team): array
    {
        return [
            'registration_id' => $team['registration_id'],
            'team'            => $team['team'],
            'group_name'      => $team['group_name'],
            'seed'            => $team['seed'],
            'position'        => $team['position'],
        ];
    }

    private function registrationTeam($registration): array
    {
        $team = $registration?->team;

        return [
            'id'              => $team?->id,
            'name'            => $team?->name ?? 'Equipo',
            'logo_url'        => $team?->logo_url,
            'logo_path'       => $team?->logo_path,
            'primary_color'   => $team?->primary_color,
            'secondary_color' => $team?->secondary_color,
        ];
    }

    private function nextPowerOfTwo(int $n): int
    {
        $power = 1;
        while ($power < $n) {
            $power *= 2;
        }

        return $power;
    }

    /**
     * Orden de las siembras en un cuadro de $size equipos, de modo que los partidos vecinos
     * lleven al enfrentamiento de los mejores solo en las últimas rondas: 8 → 1,8,4,5,2,7,3,6.
     */
    private function bracketOrder(int $size): array
    {
        $order = [1];

        while (count($order) < $size) {
            $total = count($order) * 2;
            $next = [];
            foreach ($order as $seed) {
                $next[] = $seed;
                $next[] = $total + 1 - $seed;
            }
            $order = $next;
        }

        return $order;
    }

    private function stageName(int $teams): string
    {
        return match ($teams) {
            2       => 'Final',
            4       => 'Semifinales',
            8       => 'Cuartos de final',
            16      => 'Octavos de final',
            32      => 'Dieciseisavos de final',
            default => 'Fase final',
        };
    }
}