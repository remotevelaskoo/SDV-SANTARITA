<?php

namespace App\Integracoes\Aplicacao;

use App\Integracoes\Dominio\Enums\Capacidade;
use App\Integracoes\Dominio\Enums\EstadoOutbox;
use App\Integracoes\Dominio\Enums\OperacaoIntegracao;
use App\Integracoes\Dominio\Enums\ResultadoEquipamento;
use App\Integracoes\Dominio\Enums\StatusEquipamento;
use App\Models\Equipamento;
use App\Models\OperacaoIntegracao as Operacao;
use Illuminate\Support\Carbon;

/**
 * Agenda a leitura periódica das passagens de cada terminal ativo (histórico
 * de acesso). Passa pela outbox como qualquer operação: a coleta seguinte
 * parte do cursor devolvido pela última coleta confirmada, e a deduplicação
 * pelo identificador do evento impede repetição no histórico.
 *
 * Terminal ainda sem a capacidade registrada recebe, no máximo uma vez por
 * dia, uma consulta de capacidades: assim a coleta começa sozinha depois da
 * atualização do sistema, sem precisar de clique na tela de equipamentos.
 */
class ColetaPassagensTerminais
{
    public const ORIGEM = 'coleta_automatica';

    public function __construct(private DiagnosticoEquipamento $diagnostico, private OutboxIntegracao $outbox) {}

    /** @return array{coletas: int, consultas: int} */
    public function agendar(Equipamento $equipamento): array
    {
        if ($equipamento->status !== StatusEquipamento::Ativo) {
            return ['coletas' => 0, 'consultas' => 0];
        }

        if (! $equipamento->suporta(Capacidade::ColetarEventos)) {
            $this->diagnostico->consultarCapacidades($equipamento, chave: 'capacidades-coleta:'.$equipamento->id.':'.now()->format('Y-m-d'));

            return ['coletas' => 0, 'consultas' => 1];
        }

        // Uma coleta por vez por terminal: a anterior ainda na fila basta.
        $emAndamento = Operacao::query()
            ->where('equipamento_id', $equipamento->id)
            ->where('operacao', OperacaoIntegracao::ColetarEventos->value)
            ->whereIn('estado', [...EstadoOutbox::elegiveis(), EstadoOutbox::Processando->value])
            ->exists();
        if ($emAndamento) {
            return ['coletas' => 0, 'consultas' => 0];
        }

        $minutos = max(1, (int) config('integracoes.coleta_eventos_minutos', 2));
        $janela = intdiv(now()->getTimestamp(), $minutos * 60);
        $cursor = $this->cursor($equipamento);
        // Tentativa única: a próxima coleta periódica é a retentativa natural, e
        // terminal fora do ar não deve encher a fila de intervenção.
        $this->outbox->registrar(
            $equipamento,
            OperacaoIntegracao::ColetarEventos,
            ['cursor' => $cursor],
            // O cursor entra na chave: rodar de novo na mesma janela, depois de
            // uma coleta que avançou o cursor, é outra leitura e não um conflito.
            'coleta-passagens:'.$equipamento->id.':'.$janela.':'.substr(hash('sha256', (string) $cursor), 0, 12),
            agregadoTipo: 'equipamento',
            agregadoId: $equipamento->id,
            origem: self::ORIGEM,
            maxTentativas: 1,
        );

        return ['coletas' => 1, 'consultas' => 0];
    }

    /** Quando o terminal foi lido com sucesso pela última vez. */
    public function ultimaLeitura(?string $equipamentoId = null): ?Carbon
    {
        $valor = Operacao::query()
            ->where('operacao', OperacaoIntegracao::ColetarEventos->value)
            ->where('resultado', ResultadoEquipamento::Confirmado->value)
            ->when($equipamentoId !== null, fn ($q) => $q->where('equipamento_id', $equipamentoId))
            ->max('processado_em');

        return $valor !== null ? Carbon::parse($valor) : null;
    }

    /** Cursor da última coleta confirmada deste terminal. */
    public function cursor(Equipamento $equipamento): ?string
    {
        $ultima = Operacao::query()
            ->where('equipamento_id', $equipamento->id)
            ->where('operacao', OperacaoIntegracao::ColetarEventos->value)
            ->where('resultado', ResultadoEquipamento::Confirmado->value)
            ->latest('updated_at')
            ->first();

        $cursor = $ultima?->resultado_dados['cursor'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
