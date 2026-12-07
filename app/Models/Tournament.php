<?php

namespace App\Models;

use App\Models\Group;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tournament extends Model
{
    use HasFactory;

    /** Criterios de desempate disponibles (después de los puntos). */
    public const TIEBREAKERS = ['head_to_head', 'goal_difference', 'goals_for', 'goals_against', 'wins', 'fair_play'];

    /** Orden por defecto cuando el torneo no define el suyo: puntos, diferencia de goles, goles a favor. */
    public const DEFAULT_TIEBREAKERS = ['goal_difference', 'goals_for'];

    protected $fillable = [
        'name',
        'edition',
        'start_date',
        'end_date',
        'entry_fee',
        'referee_fee_per_match',
        'status',
        'advance_per_group',
        'wildcard_count',
        'tiebreakers',
        'yellow_fine',
        'red_fine',
        'blue_fine',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'entry_fee' => 'decimal:2',
        'referee_fee_per_match' => 'decimal:2',
        'advance_per_group' => 'integer',
        'wildcard_count' => 'integer',
        'yellow_fine' => 'decimal:2',
        'red_fine' => 'decimal:2',
        'blue_fine' => 'decimal:2',
        'tiebreakers' => 'array',
    ];

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(TournamentRegistration::class);
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class);
    }
}