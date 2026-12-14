<?php

namespace Tests\Feature;

use App\Models\OsFoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VistoriaTest extends TestCase
{
    use RefreshDatabase;

    public function test_salva_checklist_da_vistoria(): void
    {
        $this->logarComo();
        $c = $this->cenario();
        $os = $this->postJson('/api/ordens', $this->corpoOS($c, [
            'vistoria' => [
                'combustivel' => '1/2',
                'itens' => ['pneus' => 'ok', 'paraChoques' => 'avaria'],
                'objetos' => 'Óculos no porta-luvas',
            ],
        ]))->assertCreated()->json();

        $this->assertSame('1/2', $os['vistoria']['combustivel']);
        $this->assertSame('avaria', $os['vistoria']['itens']['paraChoques']);
        $this->assertSame([], $os['fotos']);

        $this->postJson('/api/ordens', $this->corpoOS($c, ['vistoria' => ['itens' => ['pneus' => 'quebrado']]]))->assertStatus(422);
    }

    public function test_envia_ve_e_apaga_foto_sem_metadados(): void
    {
        Storage::fake('local');
        $this->logarComo();
        $c = $this->cenario();
        $os = $this->postJson('/api/ordens', $this->corpoOS($c))->json('id');

        $foto = $this->post("/api/ordens/{$os}/fotos", [
            'foto' => UploadedFile::fake()->image('frente.jpg', 3000, 2000),
            'legenda' => 'Risco na porta',
        ], ['Accept' => 'application/json'])->assertCreated()->json();

        $this->assertSame('Risco na porta', $foto['legenda']);
        $this->assertArrayNotHasKey('arquivo', $foto);
        $arquivo = OsFoto::find($foto['id'])->arquivo;
        Storage::disk('local')->assertExists($arquivo);
        [$w] = getimagesizefromstring(Storage::disk('local')->get($arquivo));
        $this->assertSame(1600, $w); // redimensionada

        $this->get("/api/ordens/{$os}/fotos/{$foto['id']}")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson("/api/ordens/{$os}")->assertJsonCount(1, 'fotos');

        $this->deleteJson("/api/ordens/{$os}/fotos/{$foto['id']}")->assertNoContent();
        Storage::disk('local')->assertMissing($arquivo);
    }

    public function test_recusa_arquivo_que_nao_e_imagem(): void
    {
        Storage::fake('local');
        $this->logarComo();
        $c = $this->cenario();
        $os = $this->postJson('/api/ordens', $this->corpoOS($c))->json('id');

        $this->post("/api/ordens/{$os}/fotos", [
            'foto' => UploadedFile::fake()->create('virus.php', 10, 'application/x-php'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }
}
