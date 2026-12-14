<?php

namespace Tests\Feature;

use App\Models\Orcamento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OrcamentoPublicoTest extends TestCase
{
    use RefreshDatabase;

    private function orcamentoComLink(): array
    {
        $this->logarComo();
        $c = $this->cenario();
        $orc = $this->postJson('/api/orcamentos', [
            'clienteId' => $c->cliente->id,
            'veiculoId' => $c->veiculo->id,
            'formaPagamento' => 'PIX',
            'itens' => [['tipo' => 'servico', 'descricao' => 'Troca de óleo', 'quantidade' => 1, 'valorUnitario' => 100]],
        ])->assertCreated()->json();

        $link = $this->postJson("/api/orcamentos/{$orc['id']}/link")->assertOk()->json('link');
        $token = basename($link);
        $this->assertSame(40, strlen($token));
        // o mesmo link é reaproveitado e o token não aparece nas listagens
        $this->assertSame($link, $this->postJson("/api/orcamentos/{$orc['id']}/link")->json('link'));
        $this->assertArrayNotHasKey('tokenPublico', $this->getJson("/api/orcamentos/{$orc['id']}")->json());

        $this->app['auth']->forgetGuards(); // daqui em diante, sem usuário logado

        return [$orc, $token];
    }

    public function test_cliente_ve_e_aprova_sem_login(): void
    {
        Notification::fake();
        [$orc, $token] = $this->orcamentoComLink();

        $this->getJson("/api/publico/orcamentos/{$token}")->assertOk()
            ->assertJsonPath('aguardandoResposta', true)
            ->assertJsonPath('total', 100)
            ->assertJsonMissingPath('itens.0.refId');

        $this->postJson("/api/publico/orcamentos/{$token}/responder", ['acao' => 'aprovar'])->assertOk()
            ->assertJsonPath('status', 'aprovado')
            ->assertJsonPath('aguardandoResposta', false);

        $this->assertNotNull(Orcamento::find($orc['id'])->respondido_em);
        // não dá para responder duas vezes
        $this->postJson("/api/publico/orcamentos/{$token}/responder", ['acao' => 'recusar'])->assertStatus(422);
    }

    public function test_recusa_guarda_o_motivo(): void
    {
        Notification::fake();
        [$orc, $token] = $this->orcamentoComLink();

        $this->postJson("/api/publico/orcamentos/{$token}/responder", ['acao' => 'recusar', 'motivo' => 'Achei caro'])->assertOk();
        $o = Orcamento::find($orc['id']);
        $this->assertSame('recusado', $o->status->value);
        $this->assertSame('Achei caro', $o->motivo_recusa);
    }

    public function test_orcamento_vencido_nao_aceita_resposta(): void
    {
        [$orc, $token] = $this->orcamentoComLink();
        Orcamento::whereKey($orc['id'])->update(['validade' => today()->subDay(), 'data_emissao' => today()->subDays(10)]);

        $this->getJson("/api/publico/orcamentos/{$token}")->assertOk()->assertJsonPath('vencido', true);
        $this->postJson("/api/publico/orcamentos/{$token}/responder", ['acao' => 'aprovar'])->assertStatus(422);
    }

    public function test_token_invalido_da_404(): void
    {
        $this->getJson('/api/publico/orcamentos/'.str_repeat('a', 40))->assertNotFound();
    }
}
