<?php
declare(strict_types=1);

/**
 * Projeto Repack - Urna Eletrônica (Produção - Conferência de Lote / Turno Consolidado)
 * Baseado estritamente em docs/DESIGN.md e docs/FSD.md (Seção 12.1 e 13.2)
 */

require_once __DIR__ . '/../../models/Produto.php';

// Processa o payload do lote vindo do POST ou da sessão
$rawPayload = $_POST['payload_lote'] ?? null;
$dadosLote = null;

if (!empty($rawPayload)) {
    $dadosLote = json_decode($rawPayload, true);
    if (!empty($dadosLote)) {
        $_SESSION['lote_producao_temp'] = $dadosLote;
    }
}

if (!$dadosLote && !empty($_SESSION['lote_producao_temp'])) {
    $dadosLote = $_SESSION['lote_producao_temp'];
}

// Fallback de retrocompatibilidade para apontamento unitário avulso se houver
if (!$dadosLote && !empty($_POST['produto_id'])) {
    $produtoId = (int)$_POST['produto_id'];
    $pacotes = (int)($_POST['pacotes_refeitos'] ?? 1);
    $prod = Produto::buscarPorId($produtoId);
    $dadosLote = [
        'turno' => 'avulso',
        'hora_inicio' => date('H:i', strtotime($_POST['data_hora_inicio'] ?? 'now')),
        'hora_fim' => date('H:i', strtotime($_POST['data_hora_fim'] ?? 'now')),
        'duracao_total_segundos' => (int)($_POST['duracao_segundos'] ?? 60),
        'itens' => [
            [
                'produto_id' => $produtoId,
                'codigo' => $prod['codigo'] ?? '',
                'nome' => $prod['nome'] ?? 'Produto',
                'embalagem' => $prod['pacote_padrao'] ?? '',
                'foto_url' => !empty($prod['foto_url']) ? (APP_URL . $prod['foto_url']) : null,
                'pacotes' => $pacotes
            ]
        ]
    ];
}

$itens = $dadosLote['itens'] ?? [];
$dataProducao = (string)($dadosLote['data_producao'] ?? date('Y-m-d'));
$dataProducaoFormatada = date('d/m/Y', strtotime($dataProducao));
$hojeStr = date('Y-m-d');
$ontemStr = date('Y-m-d', strtotime('-1 day'));
$sufixoData = ($dataProducao === $hojeStr) ? ' (Hoje)' : (($dataProducao === $ontemStr) ? ' (Ontem)' : '');

$horaInicio = $dadosLote['hora_inicio'] ?? '07:00';
$horaFim = $dadosLote['hora_fim'] ?? '12:00';
$duracaoTotalSegundos = (int)($dadosLote['duracao_total_segundos'] ?? 18000);

$totalPacotes = 0;
foreach ($itens as $it) {
    $totalPacotes += (int)($it['pacotes'] ?? 0);
}

// Formatação amigável de duração nativa PHP
$horas = (int)floor($duracaoTotalSegundos / 3600);
$minutos = (int)floor(($duracaoTotalSegundos % 3600) / 60);
$duracaoFormatada = sprintf('%dh %02dmin', $horas, $minutos);

$segPorPacote = ($totalPacotes > 0) ? (int)round($duracaoTotalSegundos / $totalPacotes) : 0;
$minMedio = (int)($segPorPacote / 60);
$segMedio = (int)($segPorPacote % 60);
$tempoMedioTexto = ($minMedio > 0 ? "{$minMedio} min " : "") . "{$segMedio} s / pct";

$pageTitle = "Produção - Conferência do Lote";
require_once __DIR__ . '/../layouts/header.php';

// Resolve o Operador do Repack selecionado (nunca usa fallback id=1 da Gestão)
$operadorIdLote = (int)($dadosLote['operador_id'] ?? ($operadorAtivoId ?: ($operadorPadrao['id'] ?? 0)));
$operadorNomeLote = (string)($dadosLote['operador_nome'] ?? ($operadorAtivoNome !== 'Selecionar Operador' ? $operadorAtivoNome : ($operadorPadrao['nome'] ?? '')));
if ($operadorIdLote > 0 && !empty($operadoresAtivos)) {
    foreach ($operadoresAtivos as $opItem) {
        if ((int)$opItem['id'] === $operadorIdLote) {
            $operadorNomeLote = (string)$opItem['nome'];
            break;
        }
    }
}
?>

