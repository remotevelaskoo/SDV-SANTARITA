<?php

namespace App\Acesso\Aplicacao;

use App\Acesso\Dominio\ResultadoEnvioFacial;
use App\Acesso\Dominio\ResultadoEnvioFacialTodos;
use App\Integracoes\Aplicacao\FabricaContextoEquipamento;
use App\Integracoes\Aplicacao\OutboxIntegracao;
use App\Integracoes\Aplicacao\SincronizacaoCredenciais;
use App\Integracoes\Aplicacao\TurnosOperacionais;
use App\Integracoes\Dominio\Dados\CredencialParaSincronizar;
use App\Integracoes\Dominio\Enums\Capacidade;
use App\Integracoes\Dominio\Enums\Direcao;
use App\Integracoes\Dominio\Enums\EstadoOutbox;
use App\Integracoes\Dominio\Enums\EstadoSincronizacao;
use App\Integracoes\Dominio\Enums\OperacaoIntegracao;
use App\Integracoes\Dominio\Enums\ResultadoEquipamento;
use App\Integracoes\Dominio\Enums\StatusEquipamento;
use App\Integracoes\Dominio\Excecoes\RegraIntegracaoViolada;
use App\Integracoes\Infra\RegistroAdaptadores;
use App\Models\AutorizacaoAcesso;
use App\Models\CredencialAcesso;
use App\Models\CredencialSincronizacao;
use App\Models\Equipamento;
use App\Models\EquipamentoEventoRecebido;
use App\Models\FotoFacialSincronizacao;
use App\Models\OperacaoIntegracao as Operacao;
use App\Models\Pessoa;
use App\Models\PessoaArquivo;
use App\Models\Posto;
use App\Models\ReferenciaExterna;
use App\Models\User;
use App\Models\Vinculo;
use App\Services\AuditService;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Envio de uma pessoa já salva a um terminal facial (AJ-006, fatias 6 e 7).
 *
 * - só pessoa salva e com autorização vigente no SDV (RN-040); o terminal
 *   nunca decide quem pode entrar;
 * - o pedido vai pela outbox com chave idempotente: clicar duas vezes ou
 *   repetir com o mesmo conteúdo não cria um segundo comando;
 * - é cadastro no terminal, não abertura: nada aqui aciona relé;
 * - nenhum template é gerado ou guardado pelo SDV.
 *
 * AJ-010 (ADR-013 1.1.0): depois do cadastro, a foto atual da pessoa vira
 * um segundo pedido, com estado próprio. Ela só vai ao terminal com a flag
 * `integracoes.foto_facial_habilitada` e a capacidade `credencial_facial`
 * homologada; caso contrário fica salva no SDV e o envio aparece como
 * pendente de habilitação. "Cadastro confirmado" nunca é "face sincronizada".
 */
class EnvioFacial
{
    /** Estados em que um pedido igual já está a caminho ou concluído. */
    private const ESTADOS_EM_CURSO = [
        EstadoSincronizacao::Aguardando,
        EstadoSincronizacao::Processando,
        EstadoSincronizacao::Enviado,
        EstadoSincronizacao::Sincronizado,
        EstadoSincronizacao::AtualizacaoPendente,
    ];

    public function __construct(
        private AutorizacoesAcesso $autorizacoes,
        private SincronizacaoCredenciais $sincronizacao,
        private RegistroAdaptadores $adaptadores,
        private TurnosOperacionais $turnos,
        private AuditService $audit,
        private OutboxIntegracao $outbox,
        private FabricaContextoEquipamento $contextos,
    ) {}

    /**
     * Terminais que podem receber cadastro agora: ativos, com ponto vigente
     * e adaptador permitido. Os do posto do turno vêm primeiro.
     *
     * @return Collection<int, array{id: string, nome: string, ponto: string, do_posto: bool, simulador: bool}>
     */
    public function terminaisPara(User $operador): Collection
    {
        $turno = $this->turnos->turnoAtivo($operador);
        $pontosDoPosto = $turno !== null
            ? (Posto::query()->find($turno->posto_id)?->pontosVigentes()->pluck('pontos_acesso.id')->all() ?? [])
            : [];

        return Equipamento::query()
            ->terminais()
            ->where('status', StatusEquipamento::Ativo->value)
            ->whereHas('vinculoVigente')
            ->with('vinculoVigente.pontoAcesso')
            ->orderBy('nome')
            ->get()
            ->filter(fn (Equipamento $terminal) => $this->adaptadores->permitido($terminal->adaptador))
            ->map(fn (Equipamento $terminal) => [
                'id' => $terminal->id,
                'nome' => $terminal->nome,
                'ponto' => $terminal->vinculoVigente->pontoAcesso->nome,
                'do_posto' => in_array($terminal->vinculoVigente->ponto_acesso_id, $pontosDoPosto, true),
                'simulador' => $terminal->adaptador === 'simulador',
            ])
            ->sortBy(fn (array $t) => ($t['do_posto'] ? '0' : '1').$t['nome'])
            ->values();
    }

