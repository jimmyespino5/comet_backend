<?php

namespace App\Models;

use App\Models\Goal;
use App\Models\Group;
use App\Models\MatchSanction;
use App\Models\Round;
use App\Models\TeamPayment;
use App\Models\TournamentRegistration;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Game extends Model
{
    use HasFactory;

    protected $table = 'matches';

    /** Valores del enum `status` de la tabla matches. */
    public const STATUSES = ['scheduled', 'in_progress', 'completed', 'suspended', 'postponed'];

    /** Relaciones (solo los datos públicos) que se cargan para mostrar un partido en el calendario. */
    public const CALENDAR_RELATIONS = [
        'homeRegistration:id,team_id,group_id',
        'homeRegistration.team:id,name,logo_path,primary_color,secondary_color',
        'awayRegistration:id,team_id,group_id',
        'awayRegistration.team:id,name,logo_path,primary_color,secondary_color',
        'group:id,name',
    ];

    protected $fillable = [
        'round_id',
        'group_id',
        'home_registration_id',
        'away_registration_id',
        'scheduled_at',
        'venue',
        'home_score',
        'away_score',
        'status',
        'decides_winner',
        'is_third_place',
        'bracket_slot',
        'home_penalties',
        'away_penalties',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'home_score' => 'integer',
        'away_score' => 'integer',
        'decides_winner' => 'boolean',
        'is_third_place' => 'boolean',
    ];

    /**
     * Las fechas del partido son la hora que se programó en la cancha (hora local), sin zona horaria.
     * Así el frontend muestra exactamente lo que escribió el admin, sin conversiones a UTC.
     */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d\TH:i:s');
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function homeRegistration(): BelongsTo
    {
        return $this->belongsTo(TournamentRegistration::class, 'home_registration_id');
    }

    public function awayRegistration(): BelongsTo
    {
        return $this->belongsTo(TournamentRegistration::class, 'away_registration_id');
    }

    /** Planilla de juego (datos generales: árbitros, horas, observaciones, cierre). */
    public function sheet(): HasOne
    {
        return $this->hasOne(MatchSheet::class, 'match_id');
    }

    public function penaltyKicks(): HasMany
    {
        return $this->hasMany(MatchPenaltyKick::class, 'match_id');
    }

    public function teamSheets(): HasMany
    {
        return $this->hasMany(MatchTeamSheet::class, 'match_id');
    }

    public function lineups(): HasMany
    {
        return $this->hasMany(MatchLineup::class, 'match_id');
    }

    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class, 'match_id');
    }

    public function sanctions(): HasMany
    {
        return $this->hasMany(MatchSanction::class, 'match_id');
    }

    public function teamPayments(): HasMany
    {
        return $this->hasMany(TeamPayment::class, 'match_id');
    }
}