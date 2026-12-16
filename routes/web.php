<?php

use App\Http\Controllers\EquipamentoImagemController;
use App\Http\Controllers\PreCadastroDivulgacaoController;
use App\Http\Controllers\ProtectedFileController;
use App\Integracoes\Aplicacao\TurnosOperacionais;
use App\Livewire\AccessHistory;
use App\Livewire\AccessValidation;
use App\Livewire\ActiveSessions;
use App\Livewire\AuditLog;
use App\Livewire\CameraPlacasManagement;
use App\Livewire\CashRegister;
use App\Livewire\CatalogoManagement;
use App\Livewire\CompanyManagement;
use App\Livewire\ConfiguracaoManagement;
use App\Livewire\Dashboard;
use App\Livewire\EquipamentoManagement;
use App\Livewire\ForgotPassword;
use App\Livewire\ImplantacaoSelection;
use App\Livewire\Login;
use App\Livewire\PackageManagement;
use App\Livewire\PassagensFaciais;
use App\Livewire\PerfilManagement;
use App\Livewire\PersonRegistration;
use App\Livewire\PessoaConsulta;
use App\Livewire\PontoAcessoManagement;
use App\Livewire\Portaria;
use App\Livewire\PostoManagement;
use App\Livewire\PreRegistrationQueue;
use App\Livewire\PreRegistrationReview;
use App\Livewire\PropertyManagement;
use App\Livewire\PublicPreRegistration;
use App\Livewire\RelatorioFinalPortaria;
use App\Livewire\Reports;
use App\Livewire\ResetPassword;
use App\Livewire\SelecaoPosto;
use App\Livewire\TrocarSenha;
use App\Livewire\UserManagement;
use App\Livewire\VehicleManagement;
use App\Services\AuditService;
use App\Support\Navigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/entrar');

Route::get('/entrar', Login::class)->name('login');

