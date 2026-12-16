<?php

namespace Tests\Feature\Integracoes;

use App\Integracoes\Adaptadores\Simulador\CenarioSimulador;
use App\Integracoes\Aplicacao\ColetaPassagensTerminais;
use App\Integracoes\Dominio\Enums\EstadoOutbox;
use App\Integracoes\Dominio\Enums\OperacaoIntegracao;
use App\Integracoes\Dominio\Enums\StatusEquipamento;
use App\Livewire\PassagensFaciais;
use App\Models\AuditoriaEvento;
use App\Models\AutorizacaoAcesso;
use App\Models\CredencialAcesso;
use App\Models\Equipamento;
use App\Models\EquipamentoEventoRecebido;
use App\Models\OperacaoIntegracao as Operacao;
use App\Models\Pessoa;
use App\Services\Gestao\MetricasDia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Integracoes\Concerns\MontaCenarioIntegracao;
use Tests\TestCase;

/**
 * Histórico de passagens nas faciais: coleta periódica pela outbox e tela de
 * consulta com a pessoa identificada pelo employeeNo gravado no terminal.
 */
class PassagensFaciaisTest extends TestCase
{
    use MontaCenarioIntegracao, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararIntegracao();
    }

    protected function tearDown(): void
    {
        $this->encerrarIntegracao();
        parent::tearDown();
    }

    private function coletar(Equipamento $terminal): ?Operacao
    {
        app(ColetaPassagensTerminais::class)->agendar($terminal->refresh());
        $operacao = Operacao::query()->where('equipamento_id', $terminal->id)
            ->where('operacao', OperacaoIntegracao::ColetarEventos->value)->latest('created_at')->first();

        return $operacao ? $this->processar($operacao) : null;
    }

    private function credencialDe(Pessoa $pessoa): CredencialAcesso
    {
        $autorizacao = AutorizacaoAcesso::query()->create([
            'pessoa_id' => $pessoa->id, 'tipo' => 'prestador', 'inicio' => now()->subDay(), 'status' => 'ativa',
        ]);

        return CredencialAcesso::query()->create([
            'pessoa_id' => $pessoa->id, 'autorizacao_id' => $autorizacao->id, 'tipo' => CredencialAcesso::TIPO_CADASTRO,
            'vigencia_inicio' => now()->subDay(), 'status' => 'ativa',
        ]);
    }

    public function test_coleta_grava_passagens_sem_duplicar_e_a_tela_mostra_quem_passou(): void
    {
        $terminal = $this->terminalAtivo(['nome' => 'Facial Morador', 'direcao' => 'entrada']);
        $pessoa = Pessoa::factory()->create(['nome' => 'Marta Moradora']);
        $employeeNo = str_replace('-', '', $this->credencialDe($pessoa)->id);

        $this->simulador()->registrarEventoNoTerminal($terminal->id, ['serial' => '1', 'tipo' => 'passagem', 'instante' => now()->subMinutes(3)->format(DATE_ATOM), 'resultado' => 'liberado', 'credencial' => $employeeNo]);
        $this->simulador()->registrarEventoNoTerminal($terminal->id, ['serial' => '2', 'tipo' => 'passagem', 'instante' => now()->subMinutes(2)->format(DATE_ATOM), 'resultado' => 'negado']);

        $primeira = $this->coletar($terminal);
        $this->assertSame(EstadoOutbox::Processado, $primeira->estado);
        $this->assertSame(ColetaPassagensTerminais::ORIGEM, $primeira->origem);
        $this->assertSame(2, $primeira->resultado_dados['novos']);
        $this->assertFalse(AuditoriaEvento::query()->where('action', 'integracao_coletar_eventos')->exists(), 'Leitura periódica não enche a auditoria.');

        // Mesmo evento lido de novo (o terminal repete o segundo do cursor) não duplica.
        $this->travel(3)->minutes();
        $this->simulador()->registrarEventoNoTerminal($terminal->id, ['serial' => '1', 'tipo' => 'passagem', 'instante' => now()->subMinutes(6)->format(DATE_ATOM), 'resultado' => 'liberado', 'credencial' => $employeeNo]);
        $segunda = $this->coletar($terminal);
        $this->assertSame('2', $segunda->payload['cursor'], 'A coleta seguinte parte do cursor da anterior.');
        $this->assertSame(2, EquipamentoEventoRecebido::query()->count());
        $this->assertSame('entrada', EquipamentoEventoRecebido::query()->first()->direcao, 'Sem direção no evento, vale a do terminal.');

        $porteiro = $this->usuarioCom('validacao.registrar');
        Livewire::actingAs($porteiro)->test(PassagensFaciais::class)
            ->assertSee('Marta Moradora')
            ->assertSee('Rosto não reconhecido')
            ->assertSee('Facial Morador')
            ->set('resultado', 'negado')
            ->assertDontSee('Marta Moradora')
            ->set('resultado', 'todos')
            ->set('dia', now()->subDays(2)->format('Y-m-d'))
            ->assertSee('Nenhuma passagem encontrada');
    }

    public function test_falha_na_coleta_nao_vai_para_intervencao_nem_repete(): void
    {
        $terminal = $this->terminalAtivo();
        $this->simulador()->definirCenario($terminal->id, CenarioSimulador::Indisponivel, OperacaoIntegracao::ColetarEventos);

        $operacao = $this->coletar($terminal);

        $this->assertSame(EstadoOutbox::Processado, $operacao->estado, 'A próxima coleta periódica é a retentativa.');
        $this->assertSame(1, $this->simulador()->chamadas($terminal->id, OperacaoIntegracao::ColetarEventos));
    }

    public function test_terminal_inativo_nao_e_lido_e_coleta_na_fila_nao_se_repete(): void
    {
        $terminal = $this->terminalAtivo();
        $coleta = app(ColetaPassagensTerminais::class);

        $this->assertSame(['coletas' => 1, 'consultas' => 0], $coleta->agendar($terminal));
        $this->assertSame(['coletas' => 0, 'consultas' => 0], $coleta->agendar($terminal->refresh()), 'Uma coleta por vez por terminal.');

        // Rodar de novo na mesma janela, depois de uma coleta que avançou o cursor, não é conflito.
        $this->simulador()->registrarEventoNoTerminal($terminal->id, ['serial' => '7', 'tipo' => 'passagem', 'instante' => now()->format(DATE_ATOM)]);
        $this->processar(Operacao::query()->where('operacao', 'coletar_eventos')->sole());
        $this->assertSame(['coletas' => 1, 'consultas' => 0], $coleta->agendar($terminal->refresh()));
        $this->assertNotNull($coleta->ultimaLeitura($terminal->id), 'Última leitura é a da consulta, mesmo sem passagem nova.');

        $this->cadastro()->alterarStatus($terminal->refresh(), StatusEquipamento::Manutencao, 'teste');
        $this->assertSame(['coletas' => 0, 'consultas' => 0], $coleta->agendar($terminal->refresh()));
    }

    public function test_tela_exige_permissao(): void
    {
        $this->actingAs($this->usuarioCom('integracoes.gerenciar'))->get(route('passagens-faciais'))->assertRedirect(route('home'));
        $this->actingAs($this->usuarioCom('validacao.registrar'))->get(route('passagens-faciais'))->assertOk();
    }

    public function test_painel_de_gestao_recebe_entradas_e_saidas_de_cada_facial_sem_nomes(): void
    {
        $entrada = $this->terminalAtivo(['nome' => 'Facial Morador', 'direcao' => 'entrada']);
        $saida = $this->terminalAtivo(['nome' => 'Facial Saída', 'direcao' => 'saida']);
        $pessoa = Pessoa::factory()->create(['nome' => 'Marta Moradora']);
        $employeeNo = str_replace('-', '', $this->credencialDe($pessoa)->id);

        $this->simulador()->registrarEventoNoTerminal($entrada->id, ['serial' => '1', 'tipo' => 'passagem', 'instante' => now()->subMinutes(5)->format(DATE_ATOM), 'resultado' => 'liberado', 'credencial' => $employeeNo]);
        $this->simulador()->registrarEventoNoTerminal($entrada->id, ['serial' => '2', 'tipo' => 'passagem', 'instante' => now()->subMinutes(4)->format(DATE_ATOM), 'resultado' => 'negado']);
        $this->simulador()->registrarEventoNoTerminal($saida->id, ['serial' => '1', 'tipo' => 'passagem', 'instante' => now()->subMinutes(3)->format(DATE_ATOM), 'resultado' => 'liberado', 'credencial' => $employeeNo]);
        $this->coletar($entrada);
        $this->coletar($saida);

        $faciais = app(MetricasDia::class)->calcular(now())['faciais'];

        $this->assertSame(1, $faciais['entradas']);
        $this->assertSame(1, $faciais['saidas']);
        $this->assertSame(1, $faciais['negadas']);
        $this->assertSame(['Facial Morador', 'Facial Saída'], array_column($faciais['por_facial'], 'facial'));
        $this->assertSame([1, 0, 1], [$faciais['por_facial'][0]['entradas'], $faciais['por_facial'][0]['saidas'], $faciais['por_facial'][0]['negadas']]);
        $this->assertStringNotContainsString('Marta', json_encode($faciais), 'Contagens das faciais não levam nome.');
    }
}
