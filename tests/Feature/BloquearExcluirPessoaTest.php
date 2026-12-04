<?php

namespace Tests\Feature;

use App\Acesso\Aplicacao\EnvioFacial;
use App\Acesso\Aplicacao\SituacaoPessoa;
use App\Livewire\AccessValidation;
use App\Livewire\PessoaConsulta;
use App\Models\Arquivo;
use App\Models\AuditoriaEvento;
use App\Models\AutorizacaoAcesso;
use App\Models\HistoricoAcesso;
use App\Models\OperacaoIntegracao;
use App\Models\Pessoa;
use App\Models\PessoaDocumento;
use App\Models\User;
use App\Services\PrivateFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Integracoes\Concerns\MontaCenarioIntegracao;
use Tests\Support\ImagensPessoaSinteticas;
use Tests\TestCase;

/**
 * Pedido do PO (04/12/2026): bloquear pessoa (sai das faciais e não é
 * liberada até desbloquear) e excluir cadastro feito errado.
 */
class BloquearExcluirPessoaTest extends TestCase
{
    use MontaCenarioIntegracao, RefreshDatabase;

    private User $gestor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararIntegracao();
        Storage::fake(PrivateFileService::DISK);
        $this->gestor = $this->abrirCaixa($this->usuarioCom('pessoas.gerenciar', 'autorizacoes.gerenciar', 'validacao.registrar', 'facial.enviar', 'arquivos.sensiveis.visualizar'));
    }

    protected function tearDown(): void
    {
        $this->encerrarIntegracao();
        parent::tearDown();
    }

    /** Pessoa com autorização de prestador já sincronizada numa facial. */
    private function pessoaNaFacial(): array
    {
        $terminal = $this->terminalAtivo(['nome' => 'Facial entrada']);
        $pessoa = Pessoa::factory()->create(['nome' => 'Paulo Prestador']);
        PessoaDocumento::factory()->for($pessoa, 'pessoa')->create(['valor_normalizado' => '52998224725', 'valor_apresentacao' => '529.982.247-25']);
        app(PrivateFileService::class)->storePessoaFoto($pessoa, UploadedFile::fake()->createWithContent('rosto.jpg', ImagensPessoaSinteticas::boa()));
        $autorizacao = AutorizacaoAcesso::query()->create([
            'pessoa_id' => $pessoa->id, 'tipo' => 'prestador', 'inicio' => now()->subDay(), 'fim' => null, 'status' => 'ativa',
        ]);
        $envio = app(EnvioFacial::class)->enviar($pessoa, $terminal->id, $this->gestor, $autorizacao);
        $this->assertTrue($envio->aceito(), 'Cenário: pessoa enviada à facial.');

        return [$pessoa, $autorizacao, $terminal];
    }

    private function revogacoesPedidas(): int
    {
        return OperacaoIntegracao::query()->where('operacao', 'revogar_credencial')->count();
    }

    public function test_bloquear_tira_das_faciais_e_impede_nova_liberacao_ate_desbloquear(): void
    {
        [$pessoa, $autorizacao, $terminal] = $this->pessoaNaFacial();

        Livewire::actingAs($this->gestor)->test(PessoaConsulta::class)
            ->call('abrir', $pessoa->id)
            ->assertSee('Bloquear pessoa')
            ->call('iniciarAcaoSituacao', 'bloquear')
            ->set('motivoSituacao', 'ok')
            ->call('confirmarAcaoSituacao')
            ->assertHasErrors('motivoSituacao')
            ->set('motivoSituacao', 'Furto na obra')
            ->call('confirmarAcaoSituacao')
            ->assertHasNoErrors()
            ->assertSee('Pessoa bloqueada')
            ->assertSee('Desbloquear pessoa');

        $pessoa->refresh();
        $this->assertSame('bloqueado', $pessoa->status);
        $this->assertSame('Furto na obra', $pessoa->bloqueio_motivo);
        $this->assertSame('encerrada', $autorizacao->fresh()->status);
        $this->assertGreaterThan(0, $this->revogacoesPedidas(), 'Remoção pedida à facial.');

        $envio = app(EnvioFacial::class)->enviar($pessoa, $terminal->id, $this->gestor);
        $this->assertSame('pessoa_bloqueada', $envio->codigo);

        Livewire::actingAs($this->gestor)->test(AccessValidation::class)
            ->call('selecionarPessoa', $pessoa->id)
            ->set('passo', 'concluir')->set('veioDeCarro', false)
            ->call('concluir', 'liberar')
            ->assertHasErrors('liberarEntrada');
        $this->assertSame(0, HistoricoAcesso::query()->where('resultado', 'liberado')->count());

        Livewire::actingAs($this->gestor)->test(PessoaConsulta::class)
            ->call('abrir', $pessoa->id)
            ->call('iniciarAcaoSituacao', 'desbloquear')
            ->set('motivoSituacao', 'Ocorrência resolvida')
            ->call('confirmarAcaoSituacao')
            ->assertHasNoErrors()
            ->assertSee('Pessoa desbloqueada');
        $this->assertSame('ativo', $pessoa->fresh()->status);
        $this->assertTrue(AuditoriaEvento::query()->where('action', 'pessoa_bloqueada')->exists());
        $this->assertTrue(AuditoriaEvento::query()->where('action', 'pessoa_desbloqueada')->exists());
    }

    public function test_excluir_apaga_dados_e_fotos_tira_das_faciais_e_some_das_buscas(): void
    {
        [$pessoa, $autorizacao] = $this->pessoaNaFacial();
        HistoricoAcesso::factory()->create(['pessoa_id' => $pessoa->id]);
        $arquivo = Arquivo::query()->whereIn('id', $pessoa->arquivos()->select('arquivo_id'))->sole();
        Storage::disk($arquivo->disk)->assertExists($arquivo->object_key);

        Livewire::actingAs($this->gestor)->test(PessoaConsulta::class)
            ->call('abrir', $pessoa->id)
            ->call('iniciarAcaoSituacao', 'excluir')
            ->set('motivoSituacao', 'Cadastro duplicado')
            ->call('confirmarAcaoSituacao')
            ->assertHasErrors('confirmaExclusao')
            ->set('confirmaExclusao', true)
            ->call('confirmarAcaoSituacao')
            ->assertHasNoErrors()
            ->assertSee('Cadastro excluído');

        $pessoa->refresh();
        $this->assertSame('excluido', $pessoa->status);
        $this->assertSame(SituacaoPessoa::NOME_EXCLUIDO, $pessoa->nome);
        $this->assertSame(0, $pessoa->documentos()->count());
        $this->assertSame('excluido', $arquivo->fresh()->status);
        Storage::disk($arquivo->disk)->assertMissing($arquivo->object_key);
        $this->assertSame('encerrada', $autorizacao->fresh()->status);
        $this->assertGreaterThan(0, $this->revogacoesPedidas());
        $this->assertSame(1, HistoricoAcesso::query()->where('pessoa_id', $pessoa->id)->count(), 'O histórico continua.');

        // Some das buscas e o mesmo CPF pode ser cadastrado de novo.
        $tela = Livewire::actingAs($this->gestor)->test(PessoaConsulta::class)->set('busca', '529.982.247-25');
        $this->assertSame([], collect($tela->instance()->pessoas->items())->pluck('id')->all());
        $tela->set('busca', 'excluído');
        $this->assertSame([], collect($tela->instance()->pessoas->items())->pluck('id')->all());
    }

    public function test_porteiro_sem_permissao_nao_bloqueia_nem_exclui(): void
    {
        $pessoa = Pessoa::factory()->create();
        $porteiro = $this->usuarioCom('pessoas.gerenciar', 'validacao.registrar');

        Livewire::actingAs($porteiro)->test(PessoaConsulta::class)
            ->call('abrir', $pessoa->id)
            ->assertDontSee('Excluir cadastro')
            ->assertDontSee('Bloquear pessoa')
            ->call('iniciarAcaoSituacao', 'excluir')
            ->assertForbidden();

        $this->assertSame('ativo', $pessoa->fresh()->status);
    }
}