Route::post('/sair', function (Request $request, AuditService $audit, TurnosOperacionais $turnos) {
    if ($request->user() !== null) {
        // Com o caixa aberto não se sai: o posto ficaria preso com dinheiro
        // sem conferência (SDV-OPE-018 §14).
        if ($turnos->caixaAberto($request->user()) !== null) {
            return redirect()->back(fallback: route('cash-register'))
                ->with('erro_titulo', 'Caixa aberto')
                ->with('erro', 'Feche o caixa antes de sair. Ao sair, o seu turno no posto é encerrado e o posto fica livre para o próximo operador.');
        }

        // Sair do sistema encerra o turno no posto (SDV-OPE-018 §2).
        rescue(fn () => $turnos->encerrar($request->user(), TurnosOperacionais::MOTIVO_SAIDA), report: false);
    }

    $audit->record(
        action: 'saiu',
        module: 'autenticacao',
        entityType: 'sessao',
        entityId: hash('sha256', $request->session()->getId()),
        classification: 'restrita',
    );

    Auth::logout();

    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout');
Route::get('/pre-cadastro/convite-demonstracao', PublicPreRegistration::class)->name('pre-registration.public');
Route::get('/esqueci-minha-senha', ForgotPassword::class)->name('password.request');
Route::get('/redefinir-senha/{token}', ResetPassword::class)->name('password.reset');

Route::get('/inicio', function (Request $request) {
    // Mantém o aviso de acesso negado até a área inicial que será exibida.
    $request->session()->reflash();

    return redirect()->route(Navigation::homeRoute($request->user()));
})->middleware('auth')->name('home');
Route::get('/dashboard', Dashboard::class)->middleware(['auth', 'permissao:dashboard.visualizar'])->name('dashboard');
Route::get('/selecionar-implantacao', ImplantacaoSelection::class)->middleware('auth')->name('implantacao.selecionar');
Route::get('/selecionar-posto', SelecaoPosto::class)->middleware('auth')->name('posto.selecionar');
Route::get('/portaria', Portaria::class)->middleware(['auth', 'permissao:validacao.registrar'])->name('portaria');
Route::get('/portaria/relatorio-final', RelatorioFinalPortaria::class)->middleware(['auth', 'permissao:validacao.registrar'])->name('portaria.relatorio-final');
Route::get('/validacao', AccessValidation::class)->middleware(['auth', 'permissao:validacao.registrar'])->name('validation');
Route::get('/entradas-saidas', AccessHistory::class)->middleware(['auth', 'permissao:validacao.registrar'])->name('access-history');
Route::get('/passagens-faciais', PassagensFaciais::class)->middleware(['auth', 'permissao:validacao.registrar'])->name('passagens-faciais');
Route::get('/pre-cadastros', PreRegistrationQueue::class)->middleware(['auth', 'permissao:pre-registro.analisar'])->name('pre-registrations');
Route::get('/pre-cadastros/divulgacao', PreCadastroDivulgacaoController::class)->middleware(['auth', 'permissao:pre-registro.analisar'])->name('pre-registrations.share');
Route::get('/pre-cadastros/{preRegistration}/analise', PreRegistrationReview::class)->middleware(['auth', 'permissao:pre-registro.analisar'])->name('pre-registrations.review');
Route::get('/imoveis', PropertyManagement::class)->middleware(['auth', 'permissao:imoveis.consultar'])->name('properties');
Route::get('/veiculos', VehicleManagement::class)->middleware(['auth', 'permissao:veiculos.consultar'])->name('vehicles');
Route::get('/pessoas', PessoaConsulta::class)->middleware(['auth', 'permissao:pessoas.gerenciar'])->name('people');
Route::get('/pessoas/nova', PersonRegistration::class)->middleware(['auth', 'permissao:pessoas.gerenciar'])->name('people.create');
Route::get('/empresas', CompanyManagement::class)->middleware(['auth', 'permissao:empresas.consultar'])->name('companies');
Route::get('/caixa', CashRegister::class)->middleware(['auth', 'permissao:caixa.proprio.gerenciar'])->name('cash-register');
Route::get('/encomendas', PackageManagement::class)->middleware(['auth', 'permissao:encomendas.registrar'])->name('packages');
Route::get('/relatorios', Reports::class)->middleware(['auth', 'permissao:relatorios.proprio.consultar,relatorios.consolidado.consultar'])->name('reports');
Route::get('/usuarios', UserManagement::class)->middleware(['auth', 'permissao:usuarios.administrar'])->name('users');
Route::get('/perfis', PerfilManagement::class)->middleware(['auth', 'permissao:perfis.administrar'])->name('profiles');
Route::get('/configuracoes', ConfiguracaoManagement::class)->middleware(['auth', 'permissao:configuracoes.gerenciar'])->name('settings');
Route::get('/catalogos', CatalogoManagement::class)->middleware(['auth', 'permissao:catalogos.gerenciar'])->name('catalogs');
Route::get('/equipamentos', EquipamentoManagement::class)->middleware(['auth', 'permissao:integracoes.gerenciar'])->name('equipment');
Route::get('/pontos-acesso', PontoAcessoManagement::class)->middleware(['auth', 'permissao:integracoes.gerenciar'])->name('access-points');
Route::get('/cameras-placas', CameraPlacasManagement::class)->middleware(['auth', 'permissao:integracoes.gerenciar'])->name('plate-cameras');
Route::get('/postos', PostoManagement::class)->middleware(['auth', 'permissao:integracoes.gerenciar,postos.liberar'])->name('posts');
Route::get('/equipamentos/{equipamento}/imagem', EquipamentoImagemController::class)
    ->middleware(['auth', 'permissao:integracoes.gerenciar', 'throttle:30,1'])
    ->name('equipment.image');
Route::get('/sessoes', ActiveSessions::class)->middleware('auth')->name('sessions');
Route::get('/trocar-senha', TrocarSenha::class)->middleware('auth')->name('senha.trocar');
Route::get('/auditoria', AuditLog::class)->middleware(['auth', 'permissao:auditoria.consultar'])->name('audit-log');
Route::get('/arquivos/{arquivo}/visualizar', ProtectedFileController::class)
    ->middleware(['auth', 'permissao:arquivos.sensiveis.visualizar'])
    ->name('protected-files.show');

if (app()->environment(['local', 'testing'])) {
    Route::view('/componentes', 'design-system')->name('design-system');
}
