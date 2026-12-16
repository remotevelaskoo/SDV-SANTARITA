// Painel de gestão (PO 15/11/2026): só leitura dos totais enviados pelo servidor da portaria.
const $ = (id) => document.getElementById(id);
const CHAVE = "sdv-gestao-sessao";
const real = new Intl.NumberFormat("pt-BR", { style: "currency", currency: "BRL" });
const hora = (iso) =>
    iso ? new Date(iso).toLocaleTimeString("pt-BR", { hour: "2-digit", minute: "2-digit" }) : "—";
const dataLonga = (dia) =>
    new Date(`${dia}T12:00:00`).toLocaleDateString("pt-BR", { weekday: "long", day: "2-digit", month: "long" });
const FORMAS = { dinheiro: "Dinheiro", pix: "Pix", cartao: "Cartão", outro: "Outro" };
const SVG = "http://www.w3.org/2000/svg";

let sessao = ler();
let atualizacao = null;
let resposta = null;
let colaborador = "";

function ler() {
    try {
        return JSON.parse(sessionStorage.getItem(CHAVE) ?? "null");
    } catch {
        return null;
    }
}
function guardar(valor) {
    sessao = valor;
    try {
        if (valor) sessionStorage.setItem(CHAVE, JSON.stringify(valor));
        else sessionStorage.removeItem(CHAVE);
    } catch {
        /* Sem armazenamento: a sessão vale só enquanto a página estiver aberta. */
    }
}

async function api(metodo, corpo, query = "") {
    const r = await fetch(`/api/gestao${query}`, {
        method: metodo,
        headers: {
            "Content-Type": "application/json",
            ...(sessao && metodo === "GET" ? { Authorization: `Bearer ${sessao.token}` } : {}),
        },
        body: corpo ? JSON.stringify(corpo) : undefined,
    });
    const dados = await r.json().catch(() => ({}));
    return { status: r.status, dados };
}

function mostrarEntrada(mensagem) {
    clearInterval(atualizacao);
    guardar(null);
    $("painel").hidden = true;
    $("sair").hidden = true;
    $("entrar").hidden = false;
    $("erro-entrar").hidden = !mensagem;
    $("erro-entrar").textContent = mensagem ?? "";
}

// Período De/Até (PO 15/11/2026). Sem datas, a nuvem devolve o último dia enviado.
async function carregar(de, ate) {
    const query = de && ate ? `?de=${encodeURIComponent(de)}&ate=${encodeURIComponent(ate)}` : "";
    let r = await api("GET", null, query);
    if (r.status === 401 && sessao?.refresh) {
        const novo = await api("POST", { action: "renovar", refresh: sessao.refresh });
        if (novo.status === 200) {
            guardar(novo.dados);
            r = await api("GET", null, query);
        }
    }
    if (r.status === 401 || r.status === 403) {
        return mostrarEntrada(r.dados.error ?? "Entre novamente.");
    }
    if (r.status !== 200) {
        $("aviso").hidden = false;
        $("aviso").textContent = r.dados.error ?? "Painel indisponível no momento. Tente de novo em instantes.";
        return;
    }
    resposta = r.dados;
    desenhar();
}

function cartao(rotulo, valor) {
    const div = document.createElement("div");
    div.className = "cartao numero";
    const span = document.createElement("span");
    span.textContent = rotulo;
    const strong = document.createElement("strong");
    strong.textContent = valor;
    div.append(span, strong);
    return div;
}

function opcao(valor, texto, selecionada) {
    const o = document.createElement("option");
    o.value = valor;
    o.textContent = texto;
    o.selected = selecionada;
    return o;
}

