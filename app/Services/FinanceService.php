<?php

namespace App\Services;

use App\Models\Game;
use App\Models\MatchSanction;
use App\Models\PlayerPayment;
use App\Models\TeamFine;
use App\Models\TeamPayment;
use App\Models\Tournament;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cuentas de los equipos. Todos los montos de cobro están en dólares (moneda de referencia);
 * los pagos se guardan en la moneda en que se hicieron (USD o Bs) junto con su equivalente en dólares.
 *
 * Lo que debe un equipo:
 *  - inscripción: el monto del torneo, una vez
 *  - arbitraje: el monto por partido, por cada partido que ya empezó o terminó
 *  - multas al equipo (p. ej. multa de balón)
 *  - multas por tarjetas de sus jugadores
 * Solo los pagos APROBADOS descuentan la deuda; los pendientes se muestran aparte.
 */
class FinanceService
{
    public const CURRENCIES = ['USD', 'VES'];
    public const METHODS = ['cash', 'mobile_payment', 'transfer', 'other'];
    public const CONCEPTS = ['entry_fee', 'referee_fee', 'team_fine', 'other'];

    /** Reglas de validación para un pago con una o varias líneas (p. ej. $5 en efectivo + Bs por pago móvil). */
    public static function lineRules(): array
    {
        return [
            'lines'                    => 'required|array|min:1|max:6',
            'lines.*.currency'         => ['required', Rule::in(self::CURRENCIES)],
            'lines.*.method'           => ['required', Rule::in(self::METHODS)],
            'lines.*.amount'           => 'required|numeric|gt:0|max:99999999',
            'lines.*.exchange_rate'    => 'nullable|numeric|gt:0|max:99999999',
            'lines.*.reference_number' => 'nullable|string|max:255',
        ];
    }

    /** Convierte las líneas del formulario en filas de pago, con su equivalente en dólares. */
    public function buildPaymentRows(array $lines, ?int $userId): array
    {
        $rows = [];

        foreach ($lines as $index => $line) {
            $amount = round((float) $line['amount'], 2);
            $rate = null;

            if ($line['currency'] === 'VES') {
                $rate = (float) ($line['exchange_rate'] ?? 0);
                if ($rate <= 0) {
                    throw ValidationException::withMessages([
                        "lines.$index.exchange_rate" => 'Indica la tasa de cambio para los pagos en bolívares.',
                    ]);
                }
                $usd = round($amount / $rate, 2);
            } else {
                $usd = $amount;
            }

            $rows[] = [
                'currency'         => $line['currency'],
                'payment_method'   => $line['method'],
                'amount'           => $amount,
                'exchange_rate'    => $rate,
                'amount_usd'       => $usd,
                'reference_number' => $line['reference_number'] ?? null,
                // Lo registra la mesa técnica o un admin con el dinero a la vista: nace aprobado y un admin puede anularlo
                'status'           => 'approved',
                'payment_date'     => now()->toDateString(),
                'registered_by'    => $userId,
            ];
        }

        return $rows;
    }

    /** Última tasa de cambio usada: sirve para sugerirla en el siguiente pago en bolívares. */
    public function lastExchangeRate(): ?float
    {
        $rate = TeamPayment::where('currency', 'VES')->whereNotNull('exchange_rate')->orderByDesc('id')->value('exchange_rate');

        return $rate !== null ? (float) $rate : null;
    }

    /** Resumen del arbitraje y las multas de un equipo en UN partido (lo usa la planilla). */
    public function matchFinance(Tournament $tournament, Game $game, int $registrationId): array
    {
        $fee = (float) $tournament->referee_fee_per_match;

        $payments = TeamPayment::where('tournament_registration_id', $registrationId)
            ->where('concept', 'referee_fee')
            ->where('match_id', $game->id)
            ->where('status', '!=', 'rejected')
            ->orderBy('id')
            ->get();

        $paid = round((float) $payments->where('status', 'approved')->sum('amount_usd'), 2);

        $fines = TeamFine::where('tournament_registration_id', $registrationId)
            ->where('match_id', $game->id)
            ->orderBy('id')
            ->get();

        return [
            'referee_fee'        => $fee,
            'paid_usd'           => $paid,
            'due_usd'            => round(max($fee - $paid, 0), 2),
            'paid'               => $fee <= 0 || $paid + 0.005 >= $fee,
            'last_exchange_rate' => $this->lastExchangeRate(),
            'payments'           => $payments->map(fn ($p) => $this->paymentRow($p))->values()->all(),
            'fines'              => $fines->map(fn ($f) => [
                'id'     => (int) $f->id,
                'reason' => $f->reason,
                'amount' => (float) $f->amount,
                'notes'  => $f->notes,
            ])->values()->all(),
        ];
    }

