<div class="access-history">
    @php
        $variante = fn ($r) => match ($r) { 'liberado' => 'success', 'negado' => 'danger', default => 'warning' };
        $rotulo = fn ($r) => match ($r) { 'liberado' => 'Liberado', 'negado' => 'Negado', default => 'Outro' };
        $direcaoRotulo = fn ($d) => match ($d) { 'entrada' => 'Entrada', 'saida' => 'Saída', default => '—' };
    @endphp

    <section class="access-history-summary-grid" aria-label="Resumo do dia">
        <article><span>Passagens no filtro</span><strong>{{ $passagens['total'] }}</strong><small>{{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $dia)->format('d/m/Y') }}</small></article>
        <article><span>Liberados</span><strong>{{ $passagens['liberado'] }}</strong><small>Reconhecidos e autorizados</small></article>
        <article><span>Negados</span><strong>{{ $passagens['negado'] }}</strong><small>Sem direito, fora do prazo ou não reconhecidos</small></article>
        <article><span>Última leitura</span><strong>{{ $ultimaColeta ?? '—' }}</strong><small>As faciais são lidas a cada poucos minutos</small></article>
    </section>

    <section class="access-history-list-card" aria-labelledby="passagens-title">
        <header>
            <div><h2 id="passagens-title">Passagens nas faciais</h2><p>Quem passou ou tentou passar em cada facial, com data, hora e resultado.</p></div>
        </header>

        <div class="access-history-filters">
            <label class="access-history-search">
                <span class="sr-only">Buscar passagens</span>
                <x-icon name="search" />
                <input type="search" wire:model.live.debounce.300ms="busca" placeholder="Buscar pessoa ou facial">
            </label>
            <x-ui.field id="passagens-dia" label="Dia" type="date" wire:model.live="dia" :max="now()->format('Y-m-d')" />
            <x-ui.select id="passagens-facial" label="Facial" wire:model.live="facial">
                <option value="todas">Todas as faciais</option>
                @foreach ($faciais as $f)
                    <option value="{{ $f->id }}">{{ $f->nome }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select id="passagens-direcao" label="Tipo" wire:model.live="direcao">
                <option value="todas">Entradas e saídas</option>
                <option value="entrada">Somente entradas</option>
                <option value="saida">Somente saídas</option>
            </x-ui.select>
            <x-ui.select id="passagens-resultado" label="Resultado" wire:model.live="resultado">
                <option value="todos">Todos os resultados</option>
                <option value="liberado">Liberado</option>
                <option value="negado">Negado</option>
            </x-ui.select>
        </div>

        <x-ui.responsive-table
            label="Passagens nas faciais"
            :state="count($passagens['itens']) ? 'ready' : 'empty'"
            empty-title="Nenhuma passagem encontrada"
            empty-description="Escolha outro dia ou revise os filtros. As passagens aparecem alguns minutos depois de acontecerem."
        >
            <x-slot:table>
                <thead><tr><th>Data e hora</th><th>Pessoa</th><th>Facial</th><th>Tipo</th><th>Resultado</th><th>Modo</th></tr></thead>
                <tbody>
                    @foreach ($passagens['itens'] as $p)
                        <tr wire:key="passagem-{{ $p['id'] }}">
                            <td class="numeric">{{ $p['hora'] }}</td>
                            <td>@if ($p['identificada'])<strong>{{ $p['pessoa'] }}</strong>@else<em>{{ $p['pessoa'] }}</em>@endif</td>
                            <td>{{ $p['facial'] }}@if ($p['ponto'])<small>{{ $p['ponto'] }}</small>@endif</td>
                            <td>@if ($p['direcao'] === 'entrada' || $p['direcao'] === 'saida')<span class="access-history-type access-history-type--{{ $p['direcao'] }}"><x-icon :name="$p['direcao'] === 'entrada' ? 'arrow-down-left' : 'arrow-up-right'" />{{ $direcaoRotulo($p['direcao']) }}</span>@else — @endif</td>
                            <td><x-ui.badge :variant="$variante($p['resultado'])">{{ $rotulo($p['resultado']) }}</x-ui.badge></td>
                            <td>{{ $p['modo'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-slot:table>

            <x-slot:cards>
                <ul class="ui-mobile-records">
                    @foreach ($passagens['itens'] as $p)
                        <li wire:key="passagem-m-{{ $p['id'] }}">
                            <div>
                                <strong>{{ $p['pessoa'] }}</strong>
                                <small>{{ $p['facial'] }} · {{ $direcaoRotulo($p['direcao']) }}</small>
                            </div>
                            <time>{{ $p['hora'] }}</time>
                            <x-ui.badge :variant="$variante($p['resultado'])">{{ $rotulo($p['resultado']) }}</x-ui.badge>
                        </li>
                    @endforeach
                </ul>
            </x-slot:cards>
        </x-ui.responsive-table>

        <footer class="access-history-list-footer">
            <span>Exibindo {{ count($passagens['itens']) }} de {{ $passagens['total'] }} passagens</span>
            @if (count($passagens['itens']) < $passagens['total'])
                <x-ui.button variant="secondary" size="sm" wire:click="mostrarMais">Mostrar mais</x-ui.button>
            @endif
        </footer>
    </section>
</div>
