<?php

namespace App\Models;

use App\Enums\StatusOS;
use App\Models\Concerns\TemItens;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrdemServico extends Model
{
    use HasUuids, TemItens;

    protected $table = 'ordens_servico';

    protected $fillable = [
        'numero', 'cliente_id', 'veiculo_id', 'mecanico_id', 'status', 'data_abertura', 'data_previsao',
        'data_conclusao', 'km_entrada', 'defeito_relatado', 'diagnostico', 'observacoes', 'desconto',
        'forma_pagamento', 'estoque_baixado', 'agendamento_id', 'orcamento_id',
        'proxima_revisao', 'proxima_revisao_km', 'revisao_lembrada_em', 'vistoria',
    ];

    protected $appends = ['total'];

    /** Fotos da vistoria vão em toda resposta da OS (são só id e legenda; o arquivo sai por rota própria) */
    protected $with = ['fotos'];

    protected function casts(): array
    {
        return [
            'status' => StatusOS::class,
            'data_abertura' => 'date:Y-m-d',
            'data_previsao' => 'date:Y-m-d',
            'data_conclusao' => 'date:Y-m-d',
            'km_entrada' => 'integer',
            'numero' => 'integer',
            'desconto' => 'float',
            'estoque_baixado' => 'boolean',
            'proxima_revisao' => 'date:Y-m-d',
            'proxima_revisao_km' => 'integer',
            'revisao_lembrada_em' => 'datetime',
            'vistoria' => 'array',
        ];
    }

    /**
     * OS concluídas cuja próxima revisão vence até daqui a $dias dias (ou venceu há até 60),
     * ainda não lembradas e sem visita mais nova do mesmo carro.
     */
    public function scopeRevisoesPendentes(Builder $q, int $dias = 15): Builder
    {
        return $q->whereIn('status', [StatusOS::Concluida, StatusOS::Entregue])
            ->whereNull('revisao_lembrada_em')
            ->whereBetween('proxima_revisao', [today()->subDays(60), today()->addDays($dias)])
            ->whereNotExists(fn ($s) => $s->from('ordens_servico as nova')
                ->whereColumn('nova.veiculo_id', 'ordens_servico.veiculo_id')
                ->whereColumn('nova.numero', '>', 'ordens_servico.numero')
                ->where('nova.status', '!=', StatusOS::Cancelada->value))
            ->orderBy('proxima_revisao');
    }

    public function fotos(): HasMany
    {
        return $this->hasMany(OsFoto::class, 'os_id')->orderBy('created_at');
    }

    protected static function booted(): void
    {
        // o banco apaga as linhas em cascata, mas os arquivos ficariam órfãos no disco
        static::deleting(fn (OrdemServico $os) => $os->fotos()->get()->each->delete());
    }

    public function itens(): HasMany
    {
        return $this->hasMany(OrdemItem::class, 'documento_id')->orderBy('ordem');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function veiculo(): BelongsTo
    {
        return $this->belongsTo(Veiculo::class);
    }

    public function mecanico(): BelongsTo
    {
        return $this->belongsTo(Funcionario::class, 'mecanico_id');
    }

    /** Recebimentos da OS: entrada, parcelas e saldo */
    public function lancamentos(): HasMany
    {
        return $this->hasMany(Lancamento::class, 'os_id');
    }

    /** Soma já lançada no financeiro (paga ou não) */
    public function totalLancado(?string $excetoId = null): float
    {
        return round((float) $this->lancamentos()->where('tipo', 'receita')->when($excetoId, fn ($q) => $q->whereKeyNot($excetoId))->sum('valor'), 2);
    }
}
