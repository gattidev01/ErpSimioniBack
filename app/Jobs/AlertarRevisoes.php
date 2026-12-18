<?php

namespace App\Jobs;

use App\Models\OrdemServico;
use App\Notifications\AlertaEquipe;
use App\Support\Equipe;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Resumo semanal para a equipe: clientes com revisão vencendo nos próximos 7 dias
 * (ou já vencida) que ainda não foram lembrados. O contato é feito pelo Painel.
 */
class AlertarRevisoes implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $ordens = OrdemServico::query()
            ->revisoesPendentes(7)
            ->with(['cliente:id,nome,telefone', 'veiculo:id,placa,marca,modelo'])
            ->get();

        if ($ordens->isEmpty()) {
            return;
        }

        Equipe::alertar(new AlertaEquipe(
            'revisao',
            'Revisões para lembrar',
            "{$ordens->count()} cliente(s) com revisão chegando ou vencida. Use o Painel para mandar o lembrete.",
            $ordens->map(fn ($o) => "{$o->cliente->nome}, {$o->veiculo->descricao()}: revisão em {$o->proxima_revisao->format('d/m/Y')}"
                .($o->proxima_revisao_km ? " ou {$o->proxima_revisao_km} km" : '')
                .($o->cliente->telefone ? " (tel. {$o->cliente->telefone})" : ''))->all(),
            '/',
        ));
    }
}
