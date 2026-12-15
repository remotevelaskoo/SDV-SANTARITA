<?php

namespace Tests\Feature;

use App\Integracoes\Aplicacao\CadastroPostos;
use App\Integracoes\Aplicacao\CapturaImagemEquipamento;
use App\Integracoes\Aplicacao\TurnosOperacionais;
use App\Integracoes\Dominio\Excecoes\RegraIntegracaoViolada;
use App\Livewire\AccessValidation;
use App\Livewire\Concerns\FotoPelaFacialDoPosto;
use App\Livewire\PostoManagement;
use App\Models\AuditoriaEvento;
use App\Models\Equipamento;
use App\Models\Pessoa;
use App\Models\Posto;
use App\Models\User;
use App\Models\UsuarioImplantacao;
use App\Services\PrivateFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Integracoes\Concerns\MontaCenarioIntegracao;
use Tests\Support\ImagensPessoaSinteticas;
use Tests\TestCase;

/**
 * Pedido do PO (04/12/2026): cada posto pode ter uma facial de captura; a foto
 * da pessoa no atendimento é tirada pela câmera dessa facial, sem webcam.
 */
class FotoPelaFacialDoPostoTest extends TestCase
{
    use MontaCenarioIntegracao, RefreshDatabase;

    private User $operador;

    private Posto $posto;

    private Equipamento $facial;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararIntegracao();
        Storage::fake(PrivateFileService::DISK);

        $this->operador = $this->abrirCaixa($this->usuarioCom('validacao.registrar', 'pessoas.gerenciar', 'facial.enviar'));
        UsuarioImplantacao::query()->create(['user_id' => $this->operador->id, 'status' => 'ativa']);
        $this->posto = app(CadastroPostos::class)->criarPosto('BALCAO', 'Balcão da portaria', null, Posto::TIPO_PEDESTRES);
        app(TurnosOperacionais::class)->assumir($this->operador, $this->posto->id);

