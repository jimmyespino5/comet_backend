<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Goal;
use App\Models\MatchSanction;
use App\Models\Player;
use App\Models\Team;
use App\Models\Tournament;

/**
 * Calcula las tablas de posiciones de un torneo según SUS reglas:
 *  - cuántos clasifican por grupo y cuántos "mejores de la siguiente posición" (p. ej. mejores terceros)
 *  - el orden de criterios de desempate después de los puntos
 *  - orden manual como último recurso cuando las reglas no separan a los equipos
 *
 * Solo cuentan los partidos FINALIZADOS de jornadas PUBLICADAS, y solo los que enfrentan a dos equipos
 * del mismo grupo (los cruces entre grupos de la fase final no suman a la tabla de grupos).
 */
class StandingsService
{
    private const POINTS_WIN = 3;
    private const POINTS_DRAW = 1;

    /** Puntos de juego limpio por tarjeta: menos es mejor. */
    private const CARD_POINTS = ['yellow' => 1, 'blue' => 3, 'red' => 4];

    public function build(Tournament $tournament): array
    {
        $criteria = $tournament->tiebreakers ?: Tournament::DEFAULT_TIEBREAKERS;
        $advance = max(1, (int) ($tournament->advance_per_group ?: 2));
        $wildcards = max(0, (int) $tournament->wildcard_count);

        $registrations = $tournament->registrations()
            ->with('team:id,name,logo_path,primary_color,secondary_color')
            ->get()
            ->keyBy('id');

        $groups = $tournament->groups()->orderBy('name')->get(['id', 'name']);
        $publishedRoundIds = $tournament->rounds()->whereNotNull('published_at')->pluck('id')->all();

        $games = Game::whereHas('round', fn ($q) => $q->where('tournament_id', $tournament->id))
            ->get(['id', 'round_id', 'home_registration_id', 'away_registration_id', 'home_score', 'away_score', 'status', 'decides_winner']);

        // ---- Estadísticas base de cada equipo ----
        $stats = [];
        foreach ($registrations as $id => $registration) {
            $team = $registration->team;

            $stats[$id] = [
                'registration_id' => (int) $id,
                'team'            => [
                    'id'              => $team?->id,
                    'name'            => $team?->name ?? 'Equipo',
                    'logo_url'        => $team?->logo_url,
                    'logo_path'       => $team?->logo_path,
                    'primary_color'   => $team?->primary_color,
                    'secondary_color' => $team?->secondary_color,
                ],
                'pool'          => $this->poolOf($registration),
                'tiebreak_rank' => $registration->tiebreak_rank,
                'wildcard_rank' => $registration->wildcard_rank,
                'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
                'gf' => 0, 'ga' => 0, 'gd' => 0, 'points' => 0, 'fair_play' => 0,
            ];
        }

        // ---- Partidos que cuentan ----
        $poolGames = [];   // partidos contados, por grupo (para el enfrentamiento directo)
        $hasGames = [];    // el grupo tiene partidos programados
        $pending = [];     // el grupo tiene partidos sin terminar o sin publicar
        $countedIds = [];

        foreach ($games as $game) {
            // La fase final (eliminatorias) no suma a las tablas de los grupos
            if ($game->decides_winner) {
                continue;
            }

            $home = $registrations->get($game->home_registration_id);
            $away = $registrations->get($game->away_registration_id);
            if (!$home || !$away) {
                continue;
            }

            $pool = $this->poolOf($home);
            if ($pool !== $this->poolOf($away)) {
                continue; // cruce entre grupos: no suma a ninguna tabla de grupo
            }

            $hasGames[$pool] = true;

            if ($game->status !== 'completed' || !in_array($game->round_id, $publishedRoundIds)) {
                $pending[$pool] = true;
                continue;
            }

            $homeId = (int) $game->home_registration_id;
            $awayId = (int) $game->away_registration_id;
            $homeScore = (int) $game->home_score;
            $awayScore = (int) $game->away_score;

            $poolGames[$pool][] = ['home' => $homeId, 'away' => $awayId, 'hs' => $homeScore, 'as' => $awayScore];
            $countedIds[] = $game->id;

            $this->applyResult($stats[$homeId], $homeScore, $awayScore);
            $this->applyResult($stats[$awayId], $awayScore, $homeScore);
        }

        foreach ($stats as &$row) {
            $row['gd'] = $row['gf'] - $row['ga'];
        }
        unset($row);

        // ---- Juego limpio (solo si el torneo lo usa como criterio) ----
        if (in_array('fair_play', $criteria, true) && $countedIds) {
            $teamToRegistration = $registrations->mapWithKeys(fn ($r) => [$r->team_id => $r->id]);

            MatchSanction::whereIn('match_id', $countedIds)
                ->get(['match_id', 'team_id', 'card_type'])
                ->each(function ($sanction) use (&$stats, $teamToRegistration) {
                    $registrationId = $teamToRegistration[$sanction->team_id] ?? null;
                    if ($registrationId !== null && isset($stats[$registrationId])) {
                        $stats[$registrationId]['fair_play'] += self::CARD_POINTS[$sanction->card_type] ?? 0;
                    }
                });
        }

        // ---- Tabla de cada grupo ----
        $rowsByPool = [];
        foreach ($stats as $row) {
            $rowsByPool[$row['pool']][] = $row;
        }

        $poolOrder = $groups->pluck('id')->map(fn ($id) => (int) $id)->all();
        $poolOrder[] = 0; // equipos sin grupo (o todos, si el torneo no usa grupos)

        $tieSeq = 0;
        $tables = [];

        foreach ($poolOrder as $pool) {
            if (empty($rowsByPool[$pool])) {
                continue;
            }

            // Los empates solo importan si afectan a la zona de clasificación (incluida la posición de los comodines)
            $relevantUntil = $advance + ($wildcards > 0 ? 1 : 0);
            $ranked = $this->rankRows($rowsByPool[$pool], $poolGames[$pool] ?? [], $criteria, $relevantUntil, $tieSeq, 'tiebreak_rank');

            foreach ($ranked as $i => $row) {
                $ranked[$i]['position'] = $i + 1;
                $ranked[$i]['qualification'] = ($i + 1) <= $advance ? 'qualified' : null;
            }

            $group = $pool ? $groups->firstWhere('id', $pool) : null;

            $tables[] = [
                'group'    => $group ? ['id' => $group->id, 'name' => $group->name] : null,
                'is_final' => !empty($hasGames[$pool]) && empty($pending[$pool]),
                'rows'     => $ranked,
            ];
        }

        // ---- Mejores terceros (o la posición que corresponda) entre todos los grupos ----
        $wildcardBlock = null;

        if ($wildcards > 0 && count($tables) > 1) {
            $wildcardPosition = $advance + 1;
            $candidates = [];

            foreach ($tables as $table) {
                foreach ($table['rows'] as $row) {
                    if ($row['position'] === $wildcardPosition) {
                        $row['group_name'] = $table['group']['name'] ?? 'Sin grupo';
                        $row['group_position'] = $row['position'];
                        $candidates[] = $row;
                    }
                }
            }

            // El enfrentamiento directo no aplica entre equipos de grupos distintos
            $crossCriteria = array_values(array_diff($criteria, ['head_to_head']));
            $ranked = $this->rankRows($candidates, [], $crossCriteria, $wildcards, $tieSeq, 'wildcard_rank');

            $qualificationById = [];
            foreach ($ranked as $i => $row) {
                $qualification = $i < $wildcards ? 'wildcard' : 'wildcard_out';
                $ranked[$i]['position'] = $i + 1;
                $ranked[$i]['qualification'] = $qualification;
                $qualificationById[$row['registration_id']] = $qualification;
            }

            foreach ($tables as $t => $table) {
                foreach ($table['rows'] as $r => $row) {
                    if (isset($qualificationById[$row['registration_id']])) {
                        $tables[$t]['rows'][$r]['qualification'] = $qualificationById[$row['registration_id']];
                    }
                }
            }

            $wildcardBlock = [
                'position' => $wildcardPosition,
                'count'    => $wildcards,
                'is_final' => collect($tables)->every(fn ($t) => $t['is_final']),
                'rows'     => array_map([$this, 'publicRow'], $ranked),
            ];
        }

        foreach ($tables as $t => $table) {
            $tables[$t]['rows'] = array_map([$this, 'publicRow'], $table['rows']);
        }

        return [
            'tournament' => [
                'id'                => $tournament->id,
                'name'              => $tournament->name,
                'edition'           => $tournament->edition,
                'status'            => $tournament->status,
                'advance_per_group' => $advance,
                'wildcard_count'    => $wildcards,
                'tiebreakers'       => array_values($criteria),
            ],
            'tables'    => $tables,
            'wildcards' => $wildcardBlock,
        ];
    }

