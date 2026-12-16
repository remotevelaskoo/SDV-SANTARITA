<?php

namespace App\Livewire;

use App\Integracoes\Aplicacao\ColetaPassagensTerminais;
use App\Models\CredencialAcesso;
use App\Models\Equipamento;
use App\Models\EquipamentoEventoRecebido;
use App\Models\Pessoa;
use App\Models\ReferenciaExterna;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Histórico de passagens nas faciais: quem passou (ou tentou passar) em cada
 * terminal, lido do próprio terminal pela coleta periódica. Só consulta; o
 * registro vem do equipamento e não é editável.
 */
class PassagensFaciais extends Component
{
    private const LIMITE_INICIAL = 100;

    #[Url(as: 'q', except: '')]
    public string $busca = '';

    #[Url(as: 'dia', except: '')]
    public string $dia = '';

    public string $facial = 'todas';

    public string $resultado = 'todos';

    public string $direcao = 'todas';

    public int $limite = self::LIMITE_INICIAL;

    public function mount(): void
    {
        if ($this->dia === '' || ! $this->diaValido($this->dia)) {
            $this->dia = now()->format('Y-m-d');
        }
    }

    public function updated(string $campo): void
    {
        if ($campo !== 'limite') {
            $this->limite = self::LIMITE_INICIAL;
        }
        if ($campo === 'dia' && ! $this->diaValido($this->dia)) {
            $this->dia = now()->format('Y-m-d');
        }
    }

    public function mostrarMais(): void
    {
        $this->limite += self::LIMITE_INICIAL;
    }

    /** @return array{itens: list<array<string, mixed>>, total: int, liberado: int, negado: int} */
    public function passagens(): array
    {
        $inicio = Carbon::createFromFormat('Y-m-d', $this->dia)->startOfDay();
        $query = EquipamentoEventoRecebido::query()
            ->where('tipo', 'passagem')
            ->whereBetween('ocorrido_no_equipamento_em', [$inicio, $inicio->copy()->endOfDay()]);

        if ($this->facial !== 'todas') {
            $query->where('equipamento_id', $this->facial);
        }
        if (in_array($this->resultado, ['liberado', 'negado'], true)) {
            $query->where('resultado_equipamento', $this->resultado);
        }
        if (in_array($this->direcao, ['entrada', 'saida'], true)) {
            $query->where('direcao', $this->direcao);
        }

        $eventos = $query->orderByDesc('ocorrido_no_equipamento_em')->get();
        $pessoas = $this->pessoas($eventos);
        $faciais = Equipamento::query()->terminais()->with('vinculoVigente.pontoAcesso')->get()->keyBy('id');

        $itens = $eventos->map(function (EquipamentoEventoRecebido $evento) use ($pessoas, $faciais) {
            $referencia = $evento->referencia_credencial_externa;
            $pessoa = $referencia !== null ? ($pessoas[$evento->equipamento_id.'|'.$referencia] ?? null) : null;
            $facial = $faciais[$evento->equipamento_id] ?? null;
            $dados = $evento->dados_sanitizados ?? [];

            return [
                'id' => $evento->id,
                'hora' => $evento->ocorrido_no_equipamento_em?->format('d/m/Y H:i:s') ?? '—',
                'pessoa' => $pessoa?->nomeExibicao() ?? ($referencia === null ? 'Rosto não reconhecido' : 'Fora do cadastro do SDV'),
                'identificada' => $pessoa !== null,
                'pessoa_id' => $pessoa?->id,
                'facial' => $facial?->nome ?? 'Facial removida',
                'ponto' => $facial?->vinculoVigente?->pontoAcesso?->nome,
                'direcao' => $evento->direcao,
                'resultado' => $evento->resultado_equipamento ?? 'outro',
                'modo' => $this->modo($dados['modo_verificacao'] ?? null),
            ];
        })->values();

        if (($busca = mb_strtolower(trim($this->busca))) !== '') {
            $itens = $itens->filter(fn (array $item) => str_contains(mb_strtolower($item['pessoa'].' '.$item['facial'].' '.$item['ponto']), $busca))->values();
        }

        return [
            'itens' => $itens->take($this->limite)->all(),
            'total' => $itens->count(),
            'liberado' => $itens->where('resultado', 'liberado')->count(),
            'negado' => $itens->where('resultado', 'negado')->count(),
        ];
    }

