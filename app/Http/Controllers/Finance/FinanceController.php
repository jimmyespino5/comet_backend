<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\MatchSanction;
use App\Models\PlayerPayment;
use App\Models\TeamFine;
use App\Models\TeamPayment;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use App\Services\FinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Deudas, multas y pagos.
 * El admin ve y gestiona todo; un delegado solo ve el estado de cuenta de SUS equipos.
 */
class FinanceController extends Controller
{
    public function __construct(private FinanceService $finance)
    {
    }

    /**
     * Estados de cuenta de un torneo (admin: todos los equipos; delegado: los suyos).
     */
    public function index(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->hasRole('admin');

        $isEnrolled = $tournament->registrations()
            ->whereHas('team', fn ($q) => $q->where('delegate_id', $user->id))
            ->exists();

        if (!$isAdmin && !$isEnrolled) {
            return response()->json(['message' => 'No estás inscrito en este torneo.'], 403);
        }

        return response()->json([
            'tournament' => [
                'id'                    => $tournament->id,
                'name'                  => $tournament->name,
                'edition'               => $tournament->edition,
                'entry_fee'             => (float) $tournament->entry_fee,
                'referee_fee_per_match' => (float) $tournament->referee_fee_per_match,
                'yellow_fine'           => (float) $tournament->yellow_fine,
                'red_fine'              => (float) $tournament->red_fine,
                'blue_fine'             => (float) $tournament->blue_fine,
            ],
            'statements'         => $this->finance->statements($tournament, $isAdmin ? null : $user->id),
            'can_manage'         => $isAdmin,
            'last_exchange_rate' => $this->finance->lastExchangeRate(),
        ]);
    }

    /**
     * Registrar un pago de un equipo (admin). Puede combinar varias líneas: monedas y métodos distintos.
     */
    public function storePayment(Request $request, TournamentRegistration $registration): JsonResponse
    {
        $validated = $request->validate(array_merge([
            'concept'  => ['required', Rule::in(FinanceService::CONCEPTS)],
            'match_id' => 'nullable|integer',
        ], FinanceService::lineRules()));

        $matchId = $validated['match_id'] ?? null;
        if ($matchId !== null && !$this->teamPlaysIn($registration->id, (int) $matchId)) {
            return response()->json(['message' => 'El partido indicado no corresponde a este equipo.'], 422);
        }

        $rows = $this->finance->buildPaymentRows($validated['lines'], $request->user()->id);

        foreach ($rows as $row) {
            TeamPayment::create($row + [
                'tournament_registration_id' => $registration->id,
                'match_id'                   => $matchId,
                'concept'                    => $validated['concept'],
            ]);
        }

        return response()->json(['message' => 'Pago registrado.'], 201);
    }

    /**
     * Cambiar el estado de un pago del equipo: aprobar, dejar pendiente o anular (admin).
     */
    public function updatePaymentStatus(Request $request, TeamPayment $payment): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', Rule::in(['pending', 'approved', 'rejected'])]]);

        $payment->update($validated);

        return response()->json(['message' => 'Estado del pago actualizado.']);
    }

    /**
     * Agregar una multa al equipo (admin).
     */
    public function storeFine(Request $request, TournamentRegistration $registration): JsonResponse
    {
        $validated = $request->validate([
            'reason'   => 'required|string|max:255',
            'amount'   => 'required|numeric|gt:0|max:99999999',
            'match_id' => 'nullable|integer',
            'notes'    => 'nullable|string|max:2000',
        ]);

        $matchId = $validated['match_id'] ?? null;
        if ($matchId !== null && !$this->teamPlaysIn($registration->id, (int) $matchId)) {
            return response()->json(['message' => 'El partido indicado no corresponde a este equipo.'], 422);
        }

        TeamFine::create($validated + [
            'tournament_registration_id' => $registration->id,
            'created_by'                 => $request->user()->id,
        ]);

        return response()->json(['message' => 'Multa agregada.'], 201);
    }

    public function destroyFine(TeamFine $fine): JsonResponse
    {
        $fine->delete();

        return response()->json(['message' => 'Multa eliminada.']);
    }

    /**
     * Pagar la multa de una tarjeta (admin).
     */
    public function storeCardPayment(Request $request, MatchSanction $sanction): JsonResponse
    {
        $validated = $request->validate(FinanceService::lineRules());

        $rows = $this->finance->buildPaymentRows($validated['lines'], $request->user()->id);

        foreach ($rows as $row) {
            PlayerPayment::create($row + ['match_sanction_id' => $sanction->id]);
        }

        $this->refreshSanctionPaid($sanction);

        return response()->json(['message' => 'Pago de la multa registrado.'], 201);
    }

    public function updateCardPaymentStatus(Request $request, PlayerPayment $payment): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', Rule::in(['pending', 'approved', 'rejected'])]]);

        $payment->update($validated);
        $this->refreshSanctionPaid($payment->sanction);

        return response()->json(['message' => 'Estado del pago actualizado.']);
    }

    /**
     * Cambiar el monto de la multa de una tarjeta (admin).
     */
    public function updateSanctionFine(Request $request, MatchSanction $sanction): JsonResponse
    {
        $validated = $request->validate(['fine_amount' => 'required|numeric|min:0|max:99999999']);

        $sanction->update($validated);
        $this->refreshSanctionPaid($sanction);

        return response()->json(['message' => 'Monto de la multa actualizado.']);
    }

    /**
     * Montos del torneo: inscripción, arbitraje por partido y multas por tarjeta (admin).
     */
    public function updateFees(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'entry_fee'             => 'required|numeric|min:0|max:99999999',
            'referee_fee_per_match' => 'required|numeric|min:0|max:99999999',
            'yellow_fine'           => 'required|numeric|min:0|max:99999999',
            'red_fine'              => 'required|numeric|min:0|max:99999999',
            'blue_fine'             => 'required|numeric|min:0|max:99999999',
        ]);

        $tournament->update($validated);

        return response()->json(['message' => 'Montos del torneo actualizados.']);
    }

    /** El equipo (inscripción) juega ese partido. */
    private function teamPlaysIn(int $registrationId, int $gameId): bool
    {
        return Game::where('id', $gameId)
            ->where(function ($q) use ($registrationId) {
                $q->where('home_registration_id', $registrationId)->orWhere('away_registration_id', $registrationId);
            })
            ->exists();
    }

    /** `is_paid` de la tarjeta: verdadero cuando los pagos aprobados cubren la multa. */
    private function refreshSanctionPaid(?MatchSanction $sanction): void
    {
        if (!$sanction) {
            return;
        }

        $paid = (float) PlayerPayment::where('match_sanction_id', $sanction->id)->where('status', 'approved')->sum('amount_usd');
        $sanction->update(['is_paid' => $paid + 0.005 >= (float) $sanction->fine_amount && (float) $sanction->fine_amount > 0]);
    }
}