// Pizza em SVG puro (sem biblioteca; a CSP do portal só aceita arquivos próprios).
function pizza(alvo, fatias, formatar) {
    const itens = fatias.filter(([, v]) => v > 0);
    const total = itens.reduce((s, [, v]) => s + v, 0);
    const caixa = document.createElement("div");
    caixa.className = "pizza";
    if (!total) {
        const vazio = document.createElement("p");
        vazio.className = "suave";
        vazio.textContent = "Sem valores neste dia.";
        alvo.replaceChildren(vazio);
        return;
    }
    const svg = document.createElementNS(SVG, "svg");
    svg.setAttribute("viewBox", "-1 -1 2 2");
    svg.setAttribute("role", "img");
    svg.setAttribute(
        "aria-label",
        itens.map(([n, v]) => `${n}: ${formatar(v)} (${Math.round((v / total) * 100)}%)`).join("; "),
    );
    let angulo = -Math.PI / 2;
    itens.forEach(([nome, valor], i) => {
        const fracao = valor / total;
        let forma;
        if (fracao >= 0.9999) {
            forma = document.createElementNS(SVG, "circle");
            forma.setAttribute("r", "1");
        } else {
            const fim = angulo + fracao * 2 * Math.PI;
            forma = document.createElementNS(SVG, "path");
            forma.setAttribute(
                "d",
                `M0 0 L${Math.cos(angulo)} ${Math.sin(angulo)} A1 1 0 ${fracao > 0.5 ? 1 : 0} 1 ${Math.cos(fim)} ${Math.sin(fim)} Z`,
            );
            angulo = fim;
        }
        forma.setAttribute("class", `fatia cor-${i % 6}`);
        const titulo = document.createElementNS(SVG, "title");
        titulo.textContent = `${nome}: ${formatar(valor)}`;
        forma.append(titulo);
        svg.append(forma);
    });
    const furo = document.createElementNS(SVG, "circle");
    furo.setAttribute("r", "0.55");
    furo.setAttribute("class", "furo");
    svg.append(furo);

    const legenda = document.createElement("ul");
    legenda.className = "legenda";
    itens.forEach(([nome, valor], i) => {
        const li = document.createElement("li");
        const cor = document.createElement("i");
        cor.className = `cor-${i % 6}`;
        const rotulo = document.createElement("span");
        rotulo.textContent = nome;
        const numero = document.createElement("strong");
        numero.textContent = `${formatar(valor)} · ${Math.round((valor / total) * 100)}%`;
        li.append(cor, rotulo, numero);
        legenda.append(li);
    });
    caixa.append(svg, legenda);
    alvo.replaceChildren(caixa);
}

function somarFormas(lista) {
    const soma = {};
    for (const cx of lista) {
        for (const [f, v] of Object.entries(cx.por_forma ?? {})) soma[f] = (soma[f] ?? 0) + v;
    }
    return soma;
}

const arred = (v) => Math.round(v * 100) / 100;
const dataCurta = (dia) => new Date(`${dia}T12:00:00`).toLocaleDateString("pt-BR", { day: "2-digit", month: "2-digit" });
const quando = (iso) =>
    !iso ? "—" : multiDia ? `${new Date(iso).toLocaleDateString("pt-BR", { day: "2-digit", month: "2-digit" })} ${hora(iso)}` : hora(iso);
let dadosAtuais = null;
let multiDia = false;

