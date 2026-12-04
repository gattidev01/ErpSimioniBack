<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Envia por e-mail as falhas do sistema (API, jobs, banco de dados).
 *
 * - Envio síncrono por SMTP: não depende da fila nem do MySQL (funciona com o banco fora do ar).
 * - Falhas iguais são agrupadas por N minutos (cache em arquivo, também independe do banco).
 * - Nunca lança exceção: um alerta que falha não pode derrubar a requisição.
 */
class AlertaFalha
{
    private static bool $enviando = false;

    public static function excecao(Throwable $e, ?string $origem = null, array $contexto = []): void
    {
        $origem ??= self::origemAtual();
        $chave = $e::class.'|'.$e->getFile().':'.$e->getLine();

        $linhas = [
            'Origem: '.$origem,
            'Erro: '.$e::class,
            'Mensagem: '.Str::limit($e->getMessage(), 1500),
            'Local: '.$e->getFile().':'.$e->getLine(),
        ];
        foreach ($contexto as $k => $v) {
            $linhas[] = $k.': '.(is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE));
        }
        $linhas[] = '';
        $linhas[] = 'Rastreamento:';
        $linhas[] = Str::limit($e->getTraceAsString(), 6000);

        self::enviar(
            Str::limit(class_basename($e).': '.$e->getMessage(), 120),
            implode("\n", $linhas),
            $chave,
        );
    }

    public static function mensagem(string $assunto, string $texto, ?string $chave = null): void
    {
        self::enviar($assunto, $texto, $chave ?? $assunto);
    }

    private static function enviar(string $assunto, string $texto, string $chave): void
    {
        $para = config('oficina.alerta_erros_email');
        if (! $para || self::$enviando || app()->runningUnitTests()) {
            return;
        }

        self::$enviando = true; // evita laço: erro ao enviar o alerta gerando outro alerta
        try {
            $minutos = max(1, (int) config('oficina.alerta_erros_intervalo', 15));
            $cache = Cache::store('file');
            $id = 'alerta-falha:'.sha1($chave);
            $repeticoes = (int) $cache->get($id.':qtd', 0);
            if (! $cache->add($id, true, now()->addMinutes($minutos))) {
                $cache->put($id.':qtd', $repeticoes + 1, now()->addDay());

                return; // já avisado há pouco: só conta
            }
            $cache->forget($id.':qtd');

            $ambiente = config('app.name').' ('.app()->environment().')';
            $corpo = "Falha registrada em {$ambiente}\n"
                .'Quando: '.now()->timezone('America/Sao_Paulo')->format('d/m/Y H:i:s')."\n"
                .($repeticoes > 0 ? "Repetições do mesmo erro desde o último aviso: {$repeticoes}\n" : '')
                ."\n".$texto."\n\n"
                ."— Aviso automático. Falhas iguais são agrupadas por {$minutos} minutos.";

            Mail::mailer(config('mail.default'))->raw($corpo, function ($m) use ($para, $assunto) {
                $m->to(array_map('trim', explode(',', $para)))->subject('[ERP] '.$assunto);
            });
        } catch (Throwable $falha) {
            // sem e-mail: deixa ao menos registrado no log
            try {
                logger()->channel('single')->error('Não foi possível enviar o alerta de falha: '.$falha->getMessage());
            } catch (Throwable) {
            }
        } finally {
            self::$enviando = false;
        }
    }

    private static function origemAtual(): string
    {
        if (app()->runningInConsole()) {
            $args = $_SERVER['argv'] ?? [];

            return 'Console/fila: '.implode(' ', array_slice($args, 1, 3));
        }
        $r = request();

        return 'API: '.$r->method().' '.$r->path().($r->user() ? ' (usuário #'.$r->user()->id.')' : '');
    }
}