    /**
     * Tabla de goleadores: goles de jugadores en jornadas publicadas (sin autogoles).
     * Los que tienen los mismos goles comparten posición.
     */
    public function scorers(Tournament $tournament, int $limit = 30): array
    {
        $totals = Goal::query()
            ->join('matches', 'matches.id', '=', 'goals.match_id')
            ->join('rounds', 'rounds.id', '=', 'matches.round_id')
            ->where('rounds.tournament_id', $tournament->id)
            ->whereNotNull('rounds.published_at')
            ->where('goals.type', '!=', 'own_goal')
            ->groupBy('goals.player_id', 'goals.team_id')
            ->selectRaw('goals.player_id, goals.team_id, COUNT(*) as total')
            ->get();

        $players = Player::whereIn('id', $totals->pluck('player_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $teams = Team::whereIn('id', $totals->pluck('team_id'))->get()->keyBy('id');

        $rows = $totals
            ->map(fn ($row) => [
                'player_id' => (int) $row->player_id,
                'name'      => trim(($players[$row->player_id]->first_name ?? '') . ' ' . ($players[$row->player_id]->last_name ?? '')),
                'team'      => [
                    'id'            => (int) $row->team_id,
                    'name'          => $teams[$row->team_id]->name ?? '',
                    'logo_url'      => $teams[$row->team_id]->logo_url ?? null,
                    'logo_path'     => $teams[$row->team_id]->logo_path ?? null,
                    'primary_color' => $teams[$row->team_id]->primary_color ?? null,
                ],
                'goals'     => (int) $row->total,
            ])
            ->sort(fn ($a, $b) => [$b['goals'], $a['name']] <=> [$a['goals'], $b['name']])
            ->values()
            ->take($limit);

        $rank = 0;
        $previous = null;

        return $rows->map(function ($row, $index) use (&$rank, &$previous) {
            if ($row['goals'] !== $previous) {
                $rank = $index + 1;
                $previous = $row['goals'];
            }
            $row['rank'] = $rank;

            return $row;
        })->values()->all();
    }

    /** Grupo al que pertenece una inscripción (0 = sin grupo). */
    private function poolOf($registration): int
    {
        return (int) ($registration->group_id ?? 0);
    }

    private function applyResult(array &$row, int $scored, int $conceded): void
    {
        $row['played']++;
        $row['gf'] += $scored;
        $row['ga'] += $conceded;

        if ($scored > $conceded) {
            $row['won']++;
            $row['points'] += self::POINTS_WIN;
        } elseif ($scored === $conceded) {
            $row['drawn']++;
            $row['points'] += self::POINTS_DRAW;
        } else {
            $row['lost']++;
        }
    }

    /**
     * Ordena los equipos: primero por puntos y luego aplica cada criterio, en orden, SOLO a los equipos
     * que siguen empatados. Al final usa el orden manual; lo que no se pueda separar queda marcado como empate.
     */
    private function rankRows(array $rows, array $games, array $criteria, int $relevantUntil, int &$tieSeq, string $rankField): array
    {
        $buckets = $this->refine([$rows], fn ($row) => $row['points'], true);

        foreach ($criteria as $criterion) {
            $buckets = match ($criterion) {
                'head_to_head'    => $this->refine($buckets, fn ($row, $bucket) => $this->headToHeadPoints($row['registration_id'], $bucket, $games), true),
                'goal_difference' => $this->refine($buckets, fn ($row) => $row['gd'], true),
                'goals_for'       => $this->refine($buckets, fn ($row) => $row['gf'], true),
                'goals_against'   => $this->refine($buckets, fn ($row) => $row['ga'], false),
                'wins'            => $this->refine($buckets, fn ($row) => $row['won'], true),
                'fair_play'       => $this->refine($buckets, fn ($row) => $row['fair_play'], false),
                default           => $buckets,
            };
        }

        // Equipos que llegan empatados al orden manual y ya tienen uno asignado
        $manualIds = [];
        foreach ($buckets as $bucket) {
            if (count($bucket) > 1) {
                foreach ($bucket as $row) {
                    if ($row[$rankField] !== null) {
                        $manualIds[] = $row['registration_id'];
                    }
                }
            }
        }

        // Último recurso: el orden manual del admin (los que no tienen, al final)
        $buckets = $this->refine($buckets, fn ($row) => $row[$rankField] ?? PHP_INT_MAX, false);

        $ranked = [];
        $position = 1;

        foreach ($buckets as $bucket) {
            $size = count($bucket);

            if ($size > 1) {
                usort($bucket, fn ($a, $b) => strcmp($a['team']['name'], $b['team']['name']));
            }

            // Un empate solo se marca si ya hubo partidos y toca la zona de clasificación
            $isTie = $size > 1 && $bucket[0]['played'] > 0 && $position <= $relevantUntil;
            $tieId = $isTie ? ++$tieSeq : null;

            foreach ($bucket as $row) {
                $row['tied'] = $isTie;
                $row['tie_group'] = $tieId;
                $row['manual'] = in_array($row['registration_id'], $manualIds, true);
                $ranked[] = $row;
            }

            $position += $size;
        }

        return $ranked;
    }

    /**
     * Separa cada grupo de empatados según una clave. Los grupos de un solo equipo no se tocan.
     * Devuelve la lista de grupos ordenada por esa clave.
     */
    private function refine(array $buckets, callable $key, bool $descending): array
    {
        $result = [];

        foreach ($buckets as $bucket) {
            if (count($bucket) === 1) {
                $result[] = $bucket;
                continue;
            }

            $groups = [];
            foreach ($bucket as $row) {
                $groups[$key($row, $bucket)][] = $row;
            }

            uksort($groups, fn ($a, $b) => $descending ? $b <=> $a : $a <=> $b);

            foreach ($groups as $group) {
                $result[] = $group;
            }
        }

        return $result;
    }

    /** Puntos que obtuvo un equipo en los partidos jugados solo entre los equipos empatados. */
    private function headToHeadPoints(int $registrationId, array $bucket, array $games): int
    {
        $ids = array_column($bucket, 'registration_id');
        $points = 0;

        foreach ($games as $game) {
            if (!in_array($game['home'], $ids, true) || !in_array($game['away'], $ids, true)) {
                continue;
            }

            if ($game['home'] === $registrationId) {
                $points += $game['hs'] > $game['as'] ? self::POINTS_WIN : ($game['hs'] === $game['as'] ? self::POINTS_DRAW : 0);
            } elseif ($game['away'] === $registrationId) {
                $points += $game['as'] > $game['hs'] ? self::POINTS_WIN : ($game['hs'] === $game['as'] ? self::POINTS_DRAW : 0);
            }
        }

        return $points;
    }

    /** Quita los campos internos antes de enviar la fila al frontend. */
    private function publicRow(array $row): array
    {
        unset($row['pool'], $row['tiebreak_rank'], $row['wildcard_rank']);

        return $row;
    }
}