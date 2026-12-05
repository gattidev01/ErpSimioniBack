<?php

namespace Tests\Feature;

use App\Models\OrdemServico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConverterOsEmOrcamentoTest extends TestCase
{
    use RefreshDatabase;

    public function test_os_com_status_orcamento_vira_orcamento_com_itens(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $antiga = $this->postJson('/api/ordens', $this->corpoOS($c, ['defeitoRelatado' => 'Barulho na suspensão']))->json('id');
        $normal = $this->postJson('/api/ordens', $this->corpoOS($c))->json('id');
        DB::table('ordens_servico')->where('id', $antiga)->update(['status' => 'orcamento']); // como estava em produção

        (require database_path('migrations/2026_12_04_000100_converter_os_em_orcamento.php'))->up();

        $this->assertNull(OrdemServico::find($antiga));
        $this->assertNotNull(OrdemServico::find($normal));
        $this->assertSame(0, DB::table('ordem_itens')->where('documento_id', $antiga)->count());

        $orc = $this->getJson('/api/orcamentos')->assertOk()->json('0');
        $this->assertSame(1, $orc['numero']);
        $this->assertSame('rascunho', $orc['status']);
        $this->assertSame($c->cliente->id, $orc['clienteId']);
        $this->assertSame('Barulho na suspensão', $orc['solicitacao']);
        $this->assertCount(2, $orc['itens']);
        $this->assertEquals(170, $orc['total']);
        $this->assertStringContainsString('Convertido da OS #1001', $orc['observacoes']);
    }
}