        $this->facial = $this->terminalAtivo(['nome' => 'Facial Espera Turista']);
        $this->simulador()->definirImagemCaptura($this->facial->id, ImagensPessoaSinteticas::boa());
    }

    protected function tearDown(): void
    {
        $this->encerrarIntegracao();
        parent::tearDown();
    }

    private function naFotoDoCadastroRapido(): Testable
    {
        return Livewire::actingAs($this->operador)->test(AccessValidation::class)
            ->call('openQuickRegistration')
            ->set('quickEtapa', 'conferencia')
            ->set('quickName', 'Pessoa Sintética')
            ->set('quickDocument', '529.982.247-25')
            ->set('quickAccessType', 'turista')
            ->call('continuar')
            ->assertHasNoErrors()
            ->assertSet('passo', 'foto');
    }

    public function test_sem_facial_no_posto_a_foto_segue_pela_webcam(): void
    {
        $this->naFotoDoCadastroRapido()
            ->assertDontSee('Capturar pela facial')
            ->assertSee('Abrir câmera')
            ->call('capturarPelaFacial', 'fotoPessoa')
            ->assertHasErrors('fotoPessoa')
            ->assertSet('fotoPessoa', null);
    }

    public function test_cadastro_rapido_fotografa_pela_facial_do_posto(): void
    {
        app(CadastroPostos::class)->definirFacialCaptura($this->posto, $this->facial->id);

        $tela = $this->naFotoDoCadastroRapido()
            ->assertSee('Capturar pela facial')
            ->assertSee('Usar webcam')
            ->call('capturarPelaFacial', 'fotoPessoa')
            ->assertHasNoErrors()
            ->assertSee('Foto da facial Facial Espera Turista');
        $this->assertInstanceOf(TemporaryUploadedFile::class, $tela->get('fotoPessoa'));

        $tela->call('continuar')->set('veioDeCarro', false)->call('continuar')
            ->set('contribution', 'no')->call('continuar')
            ->assertSet('passo', 'concluir')
            ->call('concluir', 'pendente')
            ->assertHasNoErrors();

        $this->assertNotNull(Pessoa::query()->sole()->fotoVigente(), 'A foto da facial vira a foto do cadastro.');
    }

    public function test_foto_ruim_da_facial_e_descartada_para_refazer(): void
    {
        // Sem imagem configurada o simulador devolve 1x1: pequena demais para rosto.
        $semImagem = $this->terminalAtivo(['nome' => 'Facial sem imagem']);
        app(CadastroPostos::class)->definirFacialCaptura($this->posto, $semImagem->id);

        $this->naFotoDoCadastroRapido()
            ->call('capturarPelaFacial', 'fotoPessoa')
            ->assertHasErrors('fotoPessoa')
            ->assertSet('fotoPessoa', null);
    }

    public function test_guarita_principal_escolhe_qualquer_facial_com_a_do_posto_como_padrao(): void
    {
        // PO 04/12/2026: Guarita Principal escolhe entre todas; a do posto vem marcada.
        $outra = $this->terminalAtivo(['nome' => 'Facial Entrada Principal']);
        $this->simulador()->definirImagemCaptura($outra->id, ImagensPessoaSinteticas::boa());
        $principal = app(CadastroPostos::class)->criarPosto('PRINCIPAL', 'Guarita Principal');
        app(CadastroPostos::class)->definirFacialCaptura($principal, $this->facial->id);
        $this->operador = $this->abrirCaixa($this->usuarioCom('validacao.registrar', 'pessoas.gerenciar', 'facial.enviar'));
        UsuarioImplantacao::query()->create(['user_id' => $this->operador->id, 'status' => 'ativa']);
        app(TurnosOperacionais::class)->assumir($this->operador, $principal->id);

        $tela = $this->naFotoDoCadastroRapido()
            ->assertSee('Facial da foto')
            ->assertSee('Facial Entrada Principal')
            ->assertSet('facialCapturaId', $this->facial->id)
            ->set('facialCapturaId', $outra->id)
            ->call('capturarPelaFacial', 'fotoPessoa')
            ->assertHasNoErrors()
            ->assertSee('Foto da facial Facial Entrada Principal');
        $this->assertInstanceOf(TemporaryUploadedFile::class, $tela->get('fotoPessoa'));
    }

    public function test_outros_postos_usam_so_a_facial_do_posto(): void
    {
        $outra = $this->terminalAtivo(['nome' => 'Facial Entrada Principal']);
        app(CadastroPostos::class)->definirFacialCaptura($this->posto, $this->facial->id);

        $this->naFotoDoCadastroRapido()
            ->assertDontSee('Facial da foto')
            ->assertSee('Capturar pela facial')
            ->set('facialCapturaId', $outra->id)
            ->call('capturarPelaFacial', 'fotoPessoa')
            ->assertHasNoErrors()
            ->assertSee('Foto da facial Facial Espera Turista');
    }

    public function test_pessoa_ja_cadastrada_tambem_e_fotografada_pela_facial(): void
    {
        app(CadastroPostos::class)->definirFacialCaptura($this->posto, $this->facial->id);
        $pessoa = Pessoa::factory()->create();

        $tela = Livewire::actingAs($this->operador)->test(AccessValidation::class)
            ->call('selecionarPessoa', $pessoa->id)
            ->call('capturarPelaFacial', 'fotoIdentificacao')
            ->assertHasNoErrors();

        $this->assertInstanceOf(TemporaryUploadedFile::class, $tela->get('fotoIdentificacao'));
    }

    public function test_sem_permissao_de_pessoas_nao_fotografa_pela_facial(): void
    {
        app(CadastroPostos::class)->definirFacialCaptura($this->posto, $this->facial->id);
        $consulta = $this->usuarioCom('validacao.registrar');

        $this->assertNull(app(TurnosOperacionais::class)->turnoAtivo($consulta));
        $this->assertNull(
            (new class
            {
                use FotoPelaFacialDoPosto;
            })->facialDoPosto(),
            'Sem turno no posto, nenhuma facial é oferecida.',
        );

        $this->expectException(RegraIntegracaoViolada::class);
        app(CapturaImagemEquipamento::class)->fotoParaCadastro($this->facial, $consulta);
    }

    public function test_gestor_define_e_tira_a_facial_de_captura_do_posto(): void
    {
        $gestor = $this->usuarioCom('integracoes.gerenciar');

        Livewire::actingAs($gestor)->test(PostoManagement::class)
            ->assertSee('Facial de captura da foto')
            ->assertSee('Facial Espera Turista')
            ->set("facialEscolhida.{$this->posto->id}", $this->facial->id)
            ->call('definirFacialCaptura', $this->posto->id)
            ->assertSet('feedback.title', 'Facial de captura definida');
        $this->assertSame($this->facial->id, $this->posto->fresh()->equipamento_captura_id);
        $this->assertTrue(AuditoriaEvento::query()->where('action', 'posto_facial_captura_definida')->exists());

        Livewire::actingAs($gestor)->test(PostoManagement::class)
            ->set("facialEscolhida.{$this->posto->id}", 'nao-existe')
            ->call('definirFacialCaptura', $this->posto->id)
            ->assertSet('feedback.variant', 'danger')
            ->set("facialEscolhida.{$this->posto->id}", '')
            ->call('definirFacialCaptura', $this->posto->id)
            ->assertSet('feedback.title', 'Posto sem facial de captura');
        $this->assertNull($this->posto->fresh()->equipamento_captura_id);
    }
}
