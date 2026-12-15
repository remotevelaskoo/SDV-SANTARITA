<?php

namespace App\Acesso\Aplicacao;

use App\Integracoes\Dominio\Excecoes\RegraIntegracaoViolada;
use App\Models\Arquivo;
use App\Models\AutorizacaoAcesso;
use App\Models\Pessoa;
use App\Models\User;
use App\Models\VeiculoVinculo;
use App\Models\Vinculo;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Bloqueio e exclusão de pessoas (pedido do PO de 04/12/2026).
 *
 * - Bloquear: encerra todas as autorizações em vigor (o que já revoga a
 *   pessoa em todas as faciais) e impede novas liberações até alguém
 *   desbloquear. Nada é apagado.
 * - Desbloquear: a pessoa volta a poder ser liberada; nada volta sozinho
 *   para as faciais, a próxima liberação faz o envio.
 * - Excluir: para cadastro feito errado. Revoga nas faciais, encerra
 *   vínculos, apaga dados pessoais, documentos, contatos e arquivos (foto e
 *   imagens de documento). A linha da pessoa fica, como "Cadastro excluído",
 *   porque o histórico de entradas e a auditoria apontam para ela.
 *
 * Só quem tem `autorizacoes.gerenciar` (Gestor e Administrador).
 */
class SituacaoPessoa
{
    public const PERMISSAO = 'autorizacoes.gerenciar';

    public const STATUS_BLOQUEADO = 'bloqueado';

    public const STATUS_EXCLUIDO = 'excluido';

    public const NOME_EXCLUIDO = 'Cadastro excluído';

    public function __construct(private AutorizacoesAcesso $autorizacoes, private AuditService $audit) {}

    public static function podeAlterar(?User $usuario): bool
    {
        return $usuario instanceof User && $usuario->hasPermission(self::PERMISSAO);
    }

    public function bloquear(Pessoa $pessoa, string $motivo, User $ator): Pessoa
    {
        $motivo = $this->exigir($pessoa, $motivo, $ator);
        if ($pessoa->status === self::STATUS_BLOQUEADO) {
            return $pessoa;
        }

        $anterior = (string) $pessoa->status;
        $pessoa->forceFill([
            'status' => self::STATUS_BLOQUEADO,
            'bloqueio_motivo' => $motivo,
            'bloqueada_em' => now(),
            'bloqueada_por' => $ator->id,
            'versao' => $pessoa->versao + 1,
            'updated_by' => $ator->id,
        ])->save();

        $encerradas = $this->encerrarAutorizacoes($pessoa, 'Pessoa bloqueada: '.$motivo, $ator);
        $this->auditar('pessoa_bloqueada', $pessoa, $motivo, ['status_anterior' => $anterior, 'autorizacoes_encerradas' => $encerradas]);

        return $pessoa->refresh();
    }

    public function desbloquear(Pessoa $pessoa, string $motivo, User $ator): Pessoa
    {
        $motivo = $this->exigir($pessoa, $motivo, $ator);
        if ($pessoa->status !== self::STATUS_BLOQUEADO) {
            throw new RegraIntegracaoViolada('pessoa_nao_bloqueada', 'Esta pessoa não está bloqueada.');
        }

        $pessoa->forceFill([
            'status' => 'ativo',
            'bloqueio_motivo' => null,
            'bloqueada_em' => null,
            'bloqueada_por' => null,
            'versao' => $pessoa->versao + 1,
            'updated_by' => $ator->id,
        ])->save();
        $this->auditar('pessoa_desbloqueada', $pessoa, $motivo);

        return $pessoa->refresh();
    }