    /**
     * Pessoa de cada passagem pelo employeeNo gravado no terminal: primeiro a
     * referência externa registrada na sincronização; sem ela, o employeeNo
     * é o UUID da credencial sem hífens.
     *
     * @param  Collection<int, EquipamentoEventoRecebido>  $eventos
     * @return array<string, Pessoa>
     */
    private function pessoas(Collection $eventos): array
    {
        $pares = $eventos->filter(fn ($e) => $e->referencia_credencial_externa !== null)
            ->map(fn ($e) => [$e->equipamento_id, $e->referencia_credencial_externa])
            ->unique(fn ($p) => $p[0].'|'.$p[1]);
        if ($pares->isEmpty()) {
            return [];
        }

        $referencias = ReferenciaExterna::query()
            ->where('entidade_tipo', 'credencial')
            ->whereIn('id_externo', $pares->pluck(1)->unique()->all())
            ->get()
            ->groupBy(fn ($r) => $r->equipamento_id.'|'.$r->id_externo);

        $credencialDe = [];
        foreach ($pares as [$equipamentoId, $externo]) {
            $credencialDe[$equipamentoId.'|'.$externo] = $referencias->get($equipamentoId.'|'.$externo)?->first()?->entidade_id
                ?? $this->uuidDoEmployeeNo($externo);
        }

        $credenciais = CredencialAcesso::query()->whereIn('id', array_filter(array_unique(array_values($credencialDe))))->pluck('pessoa_id', 'id');
        $pessoas = Pessoa::query()->whereIn('id', $credenciais->unique()->values()->all())->get()->keyBy('id');

        $resultado = [];
        foreach ($credencialDe as $chave => $credencialId) {
            $pessoaId = $credencialId !== null ? ($credenciais[$credencialId] ?? null) : null;
            if ($pessoaId !== null && isset($pessoas[$pessoaId])) {
                $resultado[$chave] = $pessoas[$pessoaId];
            }
        }

        return $resultado;
    }

    private function uuidDoEmployeeNo(string $externo): ?string
    {
        $hex = strtolower($externo);
        if (! preg_match('/^[0-9a-f]{32}$/', $hex)) {
            return null;
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function modo(?string $modo): string
    {
        return match (strtolower((string) $modo)) {
            '' => '—',
            'face', 'faceorcard', 'cardorface', 'faceorfporcardorpw' => 'Rosto',
            'card' => 'Cartão',
            'fingerprint', 'fp' => 'Digital',
            default => $modo,
        };
    }

    private function diaValido(string $dia): bool
    {
        $data = \DateTimeImmutable::createFromFormat('!Y-m-d', $dia);

        return $data !== false && $data->format('Y-m-d') === $dia;
    }

    public function render(): View
    {
        $faciais = Equipamento::query()->terminais()->with('vinculoVigente.pontoAcesso')->orderBy('nome')->get();
        $ultimaColeta = app(ColetaPassagensTerminais::class)->ultimaLeitura($this->facial !== 'todas' ? $this->facial : null);

        return view('livewire.passagens-faciais', [
            'passagens' => $this->passagens(),
            'faciais' => $faciais,
            'ultimaColeta' => $ultimaColeta?->format('d/m/Y H:i'),
        ])->layout('components.layouts.app', [
            'title' => 'Passagens nas faciais',
            'heading' => 'Passagens nas faciais',
            'headingDescription' => 'Quem passou em cada facial, lido do próprio aparelho — registros não podem ser editados',
        ]);
    }
}
