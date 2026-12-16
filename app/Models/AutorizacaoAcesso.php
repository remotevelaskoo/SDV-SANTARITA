<?php

namespace App\Models;

use App\Models\Concerns\BelongsToImplantacao;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Decisão do SDV que permite o acesso de uma pessoa num período (AJ-006).
 * Nunca é apagada: encerrar, expirar ou cancelar só muda a situação.
 */
#[Fillable([
    'implantacao_id', 'pessoa_id', 'vinculo_id', 'imovel_id', 'tipo', 'inicio', 'fim', 'status',
    'responsavel', 'created_by', 'encerrada_em', 'motivo_encerramento', 'encerrada_por', 'versao',
])]
class AutorizacaoAcesso extends Model
{
    use BelongsToImplantacao, HasUuids;

    public const TIPO_VINCULO = 'vinculo';

    public const TIPO_TURISTA = 'turista_24h';

    /**
     * Autorizações com prazo definido pelo porteiro (pedido do PO de
     * 13/11/2026) para quem já tem cadastro e não tem vínculo. O tipo
     * guardado é o próprio tipo de acesso escolhido no atendimento.
     */
    public const TIPOS_COM_PRAZO = ['visitante', 'prestador', 'outro'];

    /** Prazo máximo que o porteiro pode dar a uma autorização com prazo. */
    public const PRAZO_MAXIMO_DIAS = 30;

    /**
     * Tipos sem vínculo que não têm data de fim (pedido do PO de 02/12/2026):
     * o prestador vale até alguém encerrar a autorização na consulta de pessoas.
     */
    public const TIPOS_SEM_PRAZO = ['prestador'];

    public static function semPrazo(string $tipo): bool
    {
        return in_array($tipo, self::TIPOS_SEM_PRAZO, true);
    }

    protected $table = 'autorizacoes_acesso';

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Autorização de acesso não é apagada; encerre ou cancele.'));
    }

    protected function casts(): array
    {
        return [
            'inicio' => 'datetime',
            'fim' => 'datetime',
            'encerrada_em' => 'datetime',
            'versao' => 'integer',
        ];
    }

    public function vigente(): bool
    {
        return $this->status === 'ativa' && ($this->fim === null || $this->fim->isFuture());
    }

    /** @return BelongsTo<Pessoa, $this> */
    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class);
    }

    /** @return BelongsTo<Imovel, $this> */
    public function imovel(): BelongsTo
    {
        return $this->belongsTo(Imovel::class);
    }

    /** @return HasMany<CredencialAcesso, $this> */
    public function credenciais(): HasMany
    {
        return $this->hasMany(CredencialAcesso::class, 'autorizacao_id');
    }
}