// Soma os dias do período. O mesmo caixa pode aparecer em dois dias (virou a
// meia-noite): fica a versão mais recente dele.
function somarPeriodo(periodo) {
    const dias = periodo.filter((p) => p.dados);
    if (dias.length <= 1) return dias[0]?.dados ?? null;
    const soma = {
        arrecadacao: { total: 0, contribuicoes: 0, lancamentos_manuais: 0, saidas_e_estornos: 0, por_forma: {} },
        contribuicoes: { pagas: 0, nao_contribui: 0, isentas: 0 },
        acessos: { entradas: 0, saidas: 0, negados: 0, pendentes: 0, pessoas: 0 },
        cadastros: { pessoas_novas: 0, pre_cadastros_recebidos: 0, pre_cadastros_aguardando: 0 },
        faciais: { entradas: 0, saidas: 0, negadas: 0, por_facial: [] },
        caixas: [],
        pessoas: [],
    };
    const caixas = new Map();
    const faciais = new Map();
    for (const { dados: d } of dias) {
        for (const grupo of ["arrecadacao", "contribuicoes", "acessos", "cadastros", "faciais"]) {
            for (const [k, v] of Object.entries(d[grupo] ?? {})) {
                if (typeof v === "number" && k in soma[grupo]) soma[grupo][k] = arred(soma[grupo][k] + v);
            }
        }
        for (const [f, v] of Object.entries(d.arrecadacao?.por_forma ?? {})) {
            soma.arrecadacao.por_forma[f] = arred((soma.arrecadacao.por_forma[f] ?? 0) + v);
        }
        for (const f of d.faciais?.por_facial ?? []) {
            const chave = `${f.facial}|${f.ponto ?? ""}`;
            const atual = faciais.get(chave) ?? { ...f, entradas: 0, saidas: 0, negadas: 0 };
            for (const k of ["entradas", "saidas", "negadas"]) atual[k] += f[k] ?? 0;
            faciais.set(chave, atual);
        }
        for (const cx of d.caixas ?? []) caixas.set(`${cx.operador}|${cx.aberto_em}`, cx);
        soma.pessoas.push(...(d.pessoas ?? []));
    }
    soma.cadastros.pre_cadastros_aguardando = dias.at(-1).dados.cadastros?.pre_cadastros_aguardando ?? 0;
    soma.faciais.por_facial = [...faciais.values()].sort((x, y) => x.facial.localeCompare(y.facial));
    soma.caixas = [...caixas.values()].sort((x, y) => (x.aberto_em ?? "").localeCompare(y.aberto_em ?? ""));
    soma.pessoas.sort((x, y) => (y.hora ?? "").localeCompare(x.hora ?? ""));
    return soma;
}

