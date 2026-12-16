<?php

namespace App\Livewire\Concerns;

use App\Integracoes\Aplicacao\CapturaImagemEquipamento;
use App\Integracoes\Aplicacao\TurnosOperacionais;
use App\Integracoes\Dominio\Enums\StatusEquipamento;
use App\Integracoes\Dominio\Excecoes\RegraIntegracaoViolada;
use App\Models\Equipamento;
use App\Models\Posto;
use App\Models\User;
use App\Services\ValidadorFotoPessoa;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Pedido do PO (04/12/2026): cada posto pode ter um terminal facial de
 * captura. "Capturar pela facial" pede a foto à câmera desse terminal e a
 * coloca no mesmo lugar da foto da webcam (fotoPessoa no cadastro rápido,
 * fotoIdentificacao na pessoa já cadastrada), com a mesma conferência de
 * qualidade. A foto só é gravada no Concluir, como a da webcam.
 */
trait FotoPelaFacialDoPosto
{
    private const ALVOS_FOTO_FACIAL = ['fotoPessoa', 'fotoIdentificacao'];

    /**
     * Facial escolhida pelo operador do posto principal (PO 04/12/2026: a
     * Guarita Principal escolhe qualquer facial; a do posto vem como padrão).
     */
    public ?string $facialCapturaId = null;

    /**
     * Faciais que o operador pode escolher para a foto: todas as ativas no posto
     * principal; nos demais, só a do posto (sem escolha).
     *
     * @return list<array{id: string, nome: string}>
     */
    public function faciaisParaCaptura(): array
    {
        $posto = $this->postoDoOperador();
        if ($posto?->principal() !== true) {
            return [];
        }
        $faciais = Equipamento::query()->terminais()->where('status', StatusEquipamento::Ativo->value)->orderBy('nome')->get()
            ->map(fn (Equipamento $e) => ['id' => $e->id, 'nome' => $e->nome])->values()->all();

        // A facial do posto vem marcada até o operador escolher outra.
        $this->facialCapturaId ??= $this->equipamentoDoPosto()?->id ?? ($faciais[0]['id'] ?? null);

        return $faciais;
    }

    /** @return array{id: string, nome: string}|null facial ativa do posto do operador */
    public function facialDoPosto(): ?array
    {
        $equipamento = $this->equipamentoDoPosto();

        return $equipamento === null ? null : ['id' => $equipamento->id, 'nome' => $equipamento->nome];
    }

    public function capturarPelaFacial(string $alvo, CapturaImagemEquipamento $capturas, ValidadorFotoPessoa $validador): void
    {
        if (! in_array($alvo, self::ALVOS_FOTO_FACIAL, true)) {
            abort(422);
        }

        $usuario = Auth::user();
        $equipamento = $this->equipamentoDoPosto();
        if (! $usuario instanceof User || $equipamento === null) {
            $this->addError($alvo, 'Este posto não tem facial de captura. Use a webcam.');

            return;
        }

        $this->resetErrorBag($alvo);

        try {
            $imagem = $capturas->fotoParaCadastro($equipamento, $usuario);
        } catch (RegraIntegracaoViolada $e) {
            $this->addError($alvo, $e->getMessage());

            return;
        }

        $alvo === 'fotoPessoa' ? $this->descartarFotoPessoa() : $this->refazerFotoIdentificacao();
        $this->{$alvo} = $this->arquivoTemporario((string) $imagem->conteudo(), $imagem->tipoMime === 'image/png' ? 'png' : 'jpg');

        // Mesma conferência da foto tirada pela webcam: foto ruim é descartada para refazer.
        $alvo === 'fotoPessoa' ? $this->updatedFotoPessoa($validador) : $this->updatedFotoIdentificacao($validador);
    }

    private function equipamentoDoPosto(): ?Equipamento
    {
        $posto = $this->postoDoOperador();
        if ($posto === null) {
            return null;
        }

        // Posto principal: vale a facial escolhida na tela, se for um terminal ativo.
        if ($posto->principal() && $this->facialCapturaId !== null && $this->facialCapturaId !== '') {
            $escolhida = Equipamento::query()->terminais()->where('status', StatusEquipamento::Ativo->value)->find($this->facialCapturaId);
            if ($escolhida !== null) {
                return $escolhida;
            }
        }

        $equipamento = $posto->facialCaptura;

        return $equipamento?->status === StatusEquipamento::Ativo ? $equipamento : null;
    }

    private function postoDoOperador(): ?Posto
    {
        $usuario = Auth::user();
        if (! $usuario instanceof User) {
            return null;
        }

        return rescue(fn () => app(TurnosOperacionais::class)->turnoAtivo($usuario), null, false)?->posto;
    }

    /** Grava a imagem como upload temporário do Livewire, igual a uma foto enviada pela webcam. */
    private function arquivoTemporario(string $conteudo, string $extensao): TemporaryUploadedFile
    {
        $nome = Str::random(30).'-meta'.str_replace('/', '_', base64_encode('facial.'.$extensao)).'-.'.$extensao;
        FileUploadConfiguration::storage()->put(FileUploadConfiguration::path($nome), $conteudo);

        return TemporaryUploadedFile::createFromLivewire($nome);
    }
}
