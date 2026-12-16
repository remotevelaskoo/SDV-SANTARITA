<?php

namespace Tests\Feature;

use App\Integracoes\Adaptadores\Simulador\CenarioSimulador;
use App\Integracoes\Dominio\Enums\EstadoSincronizacao;
use App\Integracoes\Dominio\Enums\OperacaoIntegracao;
use App\Livewire\PessoaConsulta;
use App\Models\AuditoriaEvento;
use App\Models\CaixaTurno;
use App\Models\CredencialSincronizacao;
use App\Models\Equipamento;
use App\Models\Imovel;
use App\Models\OperacaoIntegracao as Operacao;
use App\Models\Pessoa;
use App\Models\User;
use App\Models\Vinculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Integracoes\Concerns\MontaCenarioIntegracao;
use Tests\TestCase;

/**
 * Botão "Sincronizar com as faciais" na ficha da pessoa (PO, 16/12/2026).
 * Reenvia a todas as faciais ativas o que o SDV já autoriza. Só simulador.
 */
class SincronizarFaciaisPessoaTest extends TestCase
{
    use MontaCenarioIntegracao, RefreshDatabase;

    private Equipamento $entrada;

    private User $operador;

    private Pessoa $morador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararIntegracao();
        $this->entrada = $this->terminalAtivo(['nome' => 'Facial entrada']);
        $this->usarFilaReal();
        $this->operador = $this->usuarioCom('pessoas.gerenciar', 'facial.enviar');

        $this->morador = Pessoa::factory()->create(['nome' => 'Maria Moradora', 'status' => 'ativo']);
        Vinculo::query()->create([
            'pessoa_id' => $this->morador->id,
            'imovel_id' => Imovel::factory()->create(['codigo' => 'SRA-A-102'])->id,
            'tipo' => 'morador',
            'status' => 'ativo',
            'started_at' => now()->subMonth(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->encerrarIntegracao();
        parent::tearDown();
    }

    public function test_ficha_mostra_cada_facial_e_sincroniza_a_facial_nova_sem_caixa(): void
    {
        // Primeira liberação, com caixa aberto, só para a facial de entrada.
        $this->abrirCaixa($this->operador);
        $this->ficha()->call('sincronizarFaciais')->assertSet('resultadoSincronizacao.variant', 'success');
        $this->assertSame(1, CredencialSincronizacao::query()->count());
        CaixaTurno::query()->update(['status' => 'fechado', 'closed_at' => now()]);

        // Facial instalada depois: aparece como "Não enviado" na ficha.
        $nova = $this->terminalAtivo(['nome' => 'Facial pedestre']);
        $this->ficha()
            ->assertSee('Facial entrada')
            ->assertSee('Facial pedestre')
            ->assertSee('Confirmado')
            ->assertSee('Não enviado')
            ->call('sincronizarFaciais')
            ->assertSet('resultadoSincronizacao.variant', 'success')
            ->assertSet('resultadoSincronizacao.title', 'Cadastro confirmado nos 2 terminais faciais')
            ->assertDontSee('Não enviado');

        $this->assertSame(EstadoSincronizacao::Sincronizado, CredencialSincronizacao::query()->where('equipamento_id', $nova->id)->sole()->estado);
        // A facial que já tinha o cadastro não recebe um segundo comando igual.
        $this->assertSame(1, Operacao::query()->where('equipamento_id', $this->entrada->id)->where('operacao', OperacaoIntegracao::SincronizarCredencial->value)->count());
        $this->assertSame(0, Operacao::query()->where('operacao', OperacaoIntegracao::AberturaRemota->value)->count());
        $this->assertSame(1, AuditoriaEvento::query()->where('action', 'facial_sincronizacao_solicitada')->count());
    }

    public function test_facial_que_falhou_recebe_novo_pedido(): void
    {
        $this->abrirCaixa($this->operador);
        $this->simulador()->definirCenario($this->entrada->id, CenarioSimulador::Recusa, OperacaoIntegracao::SincronizarCredencial);
        $this->ficha()->call('sincronizarFaciais')->assertSet('resultadoSincronizacao.variant', 'danger');
        $this->assertSame(EstadoSincronizacao::Falha, CredencialSincronizacao::query()->sole()->estado);

        $this->simulador()->definirCenario($this->entrada->id, CenarioSimulador::Sucesso, OperacaoIntegracao::SincronizarCredencial);
        $this->ficha()
            ->assertSee('Não recebeu')
            ->call('sincronizarFaciais')
            ->assertSet('resultadoSincronizacao.variant', 'success');

        $this->assertSame(EstadoSincronizacao::Sincronizado, CredencialSincronizacao::query()->sole()->estado);
        $this->assertSame(2, Operacao::query()->where('operacao', OperacaoIntegracao::SincronizarCredencial->value)->count());
    }

    public function test_primeira_liberacao_continua_exigindo_caixa_aberto(): void
    {
        $this->ficha()
            ->call('sincronizarFaciais')
            ->assertSet('resultadoSincronizacao.variant', 'danger')
            ->assertSee('Abra o caixa do seu posto');

        $this->assertSame(0, CredencialSincronizacao::query()->count());
    }

    public function test_pessoa_bloqueada_ou_sem_autorizacao_nao_e_sincronizada(): void
    {
        $this->abrirCaixa($this->operador);
        $semVinculo = Pessoa::factory()->create(['nome' => 'Sem Vínculo', 'status' => 'ativo']);

        Livewire::actingAs($this->operador)->test(PessoaConsulta::class)
            ->call('abrir', $semVinculo->id)
            ->call('sincronizarFaciais')
            ->assertSet('resultadoSincronizacao.variant', 'danger')
            ->assertSee('não tem autorização vigente');

        $this->morador->forceFill(['status' => 'bloqueado'])->save();
        $this->ficha()->assertDontSee('Sincronizar com as faciais');
        $this->assertSame(0, CredencialSincronizacao::query()->count());
    }

    public function test_sem_permissao_de_envio_nao_ve_nem_sincroniza(): void
    {
        $semEnvio = $this->usuarioCom('pessoas.gerenciar');

        Livewire::actingAs($semEnvio)->test(PessoaConsulta::class)
            ->call('abrir', $this->morador->id)
            ->assertDontSee('Sincronizar com as faciais')
            ->call('sincronizarFaciais')
            ->assertForbidden();
    }

    private function ficha(): Testable
    {
        return Livewire::actingAs($this->operador)->test(PessoaConsulta::class)->call('abrir', $this->morador->id);
    }
}
