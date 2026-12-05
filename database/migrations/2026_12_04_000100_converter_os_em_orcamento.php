<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * O status "orcamento" saiu da OS: as OS que estavam nele viram orçamentos de verdade
 * (cliente, veículo e itens preservados) e saem da lista de ordens.
 */
return new class extends Migration
{
    public function up(): void
    {
        $config = DB::table('oficina_config')->first();
        $diasValidade = (int) ($config->validade_orcamento_dias ?? 7) ?: 7;

        DB::transaction(function () use ($config, $diasValidade) {
            $ordens = DB::table('ordens_servico')->where('status', 'orcamento')->orderBy('numero')->get();
            $numero = (int) DB::table('orcamentos')->max('numero');

            foreach ($ordens as $os) {
                $numero = max($numero, 0) + 1;
                $id = (string) Str::uuid7();
                $emissao = $os->data_abertura;
                $validade = date('Y-m-d', max(strtotime("{$emissao} +{$diasValidade} days"), strtotime('today +'.$diasValidade.' days')));

                DB::table('orcamentos')->insert([
                    'id' => $id,
                    'numero' => $numero,
                    'cliente_id' => $os->cliente_id,
                    'veiculo_id' => $os->veiculo_id,
                    'status' => 'rascunho',
                    'data_emissao' => $emissao,
                    'validade' => $validade,
                    'km_entrada' => $os->km_entrada,
                    'solicitacao' => $os->defeito_relatado,
                    'diagnostico' => $os->diagnostico,
                    'desconto' => $os->desconto,
                    'forma_pagamento' => $os->forma_pagamento,
                    'prazo_execucao' => '',
                    'condicoes' => $config->condicoes_orcamento ?? null,
                    'observacoes' => trim(($os->observacoes ?? '')."\n(Convertido da OS #{$os->numero})"),
                    'created_at' => $os->created_at,
                    'updated_at' => now(),
                ]);

                foreach (DB::table('ordem_itens')->where('documento_id', $os->id)->orderBy('ordem')->get() as $item) {
                    DB::table('orcamento_itens')->insert([
                        'id' => (string) Str::uuid7(),
                        'documento_id' => $id,
                        'tipo' => $item->tipo,
                        'ref_id' => $item->ref_id,
                        'descricao' => $item->descricao,
                        'quantidade' => $item->quantidade,
                        'valor_unitario' => $item->valor_unitario,
                        'ordem' => $item->ordem,
                    ]);
                }

                // OS em "orcamento" nunca baixou estoque; lançamentos (se houver) ficam sem vínculo
                DB::table('lancamentos')->where('os_id', $os->id)->update(['os_id' => null]);
                DB::table('ordens_servico')->where('id', $os->id)->delete();
            }
        });
    }

    public function down(): void
    {
        // conversão de dados: não há volta automática
    }
};