    public function excluir(Pessoa $pessoa, string $motivo, User $ator): Pessoa
    {
        $motivo = $this->exigir($pessoa, $motivo, $ator);

        // Primeiro sai das faciais (as revogações seguem pela fila, por credencial).
        $encerradas = $this->encerrarAutorizacoes($pessoa, 'Cadastro excluído: '.$motivo, $ator);

        $objetos = DB::transaction(function () use ($pessoa, $motivo, $ator): array {
            $pessoa = Pessoa::query()->lockForUpdate()->findOrFail($pessoa->id);

            Vinculo::query()->where('pessoa_id', $pessoa->id)->whereNull('ended_at')
                ->update(['status' => 'encerrado', 'ended_at' => now(), 'updated_at' => now()]);
            Vinculo::query()->where('pessoa_id', $pessoa->id)->where('status', 'ativo')
                ->update(['status' => 'encerrado', 'updated_at' => now()]);
            VeiculoVinculo::query()->where('pessoa_id', $pessoa->id)->whereNull('ended_at')
                ->update(['status' => 'encerrado', 'ended_at' => now(), 'updated_at' => now()]);

            $pessoa->documentos()->delete();
            $pessoa->contatos()->delete();
            $pessoa->enderecos()->delete();

            $arquivos = Arquivo::query()->whereIn('id', $pessoa->arquivos()->select('arquivo_id'))->get();
            $pessoa->arquivos()->update(['is_current' => false, 'replaced_at' => now()]);
            Arquivo::query()->whereIn('id', $arquivos->pluck('id'))->update(['status' => 'excluido', 'updated_at' => now()]);

            $pessoa->forceFill([
                'nome' => self::NOME_EXCLUIDO,
                'nome_social' => null,
                'data_nascimento' => null,
                'status' => self::STATUS_EXCLUIDO,
                'exclusao_motivo' => $motivo,
                'excluida_em' => now(),
                'excluida_por' => $ator->id,
                'versao' => $pessoa->versao + 1,
                'updated_by' => $ator->id,
            ])->save();

            return $arquivos->map(fn (Arquivo $a) => [$a->disk, $a->object_key])->all();
        });

        // Arquivos físicos só depois de gravar: falha ao apagar não desfaz a exclusão.
        foreach ($objetos as [$disco, $chave]) {
            try {
                Storage::disk($disco)->delete($chave);
            } catch (Throwable $e) {
                Log::warning('pessoa.exclusao_arquivo_nao_apagado', ['pessoa_id' => $pessoa->id, 'erro' => $e->getMessage()]);
            }
        }

        $this->auditar('pessoa_excluida', $pessoa, $motivo, ['autorizacoes_encerradas' => $encerradas, 'arquivos_apagados' => count($objetos)]);

        return $pessoa->refresh();
    }

    private function exigir(Pessoa $pessoa, string $motivo, User $ator): string
    {
        if (! self::podeAlterar($ator)) {
            throw new RegraIntegracaoViolada('sem_permissao', 'Só Gestor ou Administrador bloqueia ou exclui cadastros.');
        }
        if ($pessoa->status === self::STATUS_EXCLUIDO) {
            throw new RegraIntegracaoViolada('pessoa_excluida', 'Este cadastro já foi excluído.');
        }
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw new RegraIntegracaoViolada('motivo_obrigatorio', 'Informe o motivo (mínimo 5 caracteres).');
        }

        return mb_substr($motivo, 0, 200);
    }

    private function encerrarAutorizacoes(Pessoa $pessoa, string $motivo, User $ator): int
    {
        $ativas = AutorizacaoAcesso::query()->where('pessoa_id', $pessoa->id)->where('status', 'ativa')->get();
        foreach ($ativas as $autorizacao) {
            $this->autorizacoes->encerrar($autorizacao, mb_substr($motivo, 0, 200), $ator);
        }

        return $ativas->count();
    }

    /** @param  array<string, mixed>  $metadata */
    private function auditar(string $acao, Pessoa $pessoa, string $motivo, array $metadata = []): void
    {
        $this->audit->record(
            action: $acao,
            module: 'pessoas',
            entityType: 'pessoas',
            entityId: $pessoa->id,
            justification: $motivo,
            metadata: $metadata,
        );
    }
}