function desenhar() {
    const r = resposta;
    $("entrar").hidden = true;
    $("painel").hidden = false;
    $("sair").hidden = false;
    $("condominio").textContent = r.condominio ?? "Santa Rita";

    const hoje = new Date().toLocaleDateString("sv-SE");
    const de = r.de ?? r.dia;
    const ate = r.ate ?? r.dia;
    const dias = r.dias ?? [];
    for (const id of ["de", "ate"]) {
        $(id).min = dias.at(-1) ?? "";
        $(id).max = hoje;
    }
    $("de").value = de ?? "";
    $("ate").value = ate ?? "";
    multiDia = Boolean(de && ate && de !== ate);
    const periodo = r.periodo ?? (r.dados ? [{ dia: r.dia, dados: r.dados, atualizado_em: r.atualizado_em }] : []);
    const comDados = periodo.filter((p) => p.dados).length;

    $("titulo-dia").textContent = !ate
        ? "Sem dados ainda"
        : multiDia
          ? `${dataCurta(de)} a ${dataCurta(ate)}`
          : ate === hoje
            ? "Hoje"
            : dataLonga(ate);
    const d = somarPeriodo(periodo);
    dadosAtuais = d;
    const sufixo = multiDia ? "no período" : "no dia";
    $("titulo-contribuicoes").textContent = multiDia ? "Contribuições do período" : "Contribuições do dia";
    $("titulo-movimento").textContent = `Movimento do condomínio ${sufixo}`;
    $("titulo-pessoas").textContent = `Quem entrou ${sufixo}`;
    if (!d) {
        $("aviso").hidden = false;
        $("aviso").textContent = multiDia
            ? "O servidor da portaria não enviou números para nenhum dia deste período."
            : "O servidor da portaria ainda não enviou números para este dia.";
        $("atualizado").textContent = "";
        $("colaborador").replaceChildren(opcao("", "Todos", true));
        for (const id of ["numeros", "numeros-faciais", "faciais", "caixas", "pessoas", "pizza-formas", "pizza-colaboradores", "pizza-contribuicoes"]) {
            $(id).replaceChildren();
        }
        $("total").textContent = real.format(0);
        $("composicao").textContent = "";
        return;
    }

    // Os números chegam a cada 5 minutos; se o último envio de hoje for antigo, avisa.
    const deHoje = periodo.find((p) => p.dia === hoje);
    const minutos = deHoje?.atualizado_em ? (Date.now() - new Date(deHoje.atualizado_em).getTime()) / 60000 : Infinity;
    $("atualizado").textContent = multiDia
        ? `${comDados} dia(s) com números no período · atualizado às ${hora(r.atualizado_em)}`
        : `Atualizado às ${hora(r.atualizado_em)} · enviado pelo servidor da portaria a cada 5 minutos`;
    $("aviso").hidden = !(ate === hoje && minutos > 15);
    $("aviso").textContent =
        "Sem atualização há mais de 15 minutos. A internet ou o servidor da portaria podem estar fora; os números podem estar desatualizados.";

    const caixas = d.caixas ?? [];
    const nomes = [...new Set(caixas.map((cx) => cx.operador ?? "—"))].sort((a, b) => a.localeCompare(b, "pt-BR"));
    if (colaborador && !nomes.includes(colaborador)) colaborador = "";
    $("colaborador").replaceChildren(
        opcao("", "Todos", !colaborador),
        ...nomes.map((n) => opcao(n, n, n === colaborador)),
    );
    const meus = colaborador ? caixas.filter((cx) => (cx.operador ?? "—") === colaborador) : caixas;

    const a = d.arrecadacao ?? {};
    if (colaborador) {
        const pagas = meus.reduce((s, cx) => s + (cx.contribuicoes_pagas ?? 0), 0);
        $("rotulo-total").textContent = `Arrecadado por ${colaborador}`;
        $("total").textContent = real.format(meus.reduce((s, cx) => s + (cx.arrecadado ?? 0), 0));
        $("composicao").textContent = `${meus.length} caixa(s) · ${pagas} contribuição(ões) paga(s) · saídas ${real.format(
            meus.reduce((s, cx) => s + (cx.saidas ?? 0), 0),
        )}`;
    } else {
        $("rotulo-total").textContent = multiDia ? "Arrecadado no período" : "Arrecadado no dia";
        $("total").textContent = real.format(a.total ?? 0);
        $("composicao").textContent = `Contribuições ${real.format(a.contribuicoes ?? 0)} · lançamentos ${real.format(
            a.lancamentos_manuais ?? 0,
        )} · saídas e estornos ${real.format(a.saidas_e_estornos ?? 0)}`;
    }

    const formas = colaborador ? somarFormas(meus) : (a.por_forma ?? {});
    pizza(
        $("pizza-formas"),
        Object.entries(formas).map(([f, v]) => [FORMAS[f] ?? f, v]),
        (v) => real.format(v),
    );
    const porPessoa = {};
    for (const cx of caixas) porPessoa[cx.operador ?? "—"] = (porPessoa[cx.operador ?? "—"] ?? 0) + (cx.arrecadado ?? 0);
    // Recebimentos registrados sem caixa (antes da regra de caixa aberto) também contam no total do dia.
    const semCaixa = Math.round(((a.total ?? 0) - Object.values(porPessoa).reduce((s, v) => s + v, 0)) * 100) / 100;
    if (semCaixa > 0) porPessoa["Sem caixa vinculado"] = semCaixa;
    pizza(
        $("pizza-colaboradores"),
        Object.entries(porPessoa).sort((x, y) => y[1] - x[1]),
        (v) => real.format(v),
    );
    const c = d.contribuicoes ?? {};
    pizza(
        $("pizza-contribuicoes"),
        [
            ["Contribuíram", c.pagas ?? 0],
            ["Não contribuíram", c.nao_contribui ?? 0],
            ["Isentos", c.isentas ?? 0],
        ],
        (v) => `${v}`,
    );

    const ac = d.acessos ?? {};
    const cad = d.cadastros ?? {};
    $("numeros").replaceChildren(
        cartao("Entradas validadas na portaria", ac.entradas ?? 0),
        cartao("Pessoas atendidas", ac.pessoas ?? 0),
        cartao("Negados", ac.negados ?? 0),
        cartao("Cadastros novos", cad.pessoas_novas ?? 0),
        cartao("Pré-cadastros recebidos", cad.pre_cadastros_recebidos ?? 0),
    );

    // Passagens lidas das faciais (PO 16/12/2026). Dias enviados antes disso não têm.
    const fa = d.faciais ?? { entradas: 0, saidas: 0, negadas: 0, por_facial: [] };
    $("numeros-faciais").replaceChildren(
        cartao("Entradas nas faciais", fa.entradas ?? 0),
        cartao("Saídas nas faciais", fa.saidas ?? 0),
        cartao("Rostos não liberados", fa.negadas ?? 0),
    );
    $("faciais").replaceChildren(
        ...(fa.por_facial ?? []).map((f) => {
            const tr = document.createElement("tr");
            for (const [texto, classe] of [
                [f.facial ?? "—"],
                [f.ponto ?? "—"],
                [`${f.entradas ?? 0}`, "num"],
                [`${f.saidas ?? 0}`, "num"],
                [`${f.negadas ?? 0}`, "num"],
            ]) {
                const td = document.createElement("td");
                td.textContent = texto;
                if (classe) td.className = classe;
                tr.append(td);
            }
            return tr;
        }),
    );
    $("sem-faciais").hidden = (fa.por_facial ?? []).length > 0;

    const linhas = meus.map((cx) => {
        const tr = document.createElement("tr");
        const celula = (texto, classe) => {
            const td = document.createElement("td");
            td.textContent = texto;
            if (classe) td.className = classe;
            return td;
        };
        const operador = celula(cx.operador ?? "—");
        if (cx.situacao === "aberto") {
            const selo = document.createElement("span");
            selo.className = "selo";
            selo.textContent = "aberto";
            operador.append(selo);
        }
        const dif = cx.diferenca;
        tr.append(
            operador,
            celula(cx.posto ?? "—"),
            celula(`${quando(cx.aberto_em)} – ${cx.fechado_em ? quando(cx.fechado_em) : "agora"}`),
            celula(real.format(cx.arrecadado ?? 0), "num"),
            celula(real.format(cx.esperado ?? 0), "num"),
            celula(cx.informado == null ? "—" : real.format(cx.informado), "num"),
            celula(
                dif == null ? "—" : real.format(dif),
                `num ${dif == null || dif === 0 ? "" : dif > 0 ? "positivo" : "negativo"}`,
            ),
        );
        return tr;
    });
    if (!linhas.length) {
        const tr = document.createElement("tr");
        const td = document.createElement("td");
        td.colSpan = 7;
        td.className = "suave";
        td.textContent = "Nenhum caixa aberto neste dia.";
        tr.append(td);
        linhas.push(tr);
    }
    $("caixas").replaceChildren(...linhas);
    desenharPessoas();

    clearInterval(atualizacao);
    if (ate === hoje) atualizacao = setInterval(() => carregar($("de").value, $("ate").value), 60000);
}