    /**
     * Estado de cuenta de los equipos de un torneo.
     * Con $delegateId solo devuelve los equipos de ese delegado.
     */
    public function statements(Tournament $tournament, ?int $delegateId = null): array
    {
        $fee = (float) $tournament->referee_fee_per_match;
        $entryFee = (float) $tournament->entry_fee;

        $all = $tournament->registrations()
            ->with(['team:id,name,logo_path,primary_color,secondary_color,delegate_id', 'group:id,name'])
            ->get();

        $names = $all->mapWithKeys(fn ($r) => [$r->id => $r->team->name ?? 'Equipo']);

        $registrations = $delegateId !== null
            ? $all->filter(fn ($r) => (int) ($r->team->delegate_id ?? 0) === $delegateId)->values()
            : $all;

        $regIds = $registrations->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!$regIds) {
            return [];
        }

        $tournamentGameIds = Game::whereHas('round', fn ($q) => $q->where('tournament_id', $tournament->id))->pluck('id');

        // El arbitraje se cobra por partido que ya empezó o terminó
        $games = Game::with('round:id,round_number,name')
            ->whereIn('id', $tournamentGameIds)
            ->whereIn('status', ['in_progress', 'completed'])
            ->where(function ($q) use ($regIds) {
                $q->whereIn('home_registration_id', $regIds)->orWhereIn('away_registration_id', $regIds);
            })
            ->orderBy('scheduled_at')
            ->get(['id', 'round_id', 'home_registration_id', 'away_registration_id', 'scheduled_at']);

        $payments = TeamPayment::whereIn('tournament_registration_id', $regIds)->orderByDesc('id')->get();
        $fines = TeamFine::whereIn('tournament_registration_id', $regIds)->orderBy('id')->get();

        $teamIds = $registrations->pluck('team_id')->all();
        $sanctions = MatchSanction::with('player:id,first_name,last_name')
            ->whereIn('match_id', $tournamentGameIds)
            ->whereIn('team_id', $teamIds)
            ->where('fine_amount', '>', 0)
            ->orderBy('id')
            ->get();
        $cardPayments = PlayerPayment::whereIn('match_sanction_id', $sanctions->pluck('id'))->orderByDesc('id')->get()
            ->groupBy('match_sanction_id');

        $approved = fn ($items) => round((float) $items->where('status', 'approved')->sum('amount_usd'), 2);
        $pending = fn ($items) => round((float) $items->where('status', 'pending')->sum('amount_usd'), 2);

        $result = [];

