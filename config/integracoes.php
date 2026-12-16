<?php

use App\Integracoes\Adaptadores\CameraHttp\SnapshotHttpAdaptador;
use App\Integracoes\Adaptadores\Hikvision\HikvisionIsapiAdaptador;
use App\Integracoes\Adaptadores\Simulador\SimuladorCameraPlacas;
use App\Integracoes\Adaptadores\Simulador\SimuladorEquipamento;

/*
|--------------------------------------------------------------------------
| Integrações com equipamentos (ADR-007, ADR-016)
|--------------------------------------------------------------------------
|
| Os padrões abaixo são deliberadamente restritivos. Nenhuma chave aqui
| contém segredo: credenciais técnicas ficam fora do banco e do código e
| são referenciadas por `equipamento_credenciais.referencia_segredo`.
|
*/

return [

    // Código do adaptador => classe que implementa PortaEquipamentoAcesso.
    'adaptadores' => [
        'hikvision-isapi' => HikvisionIsapiAdaptador::class,
        'simulador' => SimuladorEquipamento::class,
    ],

    // O simulador só é aceito fora de produção (ADR-007 §14: não substitui hardware real).
    'simulador_permitido' => env('SDV_INTEGRACAO_SIMULADOR_PERMITIDO', env('APP_ENV') !== 'production'),

    // Abertura remota fica desligada até a homologação em bancada (ADR-016 §11, passos 8 e 9).
    'abertura_remota_habilitada' => (bool) env('SDV_INTEGRACAO_ABERTURA_REMOTA', false),

    // Teste do relé em bancada, com o terminal "Em homologação" e sem cancela
    // ou catraca ligada (ADR-016 §11, passo 8). Independe da abertura remota
    // operacional acima, que continua desligada.
    'teste_rele_habilitado' => (bool) env('SDV_INTEGRACAO_TESTE_RELE', false),

    // Liberação manual operacional no Modo Portaria (ADR-017). Independente
    // do teste do relé e da abertura automática; desligada até homologação e
    // aprovação formal.
    'liberacao_operacional_habilitada' => (bool) env('SDV_INTEGRACAO_LIBERACAO_OPERACIONAL', false),

    // Envio da foto atual da pessoa ao terminal facial (AJ-010, ADR-013 1.1.0).
    // Desligado até a aprovação das condições do ADR-013 e a homologação do
    // envio real em bancada (docs/021 §10). Com a flag desligada, a foto
    // fica salva no SDV e o envio aparece como pendente de habilitação.
    'foto_facial_habilitada' => (bool) env('SDV_INTEGRACAO_FOTO_FACIAL', false),

    // Liberação excepcional por checkbox (ADR-017 §3.6): a observação é
    // opcional; a administração pode torná-la obrigatória.
    'liberacao_excepcional_observacao_obrigatoria' => (bool) env('SDV_LIBERACAO_EXCEPCIONAL_OBSERVACAO_OBRIGATORIA', false),

    // Validade máxima de um comando de abertura antes de expirar sem envio.
    'abertura_validade_segundos' => 15,

    // Prefixos aceitos para referência de segredo (ADR-009 §6). `vault:` fica
    // reservado até a escolha do cofre de produção.
    'segredos' => [
        'prefixos' => ['env'],
        // Senha digitada na tela e cifrada com APP_KEY. Permitida fora de
        // produção; produção exige cofre (ADR-009 §3, PEN-ADR-009-001).
        'cifrado_permitido' => (bool) env('SDV_INTEGRACAO_SEGREDO_CIFRADO', env('APP_ENV') !== 'production'),
    ],

    // Imagem estática da câmera: só em memória e em cache cifrado de curta
    // duração; não há arquivo nem histórico de imagens (sem política aprovada).
    'captura' => [
        'tamanho_maximo_bytes' => 3 * 1024 * 1024,
        'retencao_segundos' => 300,
    ],

    // Câmeras de placas (AJ-006): imagem estática sob demanda, sem vídeo
    // contínuo. Código do adaptador => classe de PortaCameraSnapshot.
    // "gateway-video" é o caminho para câmeras RTSP/ONVIF: um gateway na rede
    // interna converte o fluxo em snapshot HTTP e o SDV fala só com ele.
    // O simulador segue a mesma regra do simulador de terminais.
    'cameras_placa' => [
        'adaptadores' => [
            'snapshot-http' => SnapshotHttpAdaptador::class,
            'gateway-video' => SnapshotHttpAdaptador::class,
            'simulador-camera' => SimuladorCameraPlacas::class,
        ],
        // Caminho da foto (snapshot) por fabricante, conforme os manuais; a tela
        // preenche ao escolher o fabricante e o administrador pode trocar.
        'caminhos_conhecidos' => [
            'Intelbras' => '/cgi-bin/snapshot.cgi?channel=1',
            'Hikvision' => '/ISAPI/Streaming/channels/101/picture',
        ],
        'tamanho_maximo_bytes' => 3 * 1024 * 1024,
        // Intervalo mínimo entre capturas da mesma câmera, contra cliques repetidos.
        'intervalo_minimo_segundos' => 2,
    ],

    // Valores sugeridos no formulário de cadastro da bancada de homologação.
    'homologacao_padrao' => [
        'nome' => 'Facial Homologação 01',
        'fabricante' => 'Hikvision',
        'modelo' => 'DS-K1T673DX-BR',
        'endereco_rede' => env('SDV_HOMOLOGACAO_FACIAL_HOST', ''),
        'esquema' => 'https',
        'protocolo' => 'isapi',
        'adaptador' => 'hikvision-isapi',
        'usuario_tecnico' => 'admin',
        'ponto_codigo' => 'BANCADA-01',
        'ponto_nome' => 'Bancada de testes',
    ],

    'outbox' => [
        'lote' => 20,
        'lease_segundos' => 60,
        'max_tentativas' => 5,
        'backoff_base_segundos' => 10,
        'backoff_maximo_segundos' => 600,
    ],

    // Divergência de relógio acima deste valor é registrada no evento recebido.
    'tolerancia_relogio_segundos' => 120,

    // Histórico de passagens nas faciais: a cada quantos minutos o servidor lê
    // os eventos de cada terminal ativo. 0 desliga a coleta automática.
    'coleta_eventos_minutos' => (int) env('SDV_INTEGRACAO_COLETA_EVENTOS_MINUTOS', 2),

    'hikvision' => [
        // Matriz de homologação: firmware informado pelo terminal em
        // deviceInfo ("versão build") => estado de cada capacidade, com a
        // evidência registrada em docs/016. Só `homologada` e
        // `em_homologacao` executam; `em_homologacao` somente com o terminal
        // em homologação (bancada). Capacidade fora da lista é classificada
        // pelo adaptador (não implementada, não suportada ou detectada).
        // Firmware fora desta lista não executa nada.
        'perfis_homologados' => (static function (): array {
            $v318 = [
                'testar_conexao' => 'homologada',
                'consultar_informacoes' => 'homologada',
                'consultar_capacidades' => 'homologada',
                'capturar_imagem' => 'homologada',
                // Relé acionado em bancada em 27/09/2026 (docs/016 §5). A abertura
                // operacional continua desligada (SDV_INTEGRACAO_ABERTURA_REMOTA).
                'abertura_remota' => 'homologada',
                // Usuário com período de validade, sem foto: gravar/alterar, consultar
                // e remover validados em bancada em 25/10/2026 (AJ-006, docs/020).
                'sincronizar_credencial' => 'homologada',
                'consultar_sincronizacao' => 'homologada',
                'revogar_credencial' => 'homologada',
                // Período gravado e devolvido igual; a recusa de acesso depois do fim
                // ainda não foi observada (exige credencial de teste no terminal).
                'validade_nativa' => 'em_homologacao',
                // Foto no terminal (AJ-010): validada em bancada real em 14/11/2026
                // (pessoa reconhecida no terminal) e aprovada pelo PO em 23/11/2026.
                // O envio de foto ainda depende de SDV_INTEGRACAO_FOTO_FACIAL=true.
                'credencial_facial' => 'homologada',
                // Histórico de passagens (AcsEvent, só leitura), 15/12/2026. Formato do
                // guia oficial ISAPI; conferir a primeira coleta nos terminais reais.
                'coletar_eventos' => 'homologada',
            ];

            // Mesma versão V3.18.0 em outros builds, liberados com o perfil do
            // 250115 por decisão do PO em 23/11/2026, sem roteiro de bancada
            // próprio: 260521 (Facial Saída), 240819 e 250912 (Facial Entrada
            // Serviço, antes e depois da atualização de firmware). Conferidos
            // com testar conexão e consultar capacidades nos terminais reais.
            return [
                'V3.18.0 build 250115' => $v318,
                'V3.18.0 build 260521' => $v318,
                'V3.18.0 build 240819' => $v318,
                'V3.18.0 build 250912' => $v318,
            ];
        })(),

        // Canal de vídeo da captura. Nulo = descobrir em /Streaming/channels.
        'canal_imagem' => null,
    ],

];
