<?php

namespace Tests\Feature;

use App\Enums\StatusOS;
use App\Jobs\AlertarRevisoes;
use App\Models\OrdemServico;
use App\Notifications\AlertaEquipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RevisaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_grava_proxima_revisao_e_marca_lembrete(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $os = $this->postJson('/api/ordens', $this->corpoOS($c, [
            'proximaRevisao' => today()->addMonths(6)->toDateString(),
            'proximaRevisaoKm' => 60000,
        ]))->assertCreated()->json();

        $this->assertSame(today()->addMonths(6)->toDateString(), $os['proximaRevisao']);
        $this->assertSame(60000, $os['proximaRevisaoKm']);

        $this->postJson("/api/ordens/{$os['id']}/revisao-lembrada")->assertOk();
        $this->assertNotNull(OrdemServico::find($os['id'])->revisao_lembrada_em);

        // mudar a data reabre o lembrete
        $this->putJson("/api/ordens/{$os['id']}", $this->corpoOS($c, ['proximaRevisao' => today()->addYear()->toDateString()]))->assertOk();
        $this->assertNull(OrdemServico::find($os['id'])->revisao_lembrada_em);
    }

    public function test_pendentes_ignora_carro_que_ja_voltou_e_alerta_equipe(): void
    {
        Notification::fake();
        $this->logarComo();
        $c = $this->cenario();
        $a = $this->postJson('/api/ordens', $this->corpoOS($c))->json('id');
        OrdemServico::whereKey($a)->update(['status' => StatusOS::Entregue, 'proxima_revisao' => today()->addDays(3)]);

        $this->assertSame(1, OrdemServico::revisoesPendentes(7)->count());
        (new AlertarRevisoes)->handle();
        Notification::assertSentTimes(AlertaEquipe::class, 1);

        // o carro voltou (OS mais nova): a revisão antiga sai da lista
        $this->postJson('/api/ordens', $this->corpoOS($c))->assertCreated();
        $this->assertSame(0, OrdemServico::revisoesPendentes(7)->count());
    }
}