const TIPOS = {
    visitante: "Visitante",
    prestador: "Prestador",
    morador: "Morador",
    proprietario: "Proprietário",
    inquilino: "Inquilino",
    funcionario: "Funcionário",
    nao_identificado: "Não identificado",
};
const PAGAMENTOS = { pago: "Contribuiu", sem_pagamento: "Não contribuiu", isento: "Isento" };
const rotuloTipo = (t) => TIPOS[t] ?? (t ? t.charAt(0).toUpperCase() + t.slice(1).replaceAll("_", " ") : "—");

// Quem entrou no dia (PO 15/11/2026): nome, tipo e pagamento. Documento e foto ficam no condomínio.
function desenharPessoas() {
    const todas = dadosAtuais?.pessoas ?? [];
    const tipoAtual = $("filtro-tipo").value;
    const tipos = [...new Set(todas.map((p) => p.tipo))].sort((a, b) => rotuloTipo(a).localeCompare(rotuloTipo(b), "pt-BR"));
    $("filtro-tipo").replaceChildren(
        opcao("", "Todos", !tipoAtual || !tipos.includes(tipoAtual)),
        ...tipos.map((t) => opcao(t, rotuloTipo(t), t === tipoAtual)),
    );

    const busca = $("busca-pessoa").value.trim().toLocaleLowerCase("pt-BR");
    const tipo = $("filtro-tipo").value;
    const pagamento = $("filtro-pagamento").value;
    const lista = todas.filter(
        (p) =>
            (!colaborador || p.operador === colaborador) &&
            (!tipo || p.tipo === tipo) &&
            (!pagamento || (pagamento === "nenhum" ? !p.pagamento : p.pagamento === pagamento)) &&
            (!busca || (p.nome ?? "").toLocaleLowerCase("pt-BR").includes(busca)),
    );

    const pagas = lista.filter((p) => p.pagamento === "pago");
    $("resumo-pessoas").textContent = todas.length
        ? `${lista.length} entrada(s)${colaborador ? ` atendidas por ${colaborador}` : ""} · ${pagas.length} contribuíram · ${real.format(
              pagas.reduce((s, p) => s + (p.valor ?? 0), 0),
          )}`
        : "";

    const linhas = lista.map((p) => {
        const tr = document.createElement("tr");
        const celula = (texto, classe) => {
            const td = document.createElement("td");
            td.textContent = texto;
            if (classe) td.className = classe;
            return td;
        };
        const situacao = celula(PAGAMENTOS[p.pagamento] ?? "Sem cobrança");
        situacao.className = `pagamento ${p.pagamento ?? "nenhum"}`;
        tr.append(
            celula(quando(p.hora)),
            celula(p.nome ?? "—"),
            celula(rotuloTipo(p.tipo)),
            situacao,
            celula(p.valor == null ? "—" : `${real.format(p.valor)}${p.forma ? ` · ${FORMAS[p.forma] ?? p.forma}` : ""}`, "num"),
            celula(p.operador ?? "—"),
        );
        return tr;
    });
    if (!linhas.length) {
        const tr = document.createElement("tr");
        const td = document.createElement("td");
        td.colSpan = 6;
        td.className = "suave";
        td.textContent = todas.length ? "Ninguém com esses filtros." : "Nenhuma entrada registrada neste dia.";
        tr.append(td);
        linhas.push(tr);
    }
    $("pessoas").replaceChildren(...linhas);
}