    /**
     * Regra do PO (14/11/2026): liberar alguém para a facial exige o caixa
     * aberto de quem libera, para todo perfil e todo tipo de contribuição
     * (paga, não contribui ou isento). Sem caixa, a portaria só consulta.
     * Evita liberação sem registro no caixa (desvio interno).
     */
    public const MENSAGEM_CAIXA_FECHADO = 'Abra o caixa do seu posto para liberar a entrada. Sem caixa aberto, a portaria só consulta.';

    public function caixaFechadoPara(User $operador): bool
    {
        return $this->turnos->caixaAberto($operador) === null;
    }

    /**
     * Regra do PO (15/11/2026): todo envio à facial vai para TODOS os
     * terminais faciais ativos, com o mesmo cadastro, validade e foto. Assim a
     * pessoa passa em qualquer entrada do condomínio.
     */
    public function enviarParaTodos(Pessoa $pessoa, User $ator, ?AutorizacaoAcesso $autorizacao = null): ResultadoEnvioFacialTodos
    {
        if ($this->caixaFechadoPara($ator)) {
            return new ResultadoEnvioFacialTodos([], $this->recusar($pessoa, '', 'caixa_fechado', self::MENSAGEM_CAIXA_FECHADO));
        }
        $terminais = $this->terminaisPara($ator);
        if ($terminais->isEmpty()) {
            return ResultadoEnvioFacialTodos::semTerminal();
        }

        $autorizacao ??= rescue(fn () => $this->autorizacaoPara($pessoa, $ator), null, false);
        $itens = [];
        foreach ($terminais as $terminal) {
            $itens[] = ['id' => $terminal['id'], 'nome' => $terminal['nome'], 'resultado' => $this->enviar($pessoa, $terminal['id'], $ator, $autorizacao)];
        }

        return new ResultadoEnvioFacialTodos($itens);
    }

    /**
     * Botão "Sincronizar com as faciais" da ficha da pessoa (PO, 16/12/2026).
     *
     * Reenvia o que o SDV já autoriza a todas as faciais ativas: serve para a
     * facial que ficou sem o cadastro, para a que estava fora da rede e para
     * a que acabou de ser instalada. Não cria liberação nova:
     * - quem já foi enviado alguma vez com a autorização atual é sincronizado
     *   sem exigir caixa aberto (é correção, não liberação);
     * - quem nunca foi enviado com a autorização atual segue a regra normal
     *   da liberação, com caixa aberto (regra do PO de 14/11/2026).
     * Cada terminal continua com as próprias travas (relógio, pessoa
     * bloqueada, autorização vigente) e com a idempotência do envio.
     */
    public function sincronizar(Pessoa $pessoa, User $ator): ResultadoEnvioFacialTodos
    {
        if ($pessoa->status === SituacaoPessoa::STATUS_BLOQUEADO) {
            return new ResultadoEnvioFacialTodos([], $this->recusar($pessoa, '', 'pessoa_bloqueada', 'Pessoa bloqueada: não é enviada às faciais até ser desbloqueada.'));
        }
        if ($pessoa->status !== 'ativo') {
            return new ResultadoEnvioFacialTodos([], $this->recusar($pessoa, '', 'pessoa_inativa', 'A pessoa não está ativa no SDV.'));
        }

        try {
            $autorizacao = $this->autorizacaoPara($pessoa, $ator);
        } catch (RegraIntegracaoViolada $e) {
            return new ResultadoEnvioFacialTodos([], $this->recusar($pessoa, '', $e->codigo, $e->getMessage()));
        }
        if ($autorizacao === null || ! $autorizacao->vigente()) {
            return new ResultadoEnvioFacialTodos([], $this->recusar($pessoa, '', 'sem_autorizacao', 'A pessoa não tem autorização vigente. Confira o vínculo com o imóvel ou registre a visita.'));
        }

        if (! $this->jaEnviada($autorizacao)) {
            return $this->enviarParaTodos($pessoa, $ator, $autorizacao);
        }

        $terminais = $this->terminaisPara($ator);
        if ($terminais->isEmpty()) {
            return ResultadoEnvioFacialTodos::semTerminal();
        }

        $this->audit->record(
            action: 'facial_sincronizacao_solicitada',
            module: 'pessoas',
            entityType: 'pessoas',
            entityId: $pessoa->id,
            metadata: ['autorizacao_id' => $autorizacao->id, 'terminais' => $terminais->pluck('id')->all()],
        );

        $itens = [];
        foreach ($terminais as $terminal) {
            $itens[] = ['id' => $terminal['id'], 'nome' => $terminal['nome'], 'resultado' => $this->enviar($pessoa, $terminal['id'], $ator, $autorizacao, exigirCaixa: false)];
        }

        return new ResultadoEnvioFacialTodos($itens);
    }

