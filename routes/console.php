<?php

use App\Jobs\AlertarContasVencidas;
use App\Jobs\AlertarEstoqueBaixo;
use App\Jobs\AlertarRevisoes;
use App\Jobs\EnviarLembretesAgendamento;
use App\Jobs\ExpirarOrcamentos;
use App\Jobs\GerarBackup;
use App\Jobs\LimparArquivosAntigos;
use App\Support\AlertaFalha;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
| Rotinas automáticas. Precisam do agendador rodando:
|   desenvolvimento: php artisan schedule:work
|   produção:        php artisan schedule:run a cada minuto (Agendador de Tarefas do Windows / cron)
| Os jobs vão para a fila, processada por: php artisan queue:work
*/

Schedule::job(new ExpirarOrcamentos)->dailyAt('00:10')->name('expirar-orcamentos');
Schedule::job(new GerarBackup)->dailyAt(config('oficina.backup_horario', '02:00'))->name('backup-diario');
Schedule::job(new LimparArquivosAntigos)->dailyAt('03:00')->name('limpar-arquivos');
Schedule::job(new AlertarContasVencidas)->dailyAt('07:00')->name('alerta-contas');
Schedule::job(new AlertarEstoqueBaixo)->dailyAt('07:05')->name('alerta-estoque');
Schedule::job(new AlertarRevisoes)->weeklyOn(1, '07:10')->name('alerta-revisoes');
Schedule::job(new EnviarLembretesAgendamento)->dailyAt(config('oficina.lembrete_horario', '18:00'))->name('lembretes-agendamento');

// Monitor: a cada 5 min confere se o banco responde e se a fila está andando; avisa por e-mail se não.
Artisan::command("oficina:saude", function () {
    try {
        DB::select("select 1");
    } catch (Throwable $e) {
        AlertaFalha::excecao($e, "Monitor: banco de dados fora do ar");
        $this->error("Banco indisponível: ".$e->getMessage());

        return 1;
    }
    $parados = DB::table("jobs")->whereNull("reserved_at")->where("available_at", "<", now()->subMinutes(15)->getTimestamp())->count();
    if ($parados > 0) {
        AlertaFalha::mensagem("Fila parada: {$parados} job(s) esperando há mais de 15 min",
            "Há {$parados} job(s) na fila sem processar há mais de 15 minutos. Verifique o serviço \"fila\" (queue:work).", "fila-parada");
    }
    $this->info("ok");

    return 0;
})->purpose("Verifica banco e fila e avisa por e-mail se algo estiver fora do ar");

Schedule::command("oficina:saude")->everyFiveMinutes()->name("monitor-saude");

// Teste do alerta: php artisan oficina:testar-alerta
Artisan::command("oficina:testar-alerta", function () {
    $para = config("oficina.alerta_erros_email");
    if (! $para) {
        $this->error("ALERTA_ERROS_EMAIL não configurado.");

        return 1;
    }
    AlertaFalha::excecao(new RuntimeException("Teste do alerta de falhas (pode ignorar)"), "Teste manual", ["Hora" => now()->toDateTimeString()]);
    $this->info("Alerta de teste enviado para {$para} (confira também storage/logs se não chegar).");

    return 0;
})->purpose("Envia um alerta de falha de teste por e-mail");

// Executa uma rotina na hora, sem esperar o horário (útil para testar)
Artisan::command('oficina:rotina {nome : expirar|backup|limpar|contas|estoque|lembretes|revisoes}', function (string $nome) {
    $job = match ($nome) {
        'expirar' => new ExpirarOrcamentos,
        'backup' => new GerarBackup,
        'limpar' => new LimparArquivosAntigos,
        'contas' => new AlertarContasVencidas,
        'estoque' => new AlertarEstoqueBaixo,
        'lembretes' => new EnviarLembretesAgendamento,
        'revisoes' => new AlertarRevisoes,
        default => null,
    };
    if (! $job) {
        $this->error("Rotina desconhecida: {$nome}");

        return 1;
    }
    dispatch($job);
    $this->info("Rotina \"{$nome}\" enviada para a fila. Rode \"php artisan queue:work\" para processar.");

    return 0;
})->purpose('Dispara uma rotina automática da oficina imediatamente');