$("form-entrar").addEventListener("submit", async (evento) => {
    evento.preventDefault();
    const botao = evento.submitter;
    botao.disabled = true;
    try {
        const r = await api("POST", { action: "login", email: $("email").value, senha: $("senha").value });
        if (r.status !== 200) return mostrarEntrada(r.dados.error ?? "Não foi possível entrar.");
        guardar(r.dados);
        $("senha").value = "";
        await carregar();
    } finally {
        botao.disabled = false;
    }
});
function consultarPeriodo() {
    let de = $("de").value;
    let ate = $("ate").value;
    if (!de || !ate) return;
    if (de > ate) [de, ate] = [ate, de];
    carregar(de, ate);
}
$("de").addEventListener("change", consultarPeriodo);
$("ate").addEventListener("change", consultarPeriodo);
// Atalhos: hoje, últimos 7 dias e mês atual.
for (const botao of document.querySelectorAll("[data-atalho]")) {
    botao.addEventListener("click", () => {
        const hoje = new Date();
        const iso = (d) => d.toLocaleDateString("sv-SE");
        const inicio = new Date(hoje);
        if (botao.dataset.atalho === "7") inicio.setDate(hoje.getDate() - 6);
        if (botao.dataset.atalho === "mes") inicio.setDate(1);
        carregar(iso(inicio), iso(hoje));
    });
}
$("colaborador").addEventListener("change", () => {
    colaborador = $("colaborador").value;
    if (resposta) desenhar();
});
$("sair").addEventListener("click", () => mostrarEntrada());
$("busca-pessoa").addEventListener("input", () => desenharPessoas());
$("filtro-tipo").addEventListener("change", () => desenharPessoas());
$("filtro-pagamento").addEventListener("change", () => desenharPessoas());

if (sessao) carregar();
else mostrarEntrada();