    /** A credencial da autorização atual já foi pedida a algum terminal? */
    private function jaEnviada(AutorizacaoAcesso $autorizacao): bool
    {
        return CredencialSincronizacao::query()
            ->whereIn('credencial_id', CredencialAcesso::query()->where('autorizacao_id', $autorizacao->id)->select('id'))
            ->exists();
    }

    /**
     * Situação da pessoa em cada facial ativa, inclusive nas que ainda não
     * receberam nada (para a ficha mostrar onde falta).
     *
     * @return Collection<int, array{id: string, nome: string, ponto: string, estado: string, foto: ?string, erro: ?string, atualizado: ?string}>
     */
    public function situacaoNasFaciais(Pessoa $pessoa, User $operador): Collection
    {
        $credenciais = CredencialAcesso::query()->where('pessoa_id', $pessoa->id)->pluck('id');
        $vigente = rescue(fn () => $this->autorizacoes->vigentePara($pessoa), null, false);
        $credencialAtual = $vigente !== null
            ? CredencialAcesso::query()->where('autorizacao_id', $vigente->id)->where('tipo', CredencialAcesso::TIPO_CADASTRO)->value('id')
            : null;

        $sincronizacoes = CredencialSincronizacao::query()->whereIn('credencial_id', $credenciais)->latest('updated_at')->get();
        $fotos = FotoFacialSincronizacao::query()->where('pessoa_id', $pessoa->id)->get()
            ->keyBy(fn (FotoFacialSincronizacao $f) => $f->equipamento_id.'|'.$f->credencial_id);

        return $this->terminaisPara($operador)->map(function (array $terminal) use ($sincronizacoes, $fotos, $credencialAtual): array {
            $doTerminal = $sincronizacoes->where('equipamento_id', $terminal['id']);
            $registro = $credencialAtual !== null ? $doTerminal->firstWhere('credencial_id', $credencialAtual) : $doTerminal->first();

            return [
                'id' => $terminal['id'],
                'nome' => $terminal['nome'],
                'ponto' => $terminal['ponto'],
                'estado' => $registro?->estado->value ?? 'nao_enviado',
                'foto' => $registro !== null ? $fotos->get($terminal['id'].'|'.$registro->credencial_id)?->estado->value : null,
                'erro' => $registro?->erro_sanitizado,
                'atualizado' => $registro?->updated_at?->format('d/m/Y H:i'),
            ];
        });
    }

