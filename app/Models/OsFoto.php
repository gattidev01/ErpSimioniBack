<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Foto da vistoria de entrada (arquivo no disco local, nunca público) */
class OsFoto extends Model
{
    use HasUuids;

    protected $table = 'os_fotos';

    protected $fillable = ['os_id', 'arquivo', 'legenda', 'user_id'];

    protected $hidden = ['arquivo', 'user_id'];

    protected static function booted(): void
    {
        // apaga o arquivo junto com o registro
        static::deleted(fn (OsFoto $f) => Storage::disk('local')->delete($f->arquivo));
    }

    public function ordem(): BelongsTo
    {
        return $this->belongsTo(OrdemServico::class, 'os_id');
    }
}
