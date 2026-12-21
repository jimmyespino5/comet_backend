<?php

use App\Http\Controllers\Admin\GroupController;
use App\Http\Controllers\Admin\TournamentController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\TournamentRegistrationController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Controllers\Finance\FinanceController;
use App\Http\Controllers\League\DashboardController;
use App\Http\Controllers\League\GameController;
use App\Http\Controllers\League\KnockoutController;
use App\Http\Controllers\League\LiveController;
use App\Http\Controllers\League\PlayerController;
use App\Http\Controllers\League\RosterController;
use App\Http\Controllers\League\RoundController;
use App\Http\Controllers\League\SheetController;
use App\Http\Controllers\League\StandingsController;
use App\Http\Controllers\League\TeamController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\RoleMiddleware;

// --- RUTAS PÚBLICAS ---
Route::get('/prueba', function () {
    return '¡La ruta de prueba funciona correctamente!';
});
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
// "Olvidé mi contraseña": enlace por correo (límite estricto para evitar abusos)
Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:5,1');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');
Route::post('/attendance', [AttendanceController::class, 'create']);

// --- RUTAS PROTEGIDAS POR SANCTUM ---
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/user', function (Request $request) {
        return $request->user()->load('roles');
    });
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1');

    // Con una contraseña temporal pendiente de cambio, el resto de la API queda bloqueado
    Route::middleware(EnsurePasswordIsChanged::class)->group(function () {

    // ---------------------------------------------------------------
    // ADMIN y DELEGADO.
    // El filtrado por rol/propiedad ocurre en el controlador o en las policies
    // (TeamPolicy, PlayerPolicy): un delegado solo ve y toca lo suyo.
    // ---------------------------------------------------------------

    // Torneos: el admin ve todos; el delegado solo aquellos donde está inscrito
    Route::get('/tournaments', [TournamentController::class, 'index']);
    Route::get('/tournaments/open', [TournamentController::class, 'openForRegistration']); // debe ir antes de {tournament}
    Route::get('/tournaments/{tournament}', [TournamentController::class, 'show'])->whereNumber('tournament');
    // Calendario: el admin ve todas las jornadas; el delegado inscrito, solo las publicadas
    Route::get('/tournaments/{tournament}/calendar', [RoundController::class, 'calendar'])->whereNumber('tournament');
    // Tablas de posiciones: el admin ve todo; el delegado inscrito, las tablas de su torneo
    Route::get('/tournaments/{tournament}/standings', [StandingsController::class, 'show'])->whereNumber('tournament');
    Route::get('/tournaments/{tournament}/scorers', [StandingsController::class, 'scorers'])->whereNumber('tournament');
    // Deudas, multas y pagos: el admin ve todos los equipos; el delegado, los suyos
    Route::get('/tournaments/{tournament}/finances', [FinanceController::class, 'index'])->whereNumber('tournament');
    // Resumen general del torneo (pantalla de inicio)
    Route::get('/tournaments/{tournament}/dashboard', [DashboardController::class, 'show'])->whereNumber('tournament');
    // En vivo: partidos en juego y crónica de un partido (el delegado las consulta cada pocos segundos)
    Route::get('/tournaments/{tournament}/live', [LiveController::class, 'live'])->whereNumber('tournament')->middleware('throttle:60,1');
    Route::get('/games/{game}/chronicle', [LiveController::class, 'chronicle'])->whereNumber('game')->middleware('throttle:60,1');

    // Equipos (un delegado puede tener varios)
    Route::get('/teams', [TeamController::class, 'index']);
    Route::post('/teams', [TeamController::class, 'store']);
    Route::get('/teams/{team}', [TeamController::class, 'show'])->whereNumber('team');
    // POST + _method=PUT: así se puede enviar el logo en multipart
    Route::match(['put', 'patch', 'post'], '/teams/{team}', [TeamController::class, 'update'])->whereNumber('team');
    Route::get('/teams/{teamId}/roster', [TeamController::class, 'getTeamRoster'])->whereNumber('teamId');
    Route::post('/teams/{team}/players', [PlayerController::class, 'storeForTeam'])->whereNumber('team');
    // Dorsal, baja y reactivación de un jugador en la plantilla del equipo
    Route::patch('/teams/{team}/players/{player}', [RosterController::class, 'update'])->whereNumber('team')->whereNumber('player');

    // Jugadores: el delegado solo completa datos faltantes de los suyos
    Route::get('/players/{player}', [PlayerController::class, 'show'])->whereNumber('player');
    Route::match(['put', 'patch', 'post'], '/players/{player}', [PlayerController::class, 'update'])->whereNumber('player');

    // Inscripciones a torneos
    Route::get('/tournament-registrations', [TournamentRegistrationController::class, 'index']);
    Route::post('/tournament-registrations', [TournamentRegistrationController::class, 'store']);

    // ---------------------------------------------------------------
    // MESA TÉCNICA y ADMIN: planilla de juego digital
    // El marcador del partido sale de los goles registrados aquí.
    // ---------------------------------------------------------------
    Route::middleware(RoleMiddleware::class . ':admin|table_staff')->group(function () {
        Route::get('/table/matches', [SheetController::class, 'matches']);
        Route::get('/games/{game}/sheet', [SheetController::class, 'show'])->whereNumber('game');
        Route::put('/games/{game}/sheet', [SheetController::class, 'update'])->whereNumber('game');
        Route::put('/games/{game}/sheet/teams/{registration}', [SheetController::class, 'updateTeam'])->whereNumber(['game', 'registration']);
        Route::put('/games/{game}/sheet/teams/{registration}/lineup', [SheetController::class, 'updateLineup'])->whereNumber(['game', 'registration']);
        Route::post('/games/{game}/sheet/goals', [SheetController::class, 'storeGoal'])->whereNumber('game');
        Route::delete('/games/{game}/sheet/goals/{goal}', [SheetController::class, 'destroyGoal'])->whereNumber(['game', 'goal']);
        Route::post('/games/{game}/sheet/cards', [SheetController::class, 'storeCard'])->whereNumber('game');
        Route::delete('/games/{game}/sheet/cards/{sanction}', [SheetController::class, 'destroyCard'])->whereNumber(['game', 'sanction']);
        Route::post('/games/{game}/sheet/close', [SheetController::class, 'close'])->whereNumber('game');
        // Tanda de penales de las eliminatorias
        Route::post('/games/{game}/sheet/penalties', [SheetController::class, 'storePenalty'])->whereNumber('game');
        Route::delete('/games/{game}/sheet/penalties/{kick}', [SheetController::class, 'destroyPenalty'])->whereNumber(['game', 'kick']);
        // Arbitraje ("Canceló") y multas del equipo en el partido
        Route::post('/games/{game}/sheet/teams/{registration}/payments', [SheetController::class, 'storePayment'])->whereNumber(['game', 'registration']);
        Route::delete('/games/{game}/sheet/payments/{payment}', [SheetController::class, 'voidPayment'])->whereNumber(['game', 'payment']);
        Route::post('/games/{game}/sheet/teams/{registration}/fines', [SheetController::class, 'storeFine'])->whereNumber(['game', 'registration']);
        Route::delete('/games/{game}/sheet/fines/{fine}', [SheetController::class, 'destroyFine'])->whereNumber(['game', 'fine']);
    });

    // ---------------------------------------------------------------
    // SOLO ADMIN
    // ---------------------------------------------------------------
    Route::middleware(RoleMiddleware::class . ':admin')->group(function () {
        Route::post('/tournaments', [TournamentController::class, 'store']);
        Route::patch('/tournaments/{tournament}/status', [TournamentController::class, 'updateStatus'])->whereNumber('tournament');

        Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->whereNumber('team');

        Route::get('/players', [PlayerController::class, 'index']);
        Route::post('/players', [PlayerController::class, 'store']);
        Route::delete('/players/{player}', [PlayerController::class, 'destroy'])->whereNumber('player');

        // Usuarios (delegados, mesa técnica, admins)
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::patch('/users/{user}', [UserController::class, 'update'])->whereNumber('user');

        // Finanzas: pagos (en Bs, divisas, pago móvil, efectivo o combinados), multas y montos
        Route::post('/tournament-registrations/{registration}/payments', [FinanceController::class, 'storePayment'])->whereNumber('registration');
        Route::patch('/team-payments/{payment}', [FinanceController::class, 'updatePaymentStatus'])->whereNumber('payment');
        Route::post('/tournament-registrations/{registration}/fines', [FinanceController::class, 'storeFine'])->whereNumber('registration');
        Route::delete('/team-fines/{fine}', [FinanceController::class, 'destroyFine'])->whereNumber('fine');
        Route::post('/match-sanctions/{sanction}/payments', [FinanceController::class, 'storeCardPayment'])->whereNumber('sanction');
        Route::patch('/match-sanctions/{sanction}', [FinanceController::class, 'updateSanctionFine'])->whereNumber('sanction');
        Route::patch('/player-payments/{payment}', [FinanceController::class, 'updateCardPaymentStatus'])->whereNumber('payment');
        Route::patch('/tournaments/{tournament}/fees', [FinanceController::class, 'updateFees'])->whereNumber('tournament');

        // Reabrir una planilla cerrada
        Route::post('/games/{game}/sheet/reopen', [SheetController::class, 'reopen'])->whereNumber('game');

        // Calendario: jornadas, partidos y resultados
        Route::post('/tournaments/{tournament}/rounds', [RoundController::class, 'store'])->whereNumber('tournament');
        Route::post('/tournaments/{tournament}/calendar/generate', [RoundController::class, 'generate'])->whereNumber('tournament');
        Route::patch('/rounds/{round}', [RoundController::class, 'update'])->whereNumber('round');
        Route::delete('/rounds/{round}', [RoundController::class, 'destroy'])->whereNumber('round');
        Route::post('/rounds/{round}/publish', [RoundController::class, 'publish'])->whereNumber('round');
        Route::post('/rounds/{round}/unpublish', [RoundController::class, 'unpublish'])->whereNumber('round');
        Route::post('/rounds/{round}/games', [GameController::class, 'store'])->whereNumber('round');
        Route::patch('/games/{game}', [GameController::class, 'update'])->whereNumber('game');
        Route::patch('/games/{game}/result', [GameController::class, 'updateResult'])->whereNumber('game');
        Route::delete('/games/{game}', [GameController::class, 'destroy'])->whereNumber('game');

        // Reglas de clasificación y desempate del torneo
        Route::patch('/tournaments/{tournament}/rules', [StandingsController::class, 'updateRules'])->whereNumber('tournament');
        Route::put('/tournaments/{tournament}/tiebreak-order', [StandingsController::class, 'updateTiebreakOrder'])->whereNumber('tournament');

        // Fase final: propuesta de cruces y creación de la ronda
        Route::get('/tournaments/{tournament}/knockout/suggestion', [KnockoutController::class, 'suggestion'])->whereNumber('tournament');
        Route::post('/tournaments/{tournament}/knockout/rounds', [KnockoutController::class, 'createRound'])->whereNumber('tournament');
        Route::post('/tournaments/{tournament}/knockout/third-place', [KnockoutController::class, 'createThirdPlace'])->whereNumber('tournament');

        // Grupos del torneo (un torneo puede tener uno, varios o ninguno)
        Route::post('/tournaments/{tournament}/groups', [GroupController::class, 'store'])->whereNumber('tournament');
        Route::patch('/groups/{group}', [GroupController::class, 'update'])->whereNumber('group');
        Route::delete('/groups/{group}', [GroupController::class, 'destroy'])->whereNumber('group');

        Route::patch('/tournament-registrations/{registration}/group', [TournamentRegistrationController::class, 'updateGroup']);
        Route::delete('/tournament-registrations/{registration}', [TournamentRegistrationController::class, 'destroy']);
    });
    });
});