    public function enviar(Pessoa $pessoa, string $terminalId, User $ator, ?AutorizacaoAcesso $autorizacao = null, bool $exigirCaixa = true): ResultadoEnvioFacial
    {
        if ($exigirCaixa && $this->caixaFechadoPara($ator)) {
            return $this->recusar($pessoa, $terminalId, 'caixa_fechado', self::MENSAGEM_CAIXA_FECHADO);
        }

        $terminal = $this->terminaisPara($ator)->firstWhere('id', $terminalId) !== null
            ? Equipamento::query()->terminais()->with('vinculoVigente.pontoAcesso')->find($terminalId)
            : null;
        if ($terminal === null) {
            return $this->recusar($pessoa, $terminalId, 'terminal_indisponivel', 'Escolha um terminal ativo e vinculado a um ponto de acesso.');
        }
        if ($pessoa->status === SituacaoPessoa::STATUS_BLOQUEADO) {
            return $this->recusar($pessoa, $terminal->id, 'pessoa_bloqueada', 'Pessoa bloqueada: não é enviada às faciais até ser desbloqueada.');
        }
        if ($pessoa->status !== 'ativo') {
            return $this->recusar($pessoa, $terminal->id, 'pessoa_inativa', 'A pessoa não está ativa no SDV.');
        }

        try {
            $autorizacao ??= $this->autorizacaoPara($pessoa, $ator);
        } catch (RegraIntegracaoViolada $e) {
            return $this->recusar($pessoa, $terminal->id, $e->codigo, $e->getMessage());
        }
        if ($autorizacao === null) {
            return $this->recusar($pessoa, $terminal->id, 'sem_autorizacao', 'A pessoa não tem autorização vigente. Confira o vínculo com o imóvel ou registre a visita.');
        }
        if ($autorizacao->pessoa_id !== $pessoa->id || ! $autorizacao->vigente()) {
            return $this->recusar($pessoa, $terminal->id, 'autorizacao_encerrada', 'A autorização desta pessoa está encerrada. Uma nova visita precisa de nova autorização.');
        }

        $avisos = [];
        if ($autorizacao->tipo === AutorizacaoAcesso::TIPO_TURISTA) {
            $relogio = $this->conferirRelogio($terminal);
            if ($relogio['bloqueio'] !== null) {
                return $this->recusar($pessoa, $terminal->id, $relogio['bloqueio'][0], $relogio['bloqueio'][1]);
            }
            $avisos = $relogio['avisos'];
            if (! $terminal->suporta(Capacidade::ValidadeNativa)) {
                $avisos[] = 'Este terminal não aplica sozinho o fim da validade: o SDV pede a remoção no fim da visita e repete o pedido se o terminal estiver sem comunicação.';
            }
        }

        $credencial = $this->autorizacoes->credencialDe($autorizacao);
        $dados = new CredencialParaSincronizar(
            credencialId: $credencial->id,
            tipo: CredencialAcesso::TIPO_CADASTRO,
            titularReferencia: $pessoa->id,
            nomeExibicao: $pessoa->nomeExibicao(),
            vigenciaInicio: DateTimeImmutable::createFromInterface($credencial->vigencia_inicio),
            vigenciaFim: $credencial->vigencia_fim !== null ? DateTimeImmutable::createFromInterface($credencial->vigencia_fim) : null,
            direcao: $terminal->direcao ?? Direcao::Entrada,
        );

        $existente = $this->pedidoIgualEmCurso($terminal, $credencial, $dados);
        if ($existente !== null && $this->estadoCadastro($terminal, $credencial) === EstadoSincronizacao::Sincronizado) {
            // Caso real de 15/11/2026: o SDV dizia "confirmado", mas o cadastro
            // tinha sumido do aparelho. Antes de dizer "já enviado", pergunta ao
            // terminal; se a pessoa (ou a face) não estiver lá, envia de novo.
            $noTerminal = $this->conferirNoTerminal($terminal, $credencial);
            if ($noTerminal['presente'] === false) {
                $existente = null;
                $this->marcarFotoParaReenvio($terminal, $credencial);
                $avisos[] = 'O terminal não tinha mais o cadastro desta pessoa. O SDV enviou de novo.';
            } elseif ($noTerminal['faces'] === 0 && $this->fotoConfirmada($terminal, $credencial)) {
                $this->marcarFotoParaReenvio($terminal, $credencial);
                $avisos[] = 'O terminal estava sem a face desta pessoa. O SDV enviou a foto de novo.';
            }
        }
        if ($existente !== null) {
            return $this->resultado($existente, $terminal, $credencial, 'ja_solicitado', $avisos)
                ->comFoto($this->solicitarFoto($pessoa, $terminal, $credencial, $ator));
        }

        try {
            $operacao = $this->sincronizacao->solicitarSincronizacao(
                $terminal,
                $dados,
                "envio-facial:{$credencial->id}:{$terminal->id}:".$this->proximaTentativa($terminal, $credencial),
                $ator,
            );
        } catch (RegraIntegracaoViolada $e) {
            return $this->recusar($pessoa, $terminal->id, $e->codigo, $e->getMessage());
        }

        $this->audit->record(
            action: 'facial_envio_solicitado',
            module: 'pessoas',
            entityType: 'pessoas',
            entityId: $pessoa->id,
            metadata: [
                'equipamento_id' => $terminal->id,
                'credencial_id' => $credencial->id,
                'autorizacao_id' => $autorizacao->id,
                'operacao_id' => $operacao->id,
                'tipo_autorizacao' => $autorizacao->tipo,
            ],
        );

        return $this->resultado($operacao, $terminal, $credencial, 'solicitado', $avisos)
            ->comFoto($this->solicitarFoto($pessoa, $terminal, $credencial, $ator));
    }