<div style="text-align: center; margin-bottom: 12px;">
    <h1 style="margin: 0; font-size: 22px; line-height: 1.2; font-weight: 900; color: #0F172A;">
        CONFIRMAR PRODUÇÃO
    </h1>
    <span style="display: inline-block; font-size: 13px; font-weight: 800; color: #059669; background: #ECFDF5; border: 2px solid #10B981; padding: 3px 12px; border-radius: 9999px; margin-top: 4px;">
        CONFERÊNCIA DO LOTE / TURNO
    </span>
</div>

<!-- ============================================================= -->
<!-- CARTÃO DE RESUMO CONSOLIDADO DO LOTE                          -->
<!-- ============================================================= -->
<div class="urna-card" style="width: 100%; padding: 14px 12px; border-radius: 16px; border: 2.5px solid #0F172A; box-shadow: 0 3px 10px rgba(0, 0, 0, 0.06); background: #FFFFFF; margin-bottom: 14px;">
    
    <!-- Linha 0: Operador e Data da Produção em Destaque -->
    <div style="border-bottom: 1.5px solid #E2E8F0; padding-bottom: 10px; margin-bottom: 10px; text-align: center;">
        <div style="display: inline-flex; align-items: center; gap: 6px; background: #EFF6FF; border: 1.5px solid #93C5FD; color: #1E3A8A; padding: 4px 12px; border-radius: 9999px; font-size: 13px; font-weight: 900; margin-bottom: 8px;">
            <span>👷 OPERADOR:</span>
            <span id="displayOperadorResumo"><?= sanitize_html($operadorNomeLote !== '' ? $operadorNomeLote : 'Operador Padrão') ?></span>
        </div>
        <br>
        <span style="font-size: 13px; font-weight: 900; color: #64748B; text-transform: uppercase;">DATA DA PRODUÇÃO:</span>
        <div style="font-size: 20px; font-weight: 900; color: #0F172A; margin-top: 2px;">
            📅 <?= $dataProducaoFormatada ?> <span style="color: #059669; font-size: 15px; font-weight: 900;"><?= $sufixoData ?></span>
        </div>
    </div>

    <!-- Linha 1: Período e Duração Total -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; border-bottom: 1.5px solid #E2E8F0; padding-bottom: 10px; text-align: center;">
        <div>
            <span style="font-size: 13px; font-weight: 900; color: #64748B; text-transform: uppercase;">HORÁRIO DO LOTE:</span>
            <div style="color: #1E40AF; font-size: 18px; font-weight: 900; margin-top: 2px;">
                <?= sanitize_html($horaInicio) ?> ➔ <?= sanitize_html($horaFim) ?>
            </div>
        </div>
        <div>
            <span style="font-size: 13px; font-weight: 900; color: #64748B; text-transform: uppercase;">DURAÇÃO TOTAL:</span>
            <div style="color: #0F172A; font-size: 18px; font-weight: 900; margin-top: 2px;">
                <?= $duracaoFormatada ?>
            </div>
        </div>
    </div>

    <!-- Linha 2: Volume Total e Tempo Médio -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; padding: 10px 0; border-bottom: 1.5px solid #E2E8F0; text-align: center;">
        <div style="border-right: 1.5px solid #E2E8F0; padding-right: 4px;">
            <span style="font-size: 13px; font-weight: 900; color: #64748B; text-transform: uppercase;">TOTAL REEMBALADO:</span>
            <div style="font-size: 30px; font-weight: 900; color: #0F172A; line-height: 1.05; margin-top: 2px;">
                <span id="displayTotalReembaladoResumo"><?= $totalPacotes ?></span> <span style="font-size: 15px; color: #64748B; font-weight: 800;">pcts</span>
            </div>
        </div>
        <div>
            <span style="font-size: 13px; font-weight: 900; color: #64748B; text-transform: uppercase;">TEMPO MÉDIO:</span>
            <div style="font-size: 18px; font-weight: 900; color: #059669; line-height: 1.15; margin-top: 4px;">
                <span id="displayTempoMedioResumo"><?= $tempoMedioTexto ?></span>
            </div>
        </div>
    </div>

    <!-- Linha 3: Relação Interativa dos Itens (Com Botões +, - e Excluir) -->
    <div style="padding-top: 10px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <div style="font-size: 15px; font-weight: 900; color: #0F172A; text-transform: uppercase;">
                ITENS DO LOTE (<span id="displayContadorItens"><?= count($itens) ?></span>):
            </div>
            <span style="font-size: 12px; font-weight: 800; color: #64748B;">
                Ajuste se necessário:
            </span>
        </div>

        <div id="containerItensResumo" style="display: flex; flex-direction: column; gap: 8px; max-height: 420px; overflow-y: auto; padding-right: 2px;">
            <!-- Renderizado dinamicamente via JS com controles interativos -->
        </div>

        <div id="avisoLoteVazioResumo" style="display: none; text-align: center; padding: 18px 10px; background: #FEF2F2; border: 2px dashed #EF4444; border-radius: 14px; margin-top: 8px;">
            <div style="font-size: 16px; font-weight: 900; color: #991B1B;">
                ⚠️ Todos os itens foram removidos do lote!
            </div>
            <div style="font-size: 13px; font-weight: 700; color: #DC2626; margin-top: 2px;">
                Clique em "CORRIGIR" abaixo para adicionar novos produtos.
            </div>
        </div>
    </div>
