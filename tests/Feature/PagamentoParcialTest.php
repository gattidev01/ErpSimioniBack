<?php

namespace Tests\Feature;

use App\Models\Lancamento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PagamentoParcialTest extends TestCase
{
    use RefreshDatabase;

    private function osConcluida(object $c): string
    {
        $id = $this->postJson('/api/ordens', $this->corpoOS($c))->json('id'); // total 170
        $this->postJson("/api/ordens/{$id}/status", ['status' => 'em_andamento'])->assertOk();
        $this->postJson("/api/ordens/{$id}/status", ['status' => 'concluida'])->assertOk();

        return $id;
    }

    private function receita(array $extra = []): array
    {
        return array_merge([
            'tipo' => 'receita', 'descricao' => 'Entrada', 'categoria' => 'Serviços', 'valor' => 50,
            'vencimento' => today()->toDateString(), 'pagoEm' => today()->toDateString(), 'formaPagamento' => 'PIX',
        ], $extra);
    }

    public function test_receber_parte_deixa_saldo_em_aberto(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $id = $this->osConcluida($c);

        $lanc = $this->postJson("/api/ordens/{$id}/faturar", ['recebido' => false])->assertCreated();
        $lanc->assertJsonPath('valor', 170)->assertJsonPath('pagoEm', null);

        $r = $this->postJson("/api/lancamentos/{$lanc->json('id')}/receber", ['valor' => 70, 'formaPagamento' => 'Dinheiro'])->assertOk();
        $r->assertJsonPath('pago.valor', 70)
            ->assertJsonPath('pago.formaPagamento', 'Dinheiro')
            ->assertJsonPath('pago.pagoEm', today()->toDateString())
            ->assertJsonPath('saldo.valor', 100)
            ->assertJsonPath('saldo.pagoEm', null)
            ->assertJsonPath('saldo.osId', $id);
        $this->assertStringEndsWith('(saldo)', $r->json('saldo.descricao'));

        // recebe o saldo inteiro: nenhum novo lançamento
        $this->postJson("/api/lancamentos/{$r->json('saldo.id')}/receber", [])->assertOk()->assertJsonPath('saldo', null);
        $this->assertSame(2, Lancamento::count());
        $this->assertEquals(170, Lancamento::whereNotNull('pago_em')->sum('valor'));

        // não recebe duas vezes nem mais que o lançado
        $this->postJson("/api/lancamentos/{$r->json('saldo.id')}/receber", [])->assertStatus(422);
    }

    public function test_valor_maior_que_lancado_e_recusado(): void
    {
        $this->logarComo();
        $l = Lancamento::create(['tipo' => 'receita', 'descricao' => 'X', 'categoria' => 'Outros', 'valor' => 30, 'vencimento' => today(), 'forma_pagamento' => 'PIX']);
        $this->postJson("/api/lancamentos/{$l->id}/receber", ['valor' => 31])->assertStatus(422)->assertJsonValidationErrors('valor');
    }

    public function test_entrada_vinculada_a_os_e_faturar_lanca_so_o_saldo(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $id = $this->postJson('/api/ordens', $this->corpoOS($c))->json('id');

        // entrada antes de concluir, pela tela do financeiro
        $this->postJson('/api/lancamentos', $this->receita(['osId' => $id]))->assertCreated()->assertJsonPath('osId', $id);
        // não passa do total da OS (170)
        $this->postJson('/api/lancamentos', $this->receita(['osId' => $id, 'valor' => 121]))->assertStatus(422)->assertJsonValidationErrors('valor');

        $this->postJson("/api/ordens/{$id}/status", ['status' => 'em_andamento'])->assertOk();
        $this->postJson("/api/ordens/{$id}/status", ['status' => 'concluida'])->assertOk();

        $this->postJson("/api/ordens/{$id}/faturar", ['recebido' => false])->assertCreated()->assertJsonPath('valor', 120);
        $this->postJson("/api/ordens/{$id}/faturar", ['recebido' => false])->assertStatus(422); // nada mais a faturar

        // OS mostra todos os lançamentos
        $this->getJson("/api/ordens/{$id}")->assertOk()->assertJsonCount(2, 'lancamentos');
        // despesa nunca fica vinculada a OS
        $this->postJson('/api/lancamentos', $this->receita(['tipo' => 'despesa', 'categoria' => 'Outros', 'osId' => $id]))
            ->assertCreated()->assertJsonPath('osId', null);
    }

    public function test_faturar_recebendo_parte_na_hora(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $id = $this->osConcluida($c);

        $this->postJson("/api/ordens/{$id}/faturar", ['recebido' => true, 'valorRecebido' => 100, 'formaPagamento' => 'Cartão de crédito'])
            ->assertCreated()->assertJsonPath('valor', 100)->assertJsonPath('formaPagamento', 'Cartão de crédito');
        $this->assertEquals(70, Lancamento::whereNull('pago_em')->where('os_id', $id)->sum('valor'));
    }

    public function test_os_nova_comeca_aberta_e_cancelada_reabre_como_aberta(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $id = $this->postJson('/api/ordens', $this->corpoOS($c))->assertJsonPath('status', 'aprovada')->json('id');
        $this->postJson("/api/ordens/{$id}/status", ['status' => 'orcamento'])->assertStatus(422);
        $this->postJson("/api/ordens/{$id}/status", ['status' => 'cancelada'])->assertOk();
        $this->postJson("/api/ordens/{$id}/status", ['status' => 'aprovada'])->assertOk();
    }
}