    /**
     * Segundo pedido do envio: a foto atual da pessoa (AJ-010). Idempotente por
     * credencial, terminal e versão da foto; a outbox leva só referências.
     *
     * @return array{situacao: string, estado: ?string, mensagem: string}
     */
    public function solicitarFoto(Pessoa $pessoa, Equipamento $terminal, CredencialAcesso $credencial, User $ator): array
    {
        $link = PessoaArquivo::query()
            ->where('pessoa_id', $pessoa->id)
            ->where('category', 'foto')
            ->where('is_current', true)
            ->with('file')
            ->latest('linked_at')
            ->first();
        if ($link === null || ! $link->file?->isAvailable()) {
            return ['situacao' => 'sem_foto', 'estado' => null, 'mensagem' => 'A pessoa não tem foto atual no SDV: o terminal recebe só o cadastro, sem face.'];
        }
        $arquivo = $link->file;

        $bloqueio = match (true) {
            ! config('integracoes.foto_facial_habilitada') => ['pendente_habilitacao', 'Foto salva no SDV; envio facial pendente de habilitação/homologação.'],
            ! $terminal->suporta(Capacidade::CredencialFacial) => ['pendente_homologacao', 'Foto salva no SDV; o envio de foto ainda não está homologado para este terminal.'],
            default => null,
        };

        $pedido = DB::transaction(function () use ($pessoa, $terminal, $credencial, $ator, $arquivo, $bloqueio): array {
            $registro = FotoFacialSincronizacao::query()->lockForUpdate()
                ->where('equipamento_id', $terminal->id)
                ->where('credencial_id', $credencial->id)
                ->first();

            if ($bloqueio !== null) {
                $this->registrarFoto($registro, $pessoa, $terminal, $credencial, $arquivo->id, $arquivo->checksum_sha256, EstadoSincronizacao::NaoEnviado, null, $bloqueio[1]);

                return ['situacao' => $bloqueio[0], 'estado' => EstadoSincronizacao::NaoEnviado->value, 'mensagem' => $bloqueio[1]];
            }

            if ($registro !== null && $registro->versao_foto === $arquivo->checksum_sha256 && in_array($registro->estado, self::ESTADOS_EM_CURSO, true)) {
                return ['situacao' => 'ja_solicitado', 'estado' => $registro->estado->value, 'mensagem' => 'O envio desta mesma foto já tinha sido pedido e não foi repetido.'];
            }

            try {
                $tentativa = Operacao::query()
                    ->where('equipamento_id', $terminal->id)
                    ->where('agregado_id', $credencial->id)
                    ->where('operacao', OperacaoIntegracao::EnviarFotoFacial->value)
                    ->count() + 1;
                $operacao = $this->outbox->registrar(
                    $terminal,
                    OperacaoIntegracao::EnviarFotoFacial,
                    [
                        'credencial_id' => $credencial->id,
                        'pessoa_id' => $pessoa->id,
                        'arquivo_id' => $arquivo->id,
                        'versao_arquivo' => $arquivo->checksum_sha256,
                    ],
                    "foto-facial:{$credencial->id}:{$terminal->id}:{$arquivo->checksum_sha256}:{$tentativa}",
                    agregadoTipo: 'credencial',
                    agregadoId: $credencial->id,
                    ator: $ator,
                    expiraEm: $credencial->vigencia_fim,
                );
            } catch (RegraIntegracaoViolada $e) {
                return ['situacao' => 'recusado', 'estado' => null, 'mensagem' => $e->getMessage()];
            }

            $this->registrarFoto($registro, $pessoa, $terminal, $credencial, $arquivo->id, $arquivo->checksum_sha256, EstadoSincronizacao::Aguardando, $operacao->id, null);
            $this->audit->record(
                action: 'facial_foto_envio_solicitado',
                module: 'pessoas',
                entityType: 'pessoas',
                entityId: $pessoa->id,
                classification: 'restrita',
                metadata: ['equipamento_id' => $terminal->id, 'credencial_id' => $credencial->id, 'arquivo_id' => $arquivo->id, 'operacao_id' => $operacao->id],
            );

            return ['situacao' => 'solicitado', 'estado' => EstadoSincronizacao::Aguardando->value, 'mensagem' => 'Envio da foto registrado; o terminal recebe a foto depois de confirmar o cadastro.'];
        });

        if (! in_array($pedido['situacao'], ['solicitado', 'ja_solicitado'], true)) {
            return $pedido;
        }

        // Com fila síncrona o processamento já aconteceu: mostrar o estado comprovado.
        $registro = FotoFacialSincronizacao::query()->where('equipamento_id', $terminal->id)->where('credencial_id', $credencial->id)->first();
        $estado = $registro?->estado->value ?? $pedido['estado'];
        $mensagem = match ($estado) {
            'sincronizado' => 'O terminal confirmou o recebimento da foto desta versão.',
            'falha', 'intervencao_necessaria' => 'O terminal não aceitou a foto: '.($registro->erro_sanitizado ?: 'motivo não informado').' Cadastro e foto continuam salvos no SDV.',
            'atualizacao_pendente' => 'O terminal não confirmou a foto. O SDV vai conferir antes de reenviar.',
            default => $pedido['mensagem'],
        };

        return ['situacao' => $pedido['situacao'], 'estado' => $estado, 'mensagem' => $mensagem];
    }