</div>

<!-- ============================================================= -->
<!-- RODAPÉ DE DUPLA CONFIRMAÇÃO DA URNA ELETRÔNICA (66PX)        -->
<!-- ============================================================= -->
<div class="dupla-confirmacao-rodape" style="width: 100%; margin: 14px 0 0 0; gap: 10px;">
    <a href="<?= APP_URL ?>/operador/cronometro?origem=voltar" onclick="sincronizarLoteLocalStorage()" class="btn-urna btn-urna-secondary" style="min-height: 66px; font-size: 20px; font-weight: 900; border-radius: 16px; background: linear-gradient(145deg, #2563EB 0%, #1D4ED8 100%); color: #FFFFFF; border: 2.5px solid #1E40AF; box-shadow: 0 3px 10px rgba(37, 99, 235, 0.2); text-decoration: none; display: flex; align-items: center; justify-content: center; gap: 8px;">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink: 0;">
            <line x1="21" y1="12" x2="3" y2="12"></line>
            <polyline points="11 4 3 12 11 20"></polyline>
        </svg>
        <span>CORRIGIR</span>
    </a>
    <button type="button" class="btn-urna btn-urna-primary" id="btnConfirmarLote" onclick="confirmarLoteProducao()" style="min-height: 66px; font-size: 20px; font-weight: 900; border-radius: 16px;">
        CONFIRMAR
    </button>
</div>

<script>
// Array mutável e reativo de itens na tela de resumo
let itensLoteResumo = <?= json_encode($itens, JSON_UNESCAPED_UNICODE) ?>;
const operadorIdLote = <?= (int)$operadorIdLote ?>;
const operadorNomeLote = <?= json_encode($operadorNomeLote, JSON_UNESCAPED_UNICODE) ?>;
const duracaoTotalSegundos = <?= $duracaoTotalSegundos ?>;
const dataProducaoLote = '<?= sanitize_html($dataProducao) ?>';
const turnoLote = '<?= sanitize_html($dadosLote['turno'] ?? 'manha') ?>';
const horaInicioLote = '<?= sanitize_html($horaInicio) ?>';
const horaFimLote = '<?= sanitize_html($horaFim) ?>';

window.addEventListener('DOMContentLoaded', () => {
    renderizarItensResumo();
});