        foreach ($registrations as $registration) {
            $regId = (int) $registration->id;
            $team = $registration->team;

            $myPayments = $payments->where('tournament_registration_id', $regId);
            $myGames = $games->filter(fn ($g) => in_array($regId, [(int) $g->home_registration_id, (int) $g->away_registration_id], true));
            $mySanctions = $sanctions->filter(fn ($s) => (int) $s->team_id === (int) $registration->team_id);
            $myFines = $fines->where('tournament_registration_id', $regId);

            // Inscripción
            $entry = $this->category($entryFee, $approved($myPayments->where('concept', 'entry_fee')));

            // Arbitraje: un cobro por partido jugado
            $refereeMatches = $myGames->map(function ($g) use ($regId, $myPayments, $fee, $names, $approved, $pending) {
                $opponentId = (int) $g->home_registration_id === $regId ? $g->away_registration_id : $g->home_registration_id;
                $forMatch = $myPayments->where('concept', 'referee_fee')->where('match_id', $g->id);

                return [
                    'match_id' => (int) $g->id,
                    'label'    => 'Jornada ' . $g->round->round_number . ' · vs ' . ($names[$opponentId] ?? 'Rival'),
                    'amount'   => $fee,
                    'paid'     => $approved($forMatch),
                    'pending'  => $pending($forMatch),
                ];
            })->values();
            $referee = $this->category($fee * $myGames->count(), $approved($myPayments->where('concept', 'referee_fee')));

            // Multas al equipo
            $fineItems = $myFines->map(fn ($f) => [
                'id'       => (int) $f->id,
                'reason'   => $f->reason,
                'amount'   => (float) $f->amount,
                'match_id' => $f->match_id ? (int) $f->match_id : null,
                'notes'    => $f->notes,
            ])->values();
            $teamFines = $this->category((float) $myFines->sum('amount'), $approved($myPayments->where('concept', 'team_fine')));

            // Multas por tarjetas de los jugadores
            $cardItems = $mySanctions->map(function ($s) use ($cardPayments, $approved) {
                $paidForCard = $approved($cardPayments->get($s->id, collect()));

                return [
                    'sanction_id' => (int) $s->id,
                    'player'      => trim(($s->player->first_name ?? '') . ' ' . ($s->player->last_name ?? '')),
                    'card_type'   => $s->card_type,
                    'amount'      => (float) $s->fine_amount,
                    'paid'        => $paidForCard,
                ];
            })->values();
            $cards = $this->category(
                (float) $mySanctions->sum('fine_amount'),
                round((float) $cardItems->sum('paid'), 2)
            );

            $categories = [$entry, $referee, $teamFines, $cards];

            // Pagos registrados (abonos del equipo y pagos de multas por tarjetas)
            $cardPaymentRows = $mySanctions->flatMap(fn ($s) => $cardPayments->get($s->id, collect())
                ->map(fn ($p) => $this->paymentRow($p, 'card', 'card_fine', (int) $s->id)));
            $teamPaymentRows = $myPayments->map(fn ($p) => $this->paymentRow($p, 'team', $p->concept));

            $allPayments = $teamPaymentRows->concat($cardPaymentRows)
                ->sortByDesc(fn ($row) => $row['payment_date'] . str_pad((string) $row['id'], 10, '0', STR_PAD_LEFT))
                ->values()
                ->all();

            $pendingVerification = round(
                (float) $myPayments->where('status', 'pending')->sum('amount_usd')
                + (float) $cardPaymentRows->where('status', 'pending')->sum('amount_usd'),
                2
            );

            $result[] = [
                'registration_id'      => $regId,
                'team'                 => [
                    'id'            => (int) $team->id,
                    'name'          => $team->name,
                    'logo_url'      => $team->logo_url,
                    'logo_path'     => $team->logo_path,
                    'primary_color' => $team->primary_color,
                ],
                'group_name'           => $registration->group->name ?? null,
                'entry'                => $entry,
                'referee'              => $referee + ['matches' => $refereeMatches->all()],
                'fines'                => $teamFines + ['items' => $fineItems->all()],
                'cards'                => $cards + ['items' => $cardItems->all()],
                'total_due'            => round((float) collect($categories)->sum(fn ($c) => max($c['balance'], 0)), 2),
                'credit'               => round((float) collect($categories)->sum(fn ($c) => max(-$c['balance'], 0)), 2),
                'pending_verification' => $pendingVerification,
                'payments'             => $allPayments,
            ];
        }

        usort($result, fn ($a, $b) => strcmp($a['team']['name'], $b['team']['name']));

        return $result;
    }

    /** Cobrado, pagado y saldo de una categoría (el saldo negativo es crédito a favor del equipo). */
    private function category(float $charge, float $paid): array
    {
        return [
            'charge'  => round($charge, 2),
            'paid'    => round($paid, 2),
            'balance' => round($charge - $paid, 2),
        ];
    }

    private function paymentRow($payment, string $kind = 'team', ?string $concept = null, ?int $sanctionId = null): array
    {
        return [
            'id'               => (int) $payment->id,
            'kind'             => $kind,
            'concept'          => $concept ?? $payment->concept,
            'match_id'         => $kind === 'team' && $payment->match_id ? (int) $payment->match_id : null,
            'sanction_id'      => $sanctionId,
            'currency'         => $payment->currency,
            'method'           => $payment->payment_method,
            'amount'           => (float) $payment->amount,
            'exchange_rate'    => $payment->exchange_rate !== null ? (float) $payment->exchange_rate : null,
            'amount_usd'       => (float) $payment->amount_usd,
            'reference_number' => $payment->reference_number,
            'status'           => $payment->status,
            'payment_date'     => $payment->payment_date instanceof \DateTimeInterface
                ? $payment->payment_date->format('Y-m-d')
                : (string) $payment->payment_date,
        ];
    }
}