    /** Estado atual da foto num terminal, relido depois do processamento (para a tela). */
    public function estadoFoto(string $credencialId, string $terminalId): ?string
    {
        return FotoFacialSincronizacao::query()
            ->where('equipamento_id', $terminalId)
            ->where('credencial_id', $credencialId)
            ->first()?->estado->value;
    }

    /**
     * Situação da foto para a tela que acompanha o envio. Uma tentativa que
     * falhou e vai ser repetida aparece como tal, e não como "na fila".
     *
     * @return array{situacao: string, estado: ?string, mensagem: string}
     */
    public function acompanharFoto(string $credencialId, string $terminalId): array
    {
        $registro = FotoFacialSincronizacao::query()->where('equipamento_id', $terminalId)->where('credencial_id', $credencialId)->first();
        if ($registro === null) {
            return ['situacao' => 'sem_foto', 'estado' => null, 'mensagem' => 'Nenhum envio de foto registrado para este terminal.'];
        }

        $estado = $registro->estado->value;
        $operacao = $registro->ultima_operacao_id !== null ? Operacao::query()->find($registro->ultima_operacao_id) : null;
        if ($estado === EstadoSincronizacao::Aguardando->value && $operacao?->estado === EstadoOutbox::FalhaTemporaria) {
            return [
                'situacao' => 'tentativa_falhou',
                'estado' => $estado,
                'mensagem' => 'O terminal não recebeu a foto na tentativa '.$operacao->tentativas.' de '.$operacao->max_tentativas
                    .' ('.($operacao->erro_sanitizado ?: 'motivo não informado').'). O SDV tenta de novo sozinho em cerca de 1 minuto.',
            ];
        }

        return ['situacao' => 'solicitado', 'estado' => $estado, 'mensagem' => match ($estado) {
            'sincronizado' => 'O terminal confirmou o recebimento da foto desta versão.',
            'falha', 'intervencao_necessaria' => 'O terminal não aceitou a foto: '.($registro->erro_sanitizado ?: 'motivo não informado').' Cadastro e foto continuam salvos no SDV; envie de novo pela ficha da pessoa.',
            'atualizacao_pendente' => 'O terminal não confirmou a foto. O SDV vai conferir antes de reenviar.',
            'nao_enviado' => $registro->erro_sanitizado ?: 'Foto salva no SDV; envio facial pendente.',
            default => 'Foto na fila de envio ao terminal.',
        }];
    }

    private function registrarFoto(?FotoFacialSincronizacao $registro, Pessoa $pessoa, Equipamento $terminal, CredencialAcesso $credencial, string $arquivoId, string $versao, EstadoSincronizacao $estado, ?string $operacaoId, ?string $erro): void
    {
        $registro ??= new FotoFacialSincronizacao(['equipamento_id' => $terminal->id, 'credencial_id' => $credencial->id, 'versao' => 0]);
        $registro->forceFill([
            'pessoa_id' => $pessoa->id,
            'arquivo_id' => $arquivoId,
            'versao_foto' => $versao,
            'estado' => $estado,
            'ultima_operacao_id' => $operacaoId ?? $registro->ultima_operacao_id,
            'erro_sanitizado' => $erro,
            'versao' => ($registro->versao ?? 0) + 1,
        ])->save();
    }

