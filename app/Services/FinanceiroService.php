<?php

namespace App\Services;

use App\Models\Lancamento;
use App\Models\OrdemServico;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinanceiroService
{
    /**
     * Registra o recebimento/pagamento de um lançamento. Se o valor for menor que o lançado,
     * a parte recebida fica paga e o restante vira um novo lançamento em aberto (mesma OS).
     *
     * @return array{pago: Lancamento, saldo: ?Lancamento}
     */
    public function receber(Lancamento $lancamento, ?float $valor = null, ?string $pagoEm = null, ?string $forma = null): array
    {
        return DB::transaction(function () use ($lancamento, $valor, $pagoEm, $forma) {
            $l = Lancamento::query()->lockForUpdate()->findOrFail($lancamento->id);
            if ($l->pago_em) {
                throw ValidationException::withMessages(['lancamento' => 'Este lançamento já está pago.']);
            }

            $valor = $valor === null ? (float) $l->valor : round($valor, 2);
            if ($valor > $l->valor + 0.005) {
                throw ValidationException::withMessages(['valor' => 'O valor recebido é maior que o valor do lançamento.']);
            }

            $saldo = null;
            $restante = round($l->valor - $valor, 2);
            $base = self::descricaoBase($l->descricao);

            if ($restante > 0.005) {
                $saldo = Lancamento::create([
                    'tipo' => $l->tipo,
                    'descricao' => mb_substr("{$base} (saldo)", 0, 160),
                    'categoria' => $l->categoria,
                    'valor' => $restante,
                    'vencimento' => $l->vencimento,
                    'pago_em' => null,
                    'forma_pagamento' => $l->forma_pagamento,
                    'os_id' => $l->os_id,
                ]);
            }

            $l->update([
                'valor' => $valor,
                'pago_em' => $pagoEm ?? today(),
                'forma_pagamento' => $forma ?: $l->forma_pagamento,
                'descricao' => $saldo ? mb_substr("{$base} (parcial)", 0, 160) : $l->descricao,
            ]);

            return ['pago' => $l->fresh(), 'saldo' => $saldo];
        });
    }

    /** Impede lançar para a OS mais do que o total dela (quando a OS já tem itens) */
    public function validarLimiteOS(?string $osId, string $tipo, float $valor, ?string $lancamentoId = null): void
    {
        if (! $osId || $tipo !== 'receita') {
            return;
        }
        $os = OrdemServico::with('itens')->findOrFail($osId);
        $total = round($os->total(), 2);
        if ($total <= 0) {
            return; // OS ainda sem itens: aceita entrada antecipada
        }
        $lancado = $os->totalLancado($lancamentoId);
        if ($lancado + $valor > $total + 0.01) {
            $disponivel = max(0, $total - $lancado);
            throw ValidationException::withMessages([
                'valor' => 'A OS #'.$os->numero.' tem total de R$ '.number_format($total, 2, ',', '.')
                    .' e já possui R$ '.number_format($lancado, 2, ',', '.').' lançados. Máximo para este lançamento: R$ '
                    .number_format($disponivel, 2, ',', '.').'.',
            ]);
        }
    }

    private static function descricaoBase(string $d): string
    {
        return preg_replace('/\s*\((parcial|saldo)\)$/u', '', $d) ?? $d;
    }
}
