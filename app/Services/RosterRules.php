<?php

namespace App\Services;

use App\Models\Player;
use App\Models\TournamentRegistration;
use App\Models\TournamentRoster;

/**
 * Reglas de las plantillas, compartidas por todos los lugares donde se inscribe o se modifica un jugador:
 *  - un jugador no puede estar ACTIVO en dos equipos del mismo torneo (primero hay que darlo de baja);
 *  - un dorsal no se repite entre los jugadores activos de un mismo equipo.
 */
class RosterRules
{
    /** Plantilla ACTIVA del jugador en OTRO equipo del mismo torneo (la que impide inscribirlo aquí). */
    public static function activeElsewhere(Player $player, TournamentRegistration $registration): ?TournamentRoster
    {
        return TournamentRoster::where('player_id', $player->id)
            ->where('is_active', true)
            ->where('tournament_registration_id', '!=', $registration->id)
            ->whereHas('registration', fn ($q) => $q->where('tournament_id', $registration->tournament_id))
            ->with('registration.team:id,name')
            ->first();
    }

    public static function conflictMessage(Player $player, TournamentRoster $other): string
    {
        $team = $other->registration?->team?->name ?? 'otro equipo';

        return sprintf(
            '%s (cédula %s) ya está en la plantilla de «%s» en este torneo. Para inscribirlo en este equipo, primero hay que darlo de baja allá: lo puede hacer el delegado de ese equipo o un administrador.',
            self::fullName($player),
            $player->dni,
            $team
        );
    }

    /** Jugador activo del mismo equipo que ya usa ese dorsal (si lo hay). */
    public static function jerseyTakenBy(TournamentRegistration $registration, int $number, ?int $exceptPlayerId = null): ?TournamentRoster
    {
        return TournamentRoster::where('tournament_registration_id', $registration->id)
            ->where('is_active', true)
            ->where('jersey_number', $number)
            ->when($exceptPlayerId !== null, fn ($q) => $q->where('player_id', '!=', $exceptPlayerId))
            ->with('player:id,first_name,last_name')
            ->first();
    }

    public static function jerseyMessage(int $number, TournamentRoster $other): string
    {
        return sprintf('El dorsal %d ya lo usa %s en este equipo.', $number, $other->player ? self::fullName($other->player) : 'otro jugador');
    }

    public static function fullName(Player $player): string
    {
        return trim($player->first_name . ' ' . $player->last_name);
    }
}
