<?php

namespace App\Http\Controllers\Api;

use App\Enums\StatusOrcamento;
use App\Http\Controllers\Controller;
use App\Models\OficinaConfig;
use App\Models\Orcamento;
use App\Notifications\AlertaEquipe;
use App\Services\PdfService;
use App\Support\Equipe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Página pública do orçamento (sem login): o cliente abre o link recebido,
 * vê os itens e aprova ou recusa. Só expõe o necessário para a proposta.
 */
class OrcamentoPublicoController extends Controller
{
    public function show(string $token): JsonResponse
    {
        return response()->json($this->dados($this->buscar($token)));
    }

    public function pdf(string $token, PdfService $pdfs): Response
    {
        $orc = $this->buscar($token);

        return response($pdfs->documento($orc), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdfs->nomeArquivo($orc).'"',
        ]);
    }

    public function responder(Request $request, string $token): JsonResponse
    {
        $d = $request->validate([
            'acao' => ['required', 'in:aprovar,recusar'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $orc = DB::transaction(function () use ($token, $d, $request) {
            $orc = Orcamento::query()->where('token_publico', $token)->lockForUpdate()->firstOrFail();

            if (! $this->aguardandoResposta($orc)) {
                throw ValidationException::withMessages([
                    'orcamento' => $orc->validade->lt(today()) && $orc->status->emAberto()
                        ? 'Este orçamento venceu. Fale com a oficina para receber uma proposta atualizada.'
                        : 'Este orçamento já foi respondido.',
                ]);
            }

            $aprovou = $d['acao'] === 'aprovar';
            $orc->update([
                'status' => $aprovou ? StatusOrcamento::Aprovado : StatusOrcamento::Recusado,
                'respondido_em' => now(),
                'resposta_ip' => $request->ip(),
                'motivo_recusa' => $aprovou ? null : (trim($d['motivo'] ?? '') ?: null),
            ]);

            return $orc;
        });

        $orc->load(['itens', 'cliente', 'veiculo']);
        $aprovou = $orc->status === StatusOrcamento::Aprovado;
        Equipe::alertar(new AlertaEquipe(
            $aprovou ? 'orcamento_aprovado' : 'orcamento_recusado',
            "Orçamento {$orc->numeroFormatado()} ".($aprovou ? 'aprovado' : 'recusado').' pelo cliente',
            "{$orc->cliente->nome} ".($aprovou ? 'aprovou' : 'recusou')." pelo link o orçamento do veículo {$orc->veiculo->descricao()}"
                .' (R$ '.number_format($orc->total(), 2, ',', '.').').'
                .(! $aprovou && $orc->motivo_recusa ? " Motivo: {$orc->motivo_recusa}" : ''),
            [],
            "/orcamentos/{$orc->id}",
        ));

        return response()->json($this->dados($orc));
    }

    private function buscar(string $token): Orcamento
    {
        return Orcamento::query()
            ->with(['itens', 'cliente:id,nome', 'veiculo:id,placa,marca,modelo,ano'])
            ->where('token_publico', $token)
            ->firstOrFail();
    }

    private function aguardandoResposta(Orcamento $orc): bool
    {
        return $orc->status->emAberto() && $orc->validade->gte(today());
    }

    /** Somente o que aparece na proposta: nada de ids internos, custos ou dados de contato do cliente */
    private function dados(Orcamento $orc): array
    {
        $oficina = OficinaConfig::atual();

        return [
            'numero' => $orc->numeroFormatado(),
            'status' => $orc->status->value,
            'aguardando_resposta' => $this->aguardandoResposta($orc),
            'vencido' => $orc->validade->lt(today()),
            'respondido_em' => $orc->respondido_em?->toIso8601String(),
            'cliente' => strtok($orc->cliente->nome, ' '),
            'veiculo' => $orc->veiculo->descricao(),
            'data_emissao' => $orc->data_emissao->toDateString(),
            'validade' => $orc->validade->toDateString(),
            'solicitacao' => $orc->solicitacao,
            'diagnostico' => $orc->diagnostico,
            'prazo_execucao' => $orc->prazo_execucao,
            'forma_pagamento' => $orc->forma_pagamento,
            'condicoes' => $orc->condicoes,
            'itens' => $orc->itens->map(fn ($i) => [
                'tipo' => $i->tipo,
                'descricao' => $i->descricao,
                'quantidade' => (float) $i->quantidade,
                'valor_unitario' => (float) $i->valor_unitario,
            ])->values(),
            'subtotal' => $orc->subtotal(),
            'desconto' => (float) $orc->desconto,
            'total' => $orc->total(),
            'oficina' => [
                'nome' => $oficina->nome,
                'telefone' => $oficina->telefone,
                'email' => $oficina->email,
                'endereco' => $oficina->endereco,
                'logo' => $oficina->logo,
                'cor' => $oficina->cor_documento,
            ],
        ];
    }
}
