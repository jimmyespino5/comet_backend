<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchTeamSheet extends Model
{
    use HasFactory;

    protected $fillable = [
        'match_id',
        'registration_id',
        'kicks_off',
        'uniform_color',
        'fouls_first_half',
        'fouls_second_half',
        'timeout_first_half',
        'timeout_second_half',
        'delegate_name',
        'pending_notes',
    ];

    protected $casts = [
        'kicks_off' => 'boolean',
        'timeout_first_half' => 'boolean',
        'timeout_second_half' => 'boolean',
        'fouls_first_half' => 'integer',
        'fouls_second_half' => 'integer',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class, 'match_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(TournamentRegistration::class, 'registration_id');
    }
}