    /**
     * Situação da pessoa em cada terminal, para a tela.
     *
     * @return Collection<int, array{terminal: string, estado: string, foto: ?string, atualizado: ?string}>
     */
    public function situacao(Pessoa $pessoa): Collection
    {
        $fotos = FotoFacialSincronizacao::query()->where('pessoa_id', $pessoa->id)->get()
            ->keyBy(fn (FotoFacialSincronizacao $f) => $f->equipamento_id.'|'.$f->credencial_id);

        return CredencialSincronizacao::query()
            ->whereIn('credencial_id', CredencialAcesso::query()->where('pessoa_id', $pessoa->id)->select('id'))
            ->with('equipamento')
            ->latest('updated_at')
            ->get()
            ->map(fn (CredencialSincronizacao $s) => [
                'terminal' => $s->equipamento->nome,
                'estado' => $s->estado->value,
                'foto' => $fotos->get($s->equipamento_id.'|'.$s->credencial_id)?->estado->value,
                'atualizado' => $s->updated_at?->format('d/m/Y H:i'),
            ]);
    }

    /**
     * Fuso do servidor e relógio do terminal (fatia 7). Divergência
     * conhecida bloqueia o envio de credencial com hora para acabar.
     *
     * @return array{bloqueio: array{0: string, 1: string}|null, avisos: list<string>}
     */
    public function conferirRelogio(Equipamento $terminal): array
    {
        $fuso = (string) config('acesso.fuso_operacional');
        if (date_default_timezone_get() !== $fuso || config('app.timezone') !== $fuso) {
            return ['bloqueio' => ['fuso_servidor_divergente', "O servidor não está no fuso da portaria ({$fuso}). Corrija a configuração antes de enviar credenciais com hora marcada."], 'avisos' => []];
        }

        $ultimo = EquipamentoEventoRecebido::query()
            ->where('equipamento_id', $terminal->id)
            ->whereNotNull('ocorrido_no_equipamento_em')
            ->where('recebido_em', '>=', now()->subDay())
            ->latest('recebido_em')
            ->first();

        if ($ultimo === null) {
            return ['bloqueio' => null, 'avisos' => ['O relógio deste terminal ainda não foi conferido hoje (nenhum evento recebido nas últimas 24 horas).']];
        }
        if ($ultimo->divergencia_relogio_segundos !== null) {
            $minutos = (int) round(abs($ultimo->divergencia_relogio_segundos) / 60);

            return ['bloqueio' => ['relogio_terminal_divergente', "O relógio do terminal está {$minutos} min diferente do servidor. Acerte a hora do terminal antes de enviar a visita."], 'avisos' => []];
        }

        return ['bloqueio' => null, 'avisos' => []];
    }

    private function autorizacaoPara(Pessoa $pessoa, User $ator): ?AutorizacaoAcesso
    {
        $vigente = $this->autorizacoes->vigentePara($pessoa);
        if ($vigente !== null) {
            return $vigente;
        }

        $vinculo = Vinculo::query()
            ->where('pessoa_id', $pessoa->id)
            ->where('status', 'ativo')
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', now()))
            ->latest('started_at')
            ->first();

        return $vinculo !== null ? $this->autorizacoes->paraVinculo($vinculo, $ator) : null;
    }

    private function pedidoIgualEmCurso(Equipamento $terminal, CredencialAcesso $credencial, CredencialParaSincronizar $dados): ?Operacao
    {
        $sincronizacao = CredencialSincronizacao::query()
            ->where('equipamento_id', $terminal->id)
            ->where('credencial_id', $credencial->id)
            ->first();
        if ($sincronizacao === null || ! in_array($sincronizacao->estado, self::ESTADOS_EM_CURSO, true)) {
            return null;
        }

        $ultima = Operacao::query()->find($sincronizacao->ultima_operacao_id);

        return $ultima !== null
            && $ultima->operacao === OperacaoIntegracao::SincronizarCredencial
            && $ultima->payload == SincronizacaoCredenciais::payloadDe($dados)
            ? $ultima
            : null;
    }

    private function estadoCadastro(Equipamento $terminal, CredencialAcesso $credencial): ?EstadoSincronizacao
    {
        return CredencialSincronizacao::query()
            ->where('equipamento_id', $terminal->id)
            ->where('credencial_id', $credencial->id)
            ->first()?->estado;
    }

