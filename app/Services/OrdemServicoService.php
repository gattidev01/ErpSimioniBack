<?php

namespace App\Services;

use App\Enums\StatusOS;
use App\Models\Agendamento;
use App\Models\Lancamento;
use App\Models\OrdemServico;
use App\Models\Veiculo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrdemServicoService
{
    public function __construct(private EstoqueService $estoque, private FinanceiroService $financeiro) {}

    /** Cria ou atualiza a OS com seus itens */
    public function salvar(array $dados, ?OrdemServico $os, ?int $userId): OrdemServico
    {
        return DB::transaction(function () use ($dados, $os, $userId) {
            $itens = $dados['itens'] ?? null;
            unset($dados['itens'], $dados['status'], $dados['numero'], $dados['estoque_baixado']);

            if (! $os) {
                $os = new OrdemServico(['status' => StatusOS::Aprovada]);
                $os->numero = Numeracao::proximo(OrdemServico::class, 1001);
            }

            if ($itens !== null && $os->exists && $os->estoque_baixado) {
                throw ValidationException::withMessages([
                    'itens' => 'Os itens não podem ser alterados depois da baixa no estoque. Reabra a OS primeiro.',
                ]);
            }

            $os->fill($dados);
            // mudou a data/km da próxima revisão: o lembrete volta a valer
            if ($os->exists && $os->isDirty(['proxima_revisao', 'proxima_revisao_km'])) {
                $os->revisao_lembrada_em = null;
            }
            $os->save();

            if ($itens !== null) {
                ItensDocumento::substituir($os->itens(), $itens);
            }

            $this->atualizarKm($os);

            if (! empty($dados['agendamento_id']) && $os->wasRecentlyCreated) {
                Agendamento::whereKey($dados['agendamento_id'])->update(['status' => 'concluido']);
            }

            return $os->load('itens');
        });
    }

    /** Muda o status seguindo o fluxo e sincroniza o estoque */
    public function alterarStatus(OrdemServico $os, StatusOS $novo, ?int $userId): OrdemServico
    {
        if (! $os->status->podeIrPara($novo)) {
            throw ValidationException::withMessages([
                'status' => "Não é possível ir de \"{$os->status->label()}\" para \"{$novo->label()}\".",
            ]);
        }

        return DB::transaction(function () use ($os, $novo, $userId) {
            $os = OrdemServico::query()->lockForUpdate()->with('itens')->findOrFail($os->id);
            $os->status = $novo;
            $os->save();
            $this->estoque->sincronizarComOS($os, $userId);

            return $os->fresh('itens');
        });
    }

    /** Gera a conta a receber (uma única vez) */
    /**
     * Lança no financeiro o que falta da OS (total menos entradas já lançadas).
     * Com $recebidoAgora, registra o recebimento — inteiro ou só $valorRecebido (o resto fica a receber).
     */
    public function faturar(OrdemServico $os, bool $recebidoAgora, ?float $valorRecebido = null, ?string $forma = null): Lancamento
    {
        if (! $os->status->baixaEstoque()) {
            throw ValidationException::withMessages(['status' => 'Só é possível faturar OS concluída ou entregue.']);
        }

        return DB::transaction(function () use ($os, $recebidoAgora, $valorRecebido, $forma) {
            $os = OrdemServico::query()->lockForUpdate()->with(['itens', 'cliente'])->findOrFail($os->id);
            $lancado = $os->totalLancado();
            $saldo = round($os->total() - $lancado, 2);
            if ($saldo <= 0.005) {
                throw ValidationException::withMessages(['os' => 'Esta OS já foi faturada.']);
            }

            $lanc = Lancamento::create([
                'tipo' => 'receita',
                'descricao' => "OS #{$os->numero} - {$os->cliente->nome}".($lancado > 0 ? ' (saldo)' : ''),
                'categoria' => 'Serviços',
                'valor' => $saldo,
                'vencimento' => today(),
                'pago_em' => null,
                'forma_pagamento' => $forma ?: $os->forma_pagamento,
                'os_id' => $os->id,
            ]);

            return $recebidoAgora ? $this->financeiro->receber($lanc, $valorRecebido, null, $forma)['pago'] : $lanc;
        });
    }

    private function atualizarKm(OrdemServico $os): void
    {
        Veiculo::whereKey($os->veiculo_id)->where('km', '<', $os->km_entrada)->update(['km' => $os->km_entrada]);
    }
}
