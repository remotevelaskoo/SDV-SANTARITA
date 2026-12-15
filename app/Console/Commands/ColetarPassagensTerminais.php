<?php

namespace App\Console\Commands;

use App\Integracoes\Aplicacao\ColetaPassagensTerminais;
use App\Models\Equipamento;
use App\Models\Implantacao;
use App\Support\ImplantacaoContext;
use Illuminate\Console\Command;

class ColetarPassagensTerminais extends Command
{
    protected $signature = 'integracoes:coletar-passagens';

    protected $description = 'Agenda a leitura das passagens registradas em cada terminal facial ativo (histórico de acesso)';

    public function handle(ColetaPassagensTerminais $coleta): int
    {
        $coletas = $consultas = 0;

        Implantacao::query()->where('status', 'ativa')->each(function (Implantacao $implantacao) use ($coleta, &$coletas, &$consultas) {
            ImplantacaoContext::executarNo($implantacao, function () use ($coleta, &$coletas, &$consultas) {
                Equipamento::query()->terminais()->where('status', 'ativo')->each(function (Equipamento $equipamento) use ($coleta, &$coletas, &$consultas) {
                    $resultado = $coleta->agendar($equipamento);
                    $coletas += $resultado['coletas'];
                    $consultas += $resultado['consultas'];
                });
            });
        });

        $this->info("{$coletas} coleta(s) agendada(s); {$consultas} consulta(s) de capacidades.");

        return self::SUCCESS;
    }
}