function renderizarItensResumo() {
    const container = document.getElementById('containerItensResumo');
    const avisoVazio = document.getElementById('avisoLoteVazioResumo');
    const btnConfirmar = document.getElementById('btnConfirmarLote');
    const displayContador = document.getElementById('displayContadorItens');

    displayContador.innerText = itensLoteResumo.length;

    if (itensLoteResumo.length === 0) {
        container.innerHTML = '';
        avisoVazio.style.display = 'block';
        btnConfirmar.disabled = true;
        btnConfirmar.style.opacity = '0.5';
        atualizarTotaisResumo();
        return;
    }

    avisoVazio.style.display = 'none';
    btnConfirmar.disabled = false;
    btnConfirmar.style.opacity = '1';

    let html = '';
    itensLoteResumo.forEach((item, index) => {
        const fotoThumb = item.foto_url 
            ? `<img src="${escapeHtml(item.foto_url)}" style="width: 48px; height: 48px; object-fit: contain; border-radius: 10px; border: 1.5px solid #CBD5E1; background: #FFF; padding: 2px; flex-shrink: 0;" alt="Foto">`
            : `<div style="width: 48px; height: 48px; border-radius: 10px; background: #E2E8F0; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0;">📦</div>`;

        html += `
            <div style="display: flex; align-items: center; justify-content: space-between; background: #F8FAFC; border: 2px solid #CBD5E1; border-radius: 14px; padding: 10px 12px; gap: 8px;">
                <div style="display: flex; align-items: center; gap: 10px; flex: 1; min-width: 0; text-align: left;">
                    ${fotoThumb}
                    <div style="flex: 1; min-width: 0;">
                        <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 2px;">
                            <span style="background: #0F172A; color: #FFFFFF; font-size: 13px; font-weight: 900; padding: 2px 6px; border-radius: 6px;">
                                SKU ${escapeHtml(item.codigo)}
                            </span>
                            <span style="font-size: 12px; color: #64748B; font-weight: 700;">
                                ${escapeHtml(item.embalagem || '')}
                            </span>
                        </div>
                        <div style="font-size: 16px; font-weight: 900; color: #0F172A; line-height: 1.2; word-break: break-word;">
                            ${escapeHtml(item.nome)}
                        </div>
                    </div>
                </div>

                <!-- Controles Interativos de Quantidade e Exclusão (+, -, ✕) -->
                <div style="display: flex; align-items: center; gap: 6px; flex-shrink: 0;">
                    <!-- Botão Menos -->
                    <button type="button" 
                            onclick="alterarPacotesResumo(${index}, -1)" 
                            style="width: 40px; height: 40px; border-radius: 12px; font-size: 24px; font-weight: 900; display: flex; align-items: center; justify-content: center; border: 2.5px solid #0F172A; background: #FFFFFF; color: #0F172A; cursor: pointer; touch-action: manipulation;" 
                            aria-label="Diminuir pacotes">
                        −
                    </button>

                    <!-- Quantidade em Destaque -->
                    <div style="min-width: 54px; height: 40px; background: #ECFDF5; border: 2px solid #10B981; border-radius: 12px; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 0 4px;">
                        <span style="font-size: 18px; font-weight: 900; color: #065F46; line-height: 1;">${item.pacotes}</span>
                        <span style="font-size: 10px; font-weight: 800; color: #059669; line-height: 1; margin-top: 1px;">pcts</span>
                    </div>

                    <!-- Botão Mais -->
                    <button type="button" 
                            onclick="alterarPacotesResumo(${index}, 1)" 
                            style="width: 40px; height: 40px; border-radius: 12px; font-size: 22px; font-weight: 900; display: flex; align-items: center; justify-content: center; border: 2.5px solid #0F172A; background: #FFFFFF; color: #0F172A; cursor: pointer; touch-action: manipulation;" 
                            aria-label="Aumentar pacotes">
                        +
                    </button>

                    <!-- Botão Excluir -->
                    <button type="button" 
                            onclick="removerItemResumo(${index})" 
                            style="width: 40px; height: 40px; border-radius: 12px; font-size: 18px; font-weight: 900; display: flex; align-items: center; justify-content: center; border: 2px solid #EF4444; background: #FEF2F2; color: #DC2626; cursor: pointer; margin-left: 2px;" 
                            aria-label="Excluir item do lote">
                        ✕
                    </button>
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
    atualizarTotaisResumo();
}

function alterarPacotesResumo(index, delta) {
    if (!itensLoteResumo[index]) return;
    const atual = parseInt(itensLoteResumo[index].pacotes, 10) || 1;
    const novo = Math.max(1, atual + delta);
    itensLoteResumo[index].pacotes = novo;

    renderizarItensResumo();
    sincronizarLoteLocalStorage();
}

function removerItemResumo(index) {
    if (!itensLoteResumo[index]) return;
    const nome = itensLoteResumo[index].nome;
    if (confirm(`Remover "${nome}" do lote?`)) {
        itensLoteResumo.splice(index, 1);
        renderizarItensResumo();
        sincronizarLoteLocalStorage();
    }
}

function atualizarTotaisResumo() {
    const totalPacotes = itensLoteResumo.reduce((acc, it) => acc + parseInt(it.pacotes, 10), 0);
    document.getElementById('displayTotalReembaladoResumo').innerText = totalPacotes;

    if (totalPacotes > 0 && duracaoTotalSegundos > 0) {
        const segPorPacote = Math.round(duracaoTotalSegundos / totalPacotes);
        const min = Math.floor(segPorPacote / 60);
        const s = segPorPacote % 60;
        let texto = '';
        if (min > 0) {
            texto += `${min} min `;
        }
        texto += `${s} s / pct`;
        document.getElementById('displayTempoMedioResumo').innerText = texto;
    } else {
        document.getElementById('displayTempoMedioResumo').innerText = '--';
    }
}

function sincronizarLoteLocalStorage() {
    try {
        const rascunho = {
            operador_id: operadorIdLote,
            operador_nome: operadorNomeLote,
            data_producao: dataProducaoLote,
            turno: turnoLote,
            hora_inicio: horaInicioLote,
            hora_fim: horaFimLote,
            itens: itensLoteResumo
        };
        localStorage.setItem('repack_lote_ativo', JSON.stringify(rascunho));
    } catch(e) {}
}

function formatarDataHoraLocal(d = new Date()) {
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

function formatarDataLocalIso(d = new Date()) {
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

async function confirmarLoteProducao() {
    if (itensLoteResumo.length === 0) {
        alert('O lote está vazio. Adicione pelo menos um produto antes de confirmar.');
        return;
    }

    const btn = document.getElementById('btnConfirmarLote');
    btn.disabled = true;
    btn.innerText = 'GRAVANDO...';

    const operadorId = operadorIdLote || parseInt(localStorage.getItem('repack_operador_id') || '0', 10) || 0;
    const dataRef = dataProducaoLote || formatarDataLocalIso(new Date());

    const horaIni = horaInicioLote;
    const horaFim = horaFimLote;

    const dataHoraInicio = `${dataRef} ${horaIni}:00`;
    let dataHoraFim = `${dataRef} ${horaFim}:00`;

    if (horaFim <= horaIni) {
        const dFim = new Date(new Date(`${dataRef}T${horaFim}:00`).getTime() + 24 * 3600 * 1000);
        const pad = (n) => String(n).padStart(2, '0');
        dataHoraFim = `${dFim.getFullYear()}-${pad(dFim.getMonth()+1)}-${pad(dFim.getDate())} ${horaFim}:00`;
    }

    const payloadItens = itensLoteResumo.map(it => ({
        produto_id: parseInt(it.produto_id, 10),
        pacotes_refeitos: parseInt(it.pacotes, 10)
    }));

    const payload = {
        operador_id: operadorId,
        usuario_id: operadorId,
        data_hora_inicio: dataHoraInicio,
        data_hora_fim: dataHoraFim,
        itens: payloadItens,
        created_at: formatarDataHoraLocal(new Date())
    };

    try {
        const response = await fetch('<?= APP_URL ?>/api/produtividade/salvar-lote', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        const data = await response.json();

        if (response.ok && data.status === 'success') {
            try { localStorage.removeItem('repack_lote_ativo'); } catch(e) {}
            try { localStorage.removeItem('repack_producao_ativa'); } catch(e) {}
            
            exibirSucessoFeedback('LOTE GRAVADO!', `${payloadItens.length} itens registrados com sucesso.`, () => {
                window.location.href = '<?= APP_URL ?>/operador';
            });
        } else {
            throw new Error(data.message || 'Falha ao salvar o lote.');
        }
    } catch (err) {
        console.warn('Falha na gravação online do lote:', err);
        if (window.RepackOffline) {
            try {
                for (const item of payloadItens) {
                    await window.RepackOffline.salvarProdutividade({
                        produto_id: item.produto_id,
                        usuario_id: operadorId,
                        data_hora_inicio: dataHoraInicio,
                        data_hora_fim: dataHoraFim,
                        pacotes_refeitos: item.pacotes_refeitos,
                        duracao_segundos: Math.max(1, Math.round(duracaoTotalSegundos / payloadItens.length)),
                        created_at: payload.created_at
                    });
                }
                try { localStorage.removeItem('repack_lote_ativo'); } catch(e) {}
                try { localStorage.removeItem('repack_producao_ativa'); } catch(e) {}
                exibirSucessoFeedback('SALVO OFFLINE!', 'O lote será sincronizado automaticamente.', () => {
                    window.location.href = '<?= APP_URL ?>/operador';
                });
                return;
            } catch(eOffline) {
                console.error('Falha no fallback offline:', eOffline);
            }
        }

        alert('Erro ao gravar lote: ' + err.message);
        btn.disabled = false;
        btn.innerText = 'CONFIRMAR';
    }
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.innerText = text || '';
    return div.innerHTML;
}
</script>

<?php require_once __DIR__ . '/../layouts/footer.php'; ?>
