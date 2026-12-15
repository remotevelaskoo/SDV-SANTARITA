<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// AJ-006, fatia 7: vencimento das visitas de turista e revogação nos terminais.
// Só roda com `schedule:run` no cron do servidor. A retentativa dos pedidos
// é feita por `integracoes:despachar`, agendado logo abaixo (docs/015).
Schedule::command('acessos:processar-vencimentos')->everyMinute()->withoutOverlapping();

// Retentativa dos envios ao terminal (cadastro e foto) que falharam de forma
// passageira. Sem pendência, é uma consulta rápida e termina.
Schedule::command('integracoes:despachar')->everyMinute()->withoutOverlapping();

// ADR-018: somente conexões de saída. Desligado até configurar o portal isolado.
Schedule::command('pre-cadastro:sincronizar-nuvem')
    ->everyMinute()->withoutOverlapping(60)
    ->when(fn () => (bool) config('pre_cadastro_nuvem.enabled'));

// Painel de gestão na nuvem (PO 15/11/2026): totais do dia a cada 5 minutos,
// por conexão de saída. Desligado até configurar SDV_GESTAO_NUVEM_ENABLED.
Schedule::command('gestao:publicar-metricas')
    ->everyFiveMinutes()->withoutOverlapping(10)
    ->when(fn () => (bool) config('pre_cadastro_nuvem.gestao_enabled'));

// Histórico de passagens nas faciais: lê os eventos de cada terminal ativo.
// Intervalo em SDV_INTEGRACAO_COLETA_EVENTOS_MINUTOS (padrão 2; 0 desliga).
Schedule::command('integracoes:coletar-passagens')
    ->cron('*/'.max(1, (int) config('integracoes.coleta_eventos_minutos')).' * * * *')
    ->withoutOverlapping(10)
    ->when(fn () => (int) config('integracoes.coleta_eventos_minutos') > 0);
