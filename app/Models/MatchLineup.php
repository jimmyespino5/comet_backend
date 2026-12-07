<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchLineup extends Model
{
    use HasFactory;

    protected $fillable = [
        'match_id',
        'registration_id',
        'player_id',
        'jersey_number',
        'is_starter',
        'is_goalkeeper',
    ];

    protected $casts = [
        'is_starter' => 'boolean',
        'is_goalkeeper' => 'boolean',
        'jersey_number' => 'integer',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class, 'match_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(TournamentRegistration::class, 'registration_id');
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }
}