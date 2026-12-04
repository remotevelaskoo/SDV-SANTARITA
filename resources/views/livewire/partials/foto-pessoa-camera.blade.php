{{--
    Câmera do rosto (fotoPessoaCamera). Fica dentro do x-data do componente. A foto é guardada só no Concluir.
    Pedido do PO (13/11/2026): botões grandes ao lado da foto, não escondidos embaixo.
    Parâmetros opcionais: $rotuloAbrir (texto do botão de abrir), $fotoAtual (['url' => ..., 'legenda' => ...]),
    $facial (['id', 'nome'] da facial de captura do posto, pedido do PO de 04/12/2026) e
    $previaServidor (URL da foto já recebida no servidor, como a vinda da facial).
--}}
<p class="equipamento-management-aviso" x-show="aviso" x-text="aviso"></p>

<label class="ui-field" x-show="cameras.length > 1">
    <span class="ui-field__label">Câmera do rosto</span>
    <span class="ui-select-control">
        <select class="ui-field__control ui-field__select" x-model="cameraId" x-on:change="escolher($event.target.value)">
            <option value="">Câmera frontal do dispositivo</option>
            <template x-for="camera in cameras" :key="camera.deviceId">
                <option :value="camera.deviceId" x-text="camera.label || 'Câmera sem nome'"></option>
            </template>
        </select>
    </span>
</label>

<div class="foto-pessoa__palco">
    <div class="foto-pessoa__imagem">
        @if (! empty($previaServidor))
            <figure class="foto-pessoa__previa" x-show="!previa && !ativa">
                <img src="{{ $previaServidor }}" alt="Prévia da foto da pessoa">
                <figcaption>{{ empty($facial) ? 'Prévia da foto' : 'Foto da facial '.$facial['nome'] }}</figcaption>
            </figure>
        @elseif (! empty($fotoAtual['url']))
            <figure class="foto-pessoa__previa foto-pessoa__atual" x-show="!previa && !ativa">
                <img src="{{ $fotoAtual['url'] }}" alt="{{ $fotoAtual['alt'] ?? 'Foto atual da pessoa' }}">
                <figcaption><x-ui.badge variant="success" icon="check-circle">{{ $fotoAtual['legenda'] ?? 'Foto do cadastro' }}</x-ui.badge></figcaption>
            </figure>
        @endif
        <div class="foto-pessoa__visor" x-show="ativa">
            <video x-ref="video" autoplay playsinline muted></video>
            <span class="foto-pessoa__moldura" aria-hidden="true"></span>
        </div>
        <figure class="foto-pessoa__previa" x-show="previa && !ativa">
            <img :src="previa" alt="Prévia da foto da pessoa">
            <figcaption x-text="enviando ? 'Enviando foto…' : 'Prévia da foto'"></figcaption>
        </figure>
        @if (empty($fotoAtual['url']) && empty($previaServidor))
            <div class="foto-pessoa__vazio" x-show="!previa && !ativa" aria-hidden="true"><x-icon name="users" /><span>Sem foto</span></div>
        @endif
    </div>

    <div class="foto-pessoa__acoes">
        @if (! empty($faciaisEscolha))
            <label class="ui-field">
                <span class="ui-field__label">Facial da foto</span>
                <span class="ui-select-control">
                    <select class="ui-field__control ui-field__select" wire:model.live="facialCapturaId">
                        @foreach ($faciaisEscolha as $opcao)
                            <option value="{{ $opcao['id'] }}" @selected(($facial['id'] ?? null) === $opcao['id'])>{{ $opcao['nome'] }}</option>
                        @endforeach
                    </select>
                </span>
            </label>
        @endif
        @if (! empty($facial))
            <button type="button" class="ui-button ui-button--primary ui-button--lg" x-show="!ativa" x-on:click="encerrar(); $wire.capturarPelaFacial('{{ $erro }}')" wire:loading.attr="disabled" wire:target="capturarPelaFacial"><span class="ui-button__icon"><x-icon name="camera" /></span><span class="ui-button__content" wire:loading.remove wire:target="capturarPelaFacial">{{ empty($previaServidor) ? 'Capturar pela facial' : 'Capturar de novo' }}</span><span class="ui-button__content" wire:loading wire:target="capturarPelaFacial">Capturando…</span></button>
            <small class="foto-pessoa__facial">Peça para a pessoa olhar para a facial {{ $facial['nome'] }}.</small>
        @endif
        <button type="button" @class(['ui-button ui-button--lg', 'ui-button--primary' => empty($facial), 'ui-button--secondary' => ! empty($facial)]) x-show="!ativa && !previa" x-on:click="abrir()" :disabled="abrindo"><span class="ui-button__icon"><x-icon name="camera" /></span><span class="ui-button__content">{{ empty($facial) ? ($rotuloAbrir ?? 'Abrir câmera') : 'Usar webcam' }}</span></button>
        <button type="button" class="ui-button ui-button--success ui-button--lg" x-show="ativa" x-on:click="fotografar()"><span class="ui-button__icon"><x-icon name="camera" /></span><span class="ui-button__content">Fotografar</span></button>
        <button type="button" class="ui-button ui-button--secondary ui-button--lg" x-show="previa" x-on:click="refazer()" :disabled="enviando"><span class="ui-button__icon"><x-icon name="refresh" /></span><span class="ui-button__content">Refazer foto</span></button>
        <button type="button" class="ui-button ui-button--ghost ui-button--sm" x-show="ativa" x-on:click="fechar()"><span class="ui-button__content">Fechar câmera</span></button>
    </div>
</div>

<input type="file" accept="image/*" capture="user" class="sr-only" x-ref="nativa" x-on:change="recebidaDaCameraNativa($event)" tabindex="-1" aria-hidden="true">
@error($erro)<small class="ui-field__message ui-field__message--error" role="alert">{{ $message }}</small>@enderror