    /**
     * Pergunta ao terminal se o cadastro (e a face) ainda estão lá. Sem a
     * capacidade de consulta, ou sem resposta, devolve "não sei" (null) e o
     * fluxo segue como antes.
     *
     * @return array{presente: ?bool, faces: ?int}
     */
    private function conferirNoTerminal(Equipamento $terminal, CredencialAcesso $credencial): array
    {
        if (! $terminal->suporta(Capacidade::ConsultarSincronizacao)) {
            return ['presente' => null, 'faces' => null];
        }

        try {
            $idExterno = ReferenciaExterna::query()
                ->where('equipamento_id', $terminal->id)
                ->where('entidade_id', $credencial->id)
                ->whereNull('substituida_em')
                ->value('id_externo');
            $resultado = $this->adaptadores->para($terminal->adaptador)->consultarSincronizacao(
                $this->contextos->para($terminal, 'conferencia-envio-'.$credencial->id),
                $credencial->id,
                $idExterno,
            );
        } catch (\Throwable $e) {
            report($e);

            return ['presente' => null, 'faces' => null];
        }

        if ($resultado->resultado !== ResultadoEquipamento::Confirmado || ! array_key_exists('presente', $resultado->dados)) {
            return ['presente' => null, 'faces' => null];
        }

        return [
            'presente' => (bool) $resultado->dados['presente'],
            'faces' => isset($resultado->dados['faces']) ? (int) $resultado->dados['faces'] : null,
        ];
    }

    private function fotoConfirmada(Equipamento $terminal, CredencialAcesso $credencial): bool
    {
        return FotoFacialSincronizacao::query()
            ->where('equipamento_id', $terminal->id)
            ->where('credencial_id', $credencial->id)
            ->where('estado', EstadoSincronizacao::Sincronizado->value)
            ->exists();
    }

    /** A foto volta a "não enviada" para que o próximo pedido a mande de novo. */
    private function marcarFotoParaReenvio(Equipamento $terminal, CredencialAcesso $credencial): void
    {
        FotoFacialSincronizacao::query()
            ->where('equipamento_id', $terminal->id)
            ->where('credencial_id', $credencial->id)
            ->update(['estado' => EstadoSincronizacao::NaoEnviado->value, 'sincronizado_em' => null]);
    }

    private function proximaTentativa(Equipamento $terminal, CredencialAcesso $credencial): int
    {
        return Operacao::query()
            ->where('equipamento_id', $terminal->id)
            ->where('agregado_id', $credencial->id)
            ->where('operacao', OperacaoIntegracao::SincronizarCredencial->value)
            ->count() + 1;
    }

    /** @param  list<string>  $avisos */
    private function resultado(Operacao $operacao, Equipamento $terminal, CredencialAcesso $credencial, string $situacao, array $avisos): ResultadoEnvioFacial
    {
        $estado = CredencialSincronizacao::query()
            ->where('equipamento_id', $terminal->id)
            ->where('credencial_id', $credencial->id)
            ->first();
        $valor = $estado?->estado->value ?? EstadoSincronizacao::Aguardando->value;
        $local = "{$terminal->nome} ({$terminal->vinculoVigente->pontoAcesso->nome})";

        $mensagem = match ($valor) {
            'sincronizado' => "O terminal {$local} confirmou o cadastro da pessoa (usuário e validade).",
            'falha' => "O terminal {$local} não aceitou o cadastro: ".($estado->erro_sanitizado ?: 'motivo não informado').' O cadastro no SDV continua salvo.',
            'intervencao_necessaria' => "Sem resposta do terminal {$local} depois das tentativas. O cadastro no SDV continua salvo; verifique o equipamento e envie de novo.",
            'atualizacao_pendente' => "O terminal {$local} não confirmou a gravação. O SDV vai conferir antes de reenviar.",
            default => "Pedido registrado para o terminal {$local}. Acompanhe a situação nesta tela.",
        };
        if ($situacao === 'ja_solicitado') {
            $mensagem = 'Este envio já tinha sido pedido e não foi repetido. '.$mensagem;
        }

        return new ResultadoEnvioFacial($situacao, $situacao, $mensagem, $valor, $operacao->id, $credencial->id, $avisos);
    }

    private function recusar(Pessoa $pessoa, string $terminalId, string $codigo, string $mensagem): ResultadoEnvioFacial
    {
        $this->audit->record(
            action: 'facial_envio_recusado',
            module: 'pessoas',
            entityType: 'pessoas',
            entityId: $pessoa->id,
            result: 'negado',
            reasonCode: $codigo,
            metadata: ['equipamento_id' => $terminalId],
        );

        return ResultadoEnvioFacial::recusado($codigo, $mensagem);
    }
}
