<?php
declare(strict_types=1);

/**
 * Projeto Repack - Gestão de Colaboradores, Edição, Mover Setor em Lote e Controle de PINs
 * Baseado estritamente em docs/FSD.md (Seções 12.3 e 15), docs/DESIGN.md e AGENTS.md
 */

$pageTitle = 'Gestão de Colaboradores & PINs - Repack';
$rotaAtual = '/gestao/colaboradores';
require_once __DIR__ . '/../layouts/gestao_header.php';

$todosSetores = $todosSetores ?? Usuario::listarTodosSetores();

// Contagem rápida de status de PIN
$totalComPin = 0;
$totalSemPin = 0;
foreach ($colaboradores as $c) {
    if (!empty($c['tem_pin'])) {
        $totalComPin++;
    } else {
        $totalSemPin++;
    }
}
?>

<!-- Cabeçalho da Página -->
<div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <h1 class="headline-lg mb-0" style="color: var(--gestao-text); font-weight: 700;">Gestão de Colaboradores & PINs</h1>
            <span class="badge bg-secondary px-2.5 py-1" style="font-size: 13px; font-weight: 700; border-radius: 8px;">
                <?= count($colaboradores) ?> colaboradores
            </span>
        </div>
        <p class="body-md text-muted mb-0 mt-1">
            Cadastro de novos membros, alocação de setores, transferências em lote e suporte de PIN para a Lojinha.
        </p>
    </div>

    <!-- Botão de Ação: Inclusão de Novo Colaborador -->
    <div class="d-flex align-items-center gap-2 flex-shrink-0">
        <button type="button" class="btn btn-gestao btn-gestao-primary fw-bold px-3 py-2" onclick="abrirModalNovoColaborador()">
            <svg width="20" height="20" fill="currentColor" viewBox="0 0 24 24">
                <path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/>
            </svg>
            Novo Colaborador
        </button>
    </div>
</div>

<?php if (!empty($mensagemSucesso)): ?>
    <div class="alert alert-success alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert" style="border-radius: 12px; border: 1px solid #A7F3D0; background-color: #ECFDF5; color: #065F46;">
        <span class="me-2 fs-5">✅</span>
        <div class="fw-semibold"><?= sanitize_html($mensagemSucesso) ?></div>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if (!empty($mensagemErro)): ?>
    <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert" style="border-radius: 12px; border: 1px solid #FECACA; background-color: #FEF2F2; color: #991B1B;">
        <span class="me-2 fs-5">⚠️</span>
        <div class="fw-semibold"><?= sanitize_html($mensagemErro) ?></div>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- Barra de Filtros e Busca Rápida de Colaboradores -->
<div class="card-gestao p-3 mb-3" style="background: #FFFFFF;">
    <div class="row g-3 align-items-center justify-content-between">
        <div class="col-12 col-md-5">
            <div class="input-group">
                <span class="input-group-text bg-white border-end-0" style="border-color: var(--gestao-border); font-size: 15px; color: #64748B;">🔍</span>
                <input type="text" 
                       id="filtroColaborador" 
                       class="form-control border-start-0 ps-0" 
                       placeholder="Buscar por nome, matrícula ou setor..." 
                       oninput="filtrarTabelaColaboradores()"
                       style="border-color: var(--gestao-border); color: var(--gestao-text); font-size: 14px; background: #FFFFFF;">
            </div>
        </div>
        <div class="col-12 col-md-7 d-flex flex-wrap justify-content-md-end gap-1.5">
            <button type="button" class="btn btn-sm btn-outline-secondary active btn-filtro-pin" data-filtro="todos" onclick="definirFiltroPin('todos', this)" style="border-radius: 8px; font-weight: 600;">
                Todos (<?= count($colaboradores) ?>)
            </button>
            <button type="button" class="btn btn-sm btn-outline-success btn-filtro-pin" data-filtro="com_pin" onclick="definirFiltroPin('com_pin', this)" style="border-radius: 8px; font-weight: 600;">
                🔒 PIN Ativo (<?= $totalComPin ?>)
            </button>
            <button type="button" class="btn btn-sm btn-outline-warning btn-filtro-pin text-dark" data-filtro="sem_pin" onclick="definirFiltroPin('sem_pin', this)" style="border-radius: 8px; font-weight: 600;">
                ⚠️ Pendente (<?= $totalSemPin ?>)
            </button>
        </div>
    </div>
</div>

<!-- Barra de Ações em Lote: Mover Colaboradores Selecionados de Setor -->
<div id="barraAcoesEmLote" class="card-gestao p-3 mb-3 shadow-sm border-primary" style="background: #EFF6FF; border: 1.5px solid #93C5FD; display: none; border-radius: 12px;">
    <form id="formMoverSetorLote" method="POST" action="<?= APP_URL ?>/gestao/colaboradores/mover-setor" class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
        <input type="hidden" name="csrf_token" value="<?= AuthController::gerarCsrfToken() ?>">
        <input type="hidden" name="colaboradores_ids" id="inputColaboradoresIdsLote" value="">

        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-primary px-3 py-2" style="font-size: 13px; font-weight: 700; border-radius: 8px;">
                📋 <span id="contadorSelecionados">0</span> colaboradores selecionados
            </span>
            <span class="text-muted small d-none d-lg-inline">Escolha o setor para transferir o grupo selecionado:</span>
        </div>

        <div class="d-flex align-items-center gap-2 flex-wrap">
            <select name="novo_setor" id="selectNovoSetorLote" class="form-select form-select-sm fw-semibold" style="width: auto; min-width: 200px; border-color: #60A5FA; height: 38px;" onchange="toggleNovoSetorLote(this.value)" required>
                <option value="">-- Mover para Setor... --</option>
                <?php foreach ($todosSetores as $st): ?>
                    <option value="<?= sanitize_html($st) ?>"><?= sanitize_html($st) ?></option>
                <?php endforeach; ?>
                <option value="__novo__">➕ Cadastrar Novo Setor...</option>
            </select>

            <input type="text" 
                   name="novo_setor_digitado" 
                   id="inputNovoSetorDigitadoLote" 
                   class="form-control form-control-sm" 
                   placeholder="Nome do novo setor..." 
                   style="width: 180px; display: none; height: 38px; border-color: #60A5FA;">

            <button type="submit" class="btn btn-sm btn-primary fw-bold px-3 py-2" style="height: 38px; border-radius: 8px;">
                🔄 Aplicar Mudança
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary px-3 py-2" onclick="desmarcarTodosColaboradores()" style="height: 38px; border-radius: 8px;">
                Limpar
            </button>
        </div>
    </form>
</div>

<!-- Tabela Oficial de Colaboradores no Padrão Gestão -->
<div class="card-gestao p-0" style="overflow: hidden; border: 1px solid var(--gestao-border); border-radius: 14px; background: #FFFFFF;">
    <div class="table-responsive">
        <table class="table table-hover table-gestao mb-0 align-middle" id="tabelaColaboradores">
            <thead>
                <tr style="background: #F8FAFC; border-bottom: 2px solid var(--gestao-border); color: #475569; font-size: 12.5px; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px;">
                    <th class="py-3 px-3 text-center" style="width: 45px;">
                        <input type="checkbox" id="checkTodosColaboradores" class="form-check-input" onchange="alternarTodosCheckboxes(this.checked)" title="Selecionar Todos">
                    </th>
                    <th class="py-3 px-3" style="width: 130px;">Matrícula</th>
                    <th class="py-3 px-3">Nome do Colaborador</th>
                    <th class="py-3 px-3">Setor</th>
                    <th class="py-3 px-3">Perfil</th>
                    <th class="py-3 px-3 text-center">Acesso Lojinha</th>
                    <th class="py-3 px-3 text-center">Status do PIN</th>
                    <th class="py-3 px-3 text-end" style="width: 210px;">Ações</th>
                </tr>
            </thead>
            <tbody style="font-size: 14.5px;">
                <?php if (empty($colaboradores)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-5 text-muted">
                            Nenhum colaborador localizado no cadastro.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($colaboradores as $c): 
                        $temPin = !empty($c['tem_pin']);
                        $isMaster = ($c['tipo_acesso_lojinha'] ?? 'comum') === 'master';
                        $perfilFormatado = mb_strtolower(trim((string)$c['perfil']), 'UTF-8');
                        $termoBusca = mb_strtolower($c['matricula'] . ' ' . $c['nome'] . ' ' . $c['setor'] . ' ' . $c['perfil'] . ($isMaster ? ' master' : ''), 'UTF-8');
                    ?>
                        <tr class="linha-colaborador" 
                            id="linha-colab-<?= (int)$c['id'] ?>"
                            data-tem-pin="<?= $temPin ? '1' : '0' ?>"
                            data-termo="<?= sanitize_html($termoBusca) ?>"
                            style="border-bottom: 1px solid #E2E8F0; <?= empty($c['ativo']) ? 'opacity: 0.55; background: #F8FAFC;' : '' ?>">
                            
                            <!-- Checkbox de Seleção -->
                            <td class="px-3 text-center">
                                <input type="checkbox" 
                                       class="form-check-input check-colaborador" 
                                       value="<?= (int)$c['id'] ?>" 
                                       onchange="atualizarBarraAcoesEmLote()">
                            </td>

                            <!-- Matrícula -->
                            <td class="px-3">
                                <span class="badge" style="background: #F1F5F9; color: #0F172A; border: 1.5px solid #CBD5E1; font-size: 13px; font-weight: 700; font-family: monospace; letter-spacing: 0.5px; padding: 6px 10px; border-radius: 6px;">
                                    <?= sanitize_html($c['matricula']) ?>
                                </span>
                            </td>

                            <!-- Nome -->
                            <td class="px-3">
                                <div class="d-flex align-items-center gap-1.5">
                                    <span class="fw-bold" style="color: #0F172A; font-size: 14.5px;">
                                        <?= sanitize_html($c['nome']) ?>
                                    </span>
                                    <?php if (empty($c['ativo'])): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle small px-1.5 py-0.5" style="font-size: 10.5px;">Inativo</span>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <!-- Setor -->
                            <td class="px-3">
                                <span class="badge" style="background: #F3F4F6; color: #1E293B; border: 1px solid #E5E7EB; font-size: 12.5px; font-weight: 600; padding: 5px 10px; border-radius: 6px;">
                                    <?= sanitize_html($c['setor']) ?>
                                </span>
                            </td>

                            <!-- Perfil -->
                            <td class="px-3">
                                <?php if ($perfilFormatado === 'gestao'): ?>
                                    <span class="badge" style="background: #EEF2FF; color: #4338CA; border: 1px solid #C7D2FE; font-weight: 700; font-size: 12px; padding: 5px 9px; border-radius: 6px;">
                                        🛡️ Gestão
                                    </span>
                                <?php elseif ($perfilFormatado === 'operador'): ?>
                                    <span class="badge" style="background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; font-weight: 700; font-size: 12px; padding: 5px 9px; border-radius: 6px;">
                                        ⚡ Operador
                                    </span>
                                <?php else: ?>
                                    <span class="badge" style="background: #F8FAFC; color: #475569; border: 1px solid #CBD5E1; font-weight: 600; font-size: 12px; padding: 5px 9px; border-radius: 6px;">
                                        👤 Colaborador
                                    </span>
                                <?php endif; ?>
                            </td>

                            <!-- Tipo de Acesso à Lojinha -->
                            <td class="px-3 text-center">
                                <?php if ($isMaster): ?>
                                    <span class="badge" style="background: #FEF3C7; color: #92400E; border: 1px solid #F59E0B; font-size: 12px; font-weight: 800; padding: 4px 8px; border-radius: 6px;">
                                        👑 Master
                                    </span>
                                <?php else: ?>
                                    <span class="badge" style="background: #F1F5F9; color: #475569; border: 1px solid #E2E8F0; font-size: 11.5px; font-weight: 600; padding: 4px 8px; border-radius: 6px;">
                                        Comum
                                    </span>
                                <?php endif; ?>
                            </td>

                            <!-- Status do PIN -->
                            <td class="px-3 text-center">
                                <?php if ($temPin): ?>
                                    <span class="badge d-inline-flex align-items-center gap-1" style="background: #DCFCE7; color: #15803D; border: 1px solid #86EFAC; font-size: 12px; font-weight: 700; padding: 5px 10px; border-radius: 8px;">
                                        <span>🔒</span> Ativo
                                    </span>
                                <?php else: ?>
                                    <span class="badge d-inline-flex align-items-center gap-1" style="background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; font-size: 12px; font-weight: 700; padding: 5px 10px; border-radius: 8px;">
                                        <span>⚠️</span> Pendente
                                    </span>
                                <?php endif; ?>
                            </td>

                            <!-- Ações -->
                            <td class="px-3 text-end">
                                <div class="d-inline-flex align-items-center gap-1">
                                    <!-- Botão Editar Informações do Colaborador -->
                                    <button type="button" 
                                            class="btn btn-sm btn-outline-primary fw-bold d-inline-flex align-items-center gap-1" 
                                            onclick='abrirModalEditarColaborador(<?= json_encode([
                                                'id' => (int)$c['id'],
                                                'matricula' => $c['matricula'],
                                                'nome' => $c['nome'],
                                                'setor' => $c['setor'],
                                                'perfil' => $c['perfil'],
                                                'tipo_acesso_lojinha' => $c['tipo_acesso_lojinha'],
                                                'ativo' => (int)$c['ativo']
                                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                            style="border-radius: 8px; font-size: 12.5px; padding: 5px 10px;"
                                            title="Editar informações do colaborador">
                                        <span>✏️</span> Editar
                                    </button>

                                    <!-- Botão Reset de PIN (Se tiver PIN cadastrado) -->
                                    <?php if ($temPin): ?>
                                        <button type="button" 
                                                class="btn btn-sm btn-reset-pin fw-bold d-inline-flex align-items-center gap-1" 
                                                onclick="abrirModalResetPin(<?= (int)$c['id'] ?>, '<?= sanitize_html(addslashes($c['nome'])) ?>', '<?= sanitize_html(addslashes($c['matricula'])) ?>')"
                                                style="background: #FFFBEB; color: #B45309; border: 1.5px solid #F59E0B; border-radius: 8px; font-size: 12.5px; padding: 5px 10px;"
                                                title="Resetar PIN de compras">
                                            <span>🔄</span> Reset
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL DE CADASTRO E EDIÇÃO DE COLABORADOR (NOVO / EDITAR)         -->
<!-- ================================================================= -->
<div class="modal fade" id="modalColaborador" tabindex="-1" aria-labelledby="modalColaboradorLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="border-radius: 16px; border: none; box-shadow: 0 10px 25px rgba(0,0,0,0.15); background: #FFFFFF;">
            <div class="modal-header" style="border-bottom: 1px solid var(--gestao-border); padding: 20px 24px;">
                <h5 class="modal-title headline-lg d-flex align-items-center gap-2 mb-0" id="modalColaboradorLabel" style="font-size: 19px; color: #0F172A;">
                    <span id="iconeModalColab" style="font-size: 20px;">👤</span> 
                    <span id="tituloModalColab">Novo Colaborador</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            
            <form method="POST" action="<?= APP_URL ?>/gestao/colaboradores/salvar" id="formColaborador">
                <input type="hidden" name="csrf_token" value="<?= AuthController::gerarCsrfToken() ?>">
                <input type="hidden" name="id" id="colab_id" value="0">

                <div class="modal-body" style="padding: 24px;">
                    <div id="alertaModalColab" class="alert alert-danger d-none mb-3 py-2 px-3 small" style="border-radius: 8px;"></div>
                    <div class="row g-3">
                        <!-- Matrícula -->
                        <div class="col-12 col-md-4">
                            <label for="colab_matricula" class="form-label fw-bold small text-uppercase" style="color: #475569;">Matrícula *</label>
                            <input type="text" 
                                   class="form-control text-uppercase font-monospace fw-bold" 
                                   id="colab_matricula" 
                                   name="matricula" 
                                   required 
                                   placeholder="Ex: COLAB25 ou OP05" 
                                   style="height: 46px; border-color: var(--gestao-border);">
                            <div class="form-text small">Identificador único do colaborador.</div>
                        </div>

                        <!-- Nome Completo -->
                        <div class="col-12 col-md-8">
                            <label for="colab_nome" class="form-label fw-bold small text-uppercase" style="color: #475569;">Nome Completo *</label>
                            <input type="text" 
                                   class="form-control fw-semibold" 
                                   id="colab_nome" 
                                   name="nome" 
                                   required 
                                   placeholder="Ex: Carlos Eduardo de Oliveira" 
                                   style="height: 46px; border-color: var(--gestao-border);">
                        </div>

                        <!-- Setor de Atuação -->
                        <div class="col-12 col-md-6">
                            <label for="colab_setor" class="form-label fw-bold small text-uppercase" style="color: #475569;">Setor / Departamento *</label>
                            <select class="form-select fw-semibold" id="colab_setor" name="setor" onchange="toggleNovoSetorModal(this.value)" style="height: 46px; border-color: var(--gestao-border);" required>
                                <option value="">-- Selecione o Setor --</option>
                                <?php foreach ($todosSetores as $st): ?>
                                    <option value="<?= sanitize_html($st) ?>"><?= sanitize_html($st) ?></option>
                                <?php endforeach; ?>
                                <option value="__novo__">➕ Cadastrar Novo Setor...</option>
                            </select>

                            <!-- Campo Condicional para cadastrar novo setor digitado -->
                            <div id="divNovoSetorModal" class="mt-2" style="display: none;">
                                <input type="text" 
                                       class="form-control" 
                                       id="colab_novo_setor_digitado" 
                                       name="novo_setor_digitado" 
                                       placeholder="Digite o nome do novo setor...">
                            </div>
                        </div>

                        <!-- Perfil no Sistema -->
                        <div class="col-12 col-md-6">
                            <label for="colab_perfil" class="form-label fw-bold small text-uppercase" style="color: #475569;">Perfil de Acesso *</label>
                            <select class="form-select fw-semibold" id="colab_perfil" name="perfil" style="height: 46px; border-color: var(--gestao-border);" required>
                                <option value="colaborador">👤 Colaborador (Comprador na Lojinha)</option>
                                <option value="operador">⚡ Operador (Bancada de Repack / Registro de B.O.)</option>
                                <option value="gestao">🛡️ Gestão (Coordenação / Painel Administrativo)</option>
                            </select>
                        </div>

                        <!-- Tipo de Acesso à Lojinha -->
                        <div class="col-12 col-md-6">
                            <label for="colab_tipo_acesso" class="form-label fw-bold small text-uppercase" style="color: #475569;">Regra de Acesso à Lojinha *</label>
                            <select class="form-select fw-semibold" id="colab_tipo_acesso" name="tipo_acesso_lojinha" style="height: 46px; border-color: var(--gestao-border);" required>
                                <option value="comum">Comum (Reserva sujeita ao timer padrão do Lote)</option>
                                <option value="master">👑 Master (Reserva contínua sem contagem regressiva)</option>
                            </select>
                        </div>

                        <!-- Status Ativo / Inativo -->
                        <div class="col-12 col-md-6">
                            <label for="colab_ativo" class="form-label fw-bold small text-uppercase" style="color: #475569;">Situação Cadastral *</label>
                            <select class="form-select fw-semibold" id="colab_ativo" name="ativo" style="height: 46px; border-color: var(--gestao-border);" required>
                                <option value="1">🟢 Colaborador Ativo</option>
                                <option value="0">🔴 Inativo (Acesso bloqueado)</option>
                            </select>
                        </div>

                        <!-- PIN Opcional -->
                        <div class="col-12 col-md-6">
                            <label for="colab_pin" class="form-label fw-bold small text-uppercase" style="color: #475569;">Definir PIN de 4 Dígitos (Opcional)</label>
                            <input type="password" 
                                   class="form-control text-center font-monospace fs-5" 
                                   id="colab_pin" 
                                   name="pin" 
                                   maxlength="4" 
                                   inputmode="numeric" 
                                   pattern="\d{4}" 
                                   placeholder="••••" 
                                   style="height: 46px; border-color: var(--gestao-border); letter-spacing: 4px;">
                            <div class="form-text small">Deixe em branco para que o colaborador crie o PIN em seu primeiro acesso.</div>
                        </div>

                        <!-- Senha Web (para perfil Gestão ou Operador) -->
                        <div class="col-12 col-md-6">
                            <label for="colab_senha" class="form-label fw-bold small text-uppercase" style="color: #475569;">Senha Web (Operador / Gestão)</label>
                            <input type="password" 
                                   class="form-control" 
                                   id="colab_senha" 
                                   name="senha" 
                                   placeholder="Mínimo 4 caracteres (opcional)" 
                                   style="height: 46px; border-color: var(--gestao-border);">
                            <div class="form-text small">Preencha apenas caso o usuário precise logar na gestão ou bancada.</div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer" style="border-top: 1px solid var(--gestao-border); padding: 16px 24px;">
                    <button type="button" class="btn btn-secondary px-4 py-2 fw-bold" data-bs-dismiss="modal" style="border-radius: 8px;">
                        Cancelar
                    </button>
                    <button type="submit" class="btn btn-gestao btn-gestao-primary px-4 py-2 fw-bold" style="border-radius: 8px;">
                        Salvar Colaborador
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL DE RESET DE PIN                                             -->
<!-- ================================================================= -->
<div class="modal fade" id="modalConfirmarResetPin" tabindex="-1" aria-labelledby="modalResetLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 16px; border: none; box-shadow: 0 10px 25px rgba(0,0,0,0.15); background: #FFFFFF;">
            <div class="modal-header" style="border-bottom: 1px solid var(--gestao-border); padding: 20px 24px;">
                <h5 class="modal-title headline-lg d-flex align-items-center gap-2 mb-0" id="modalResetLabel" style="font-size: 19px; color: #0F172A;">
                    <span style="color: #D97706;">🔄</span> Confirmar Redefinição de PIN
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body" style="padding: 24px;">
                <p class="mb-3" style="font-size: 15px; color: #334155;">
                    Tem certeza de que deseja resetar o PIN do colaborador abaixo?
                </p>
                <div class="p-3 rounded-3 mb-3" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                    <div class="fw-bold fs-5" id="resetModalNome" style="color: #0F172A;">-</div>
                    <div class="text-muted small mt-1">
                        Matrícula: <span class="fw-bold" id="resetModalMatricula" style="color: #2563EB; font-family: monospace;">-</span>
                    </div>
                </div>
                <div id="alertaModalResetPin" class="alert alert-danger d-none mb-3 py-2 px-3 small" style="border-radius: 8px;"></div>
                <div class="alert alert-info py-2.5 px-3 small mb-0 d-flex align-items-start gap-2" style="background: #EFF6FF; border: 1px solid #BFDBFE; color: #1E40AF; border-radius: 10px;">
                    <span class="fs-5 lh-1">ℹ️</span>
                    <div>
                        O PIN de 4 dígitos atual será removido com segurança. O colaborador poderá <strong>cadastrar uma nova senha de 4 dígitos</strong> imediatamente em seu próximo acesso à Lojinha.
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="border-top: 1px solid var(--gestao-border); padding: 16px 24px;">
                <form method="POST" action="<?= APP_URL ?>/gestao/colaboradores/reset-pin" id="formResetPin" class="w-100 d-flex gap-2">
                    <input type="hidden" name="csrf_token" value="<?= AuthController::gerarCsrfToken() ?>">
                    <input type="hidden" name="usuario_id" id="resetModalUsuarioId" value="0">

                    <button type="button" class="btn btn-secondary flex-fill fw-bold py-2.5" data-bs-dismiss="modal" style="border-radius: 10px;">
                        Cancelar
                    </button>
                    <button type="submit" class="btn btn-warning flex-fill fw-bold py-2.5 text-dark" style="border-radius: 10px; background-color: #F59E0B; border: none;">
                        Confirmar Reset
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<style>
/* Efeito Hover no Botão de Reset de PIN */
.btn-reset-pin:hover {
    background-color: #F59E0B !important;
    color: #FFFFFF !important;
    border-color: #D97706 !important;
    box-shadow: 0 2px 6px rgba(245, 158, 11, 0.4);
}
</style>

<script>
let filtroPinAtual = 'todos';

// Filtro por Status do PIN
function definirFiltroPin(tipo, btn) {
    filtroPinAtual = tipo;
    document.querySelectorAll('.btn-filtro-pin').forEach(b => {
        b.classList.remove('active');
        if (b.dataset.filtro === 'todos') {
            b.classList.remove('btn-secondary');
            b.classList.add('btn-outline-secondary');
        }
    });
    btn.classList.add('active');
    filtrarTabelaColaboradores();
}

// Busca e Filtros Combinados na Tabela
function filtrarTabelaColaboradores() {
    const termo = (document.getElementById('filtroColaborador').value || '').toLowerCase().trim();
    const linhas = document.querySelectorAll('.linha-colaborador');

    linhas.forEach(linha => {
        const texto = linha.getAttribute('data-termo') || '';
        const temPin = linha.getAttribute('data-tem-pin') === '1';

        const atendeTermo = !termo || texto.includes(termo);
        let atendeFiltro = true;

        if (filtroPinAtual === 'com_pin') {
            atendeFiltro = temPin;
        } else if (filtroPinAtual === 'sem_pin') {
            atendeFiltro = !temPin;
        }

        linha.style.display = (atendeTermo && atendeFiltro) ? '' : 'none';
    });
}

// ----------------------------------------------------------------------
// GESTÃO DE SELEÇÃO E AÇÕES EM LOTE (MOVER SETOR)
// ----------------------------------------------------------------------
function alternarTodosCheckboxes(marcar) {
    const checkboxes = document.querySelectorAll('.check-colaborador');
    checkboxes.forEach(cb => {
        const tr = cb.closest('tr');
        if (tr && tr.style.display !== 'none') {
            cb.checked = marcar;
        }
    });
    atualizarBarraAcoesEmLote();
}

function desmarcarTodosColaboradores() {
    const checkMaster = document.getElementById('checkTodosColaboradores');
    if (checkMaster) checkMaster.checked = false;
    alternarTodosCheckboxes(false);
}

function atualizarBarraAcoesEmLote() {
    const marcados = Array.from(document.querySelectorAll('.check-colaborador:checked')).map(cb => cb.value);
    const barra = document.getElementById('barraAcoesEmLote');
    const contador = document.getElementById('contadorSelecionados');
    const inputIds = document.getElementById('inputColaboradoresIdsLote');

    if (marcados.length > 0) {
        contador.textContent = marcados.length;
        inputIds.value = marcados.join(',');
        barra.style.display = 'block';
    } else {
        barra.style.display = 'none';
        inputIds.value = '';
    }
}

function toggleNovoSetorLote(valor) {
    const input = document.getElementById('inputNovoSetorDigitadoLote');
    if (valor === '__novo__') {
        input.style.display = 'inline-block';
        input.required = true;
        input.focus();
    } else {
        input.style.display = 'none';
        input.required = false;
    }
}

// Validação do Form de Mover Setor em Lote
document.getElementById('formMoverSetorLote').addEventListener('submit', function(e) {
    const inputIds = document.getElementById('inputColaboradoresIdsLote').value;
    const selectSetor = document.getElementById('selectNovoSetorLote').value;
    const inputNovo = document.getElementById('inputNovoSetorDigitadoLote').value.trim();

    if (!inputIds) {
        e.preventDefault();
        alert('Selecione ao menos um colaborador na tabela.');
        return;
    }

    const setorDestino = selectSetor === '__novo__' ? inputNovo : selectSetor;
    if (!setorDestino) {
        e.preventDefault();
        alert('Informe o setor de destino.');
        return;
    }

    const qtd = inputIds.split(',').length;
    if (!confirm(`Confirma a transferência de ${qtd} colaborador(es) para o setor "${setorDestino}"?`)) {
        e.preventDefault();
    }
});

// ----------------------------------------------------------------------
// MODAL DE NOVO E EDIÇÃO DE COLABORADOR
// ----------------------------------------------------------------------
function toggleNovoSetorModal(valor) {
    const div = document.getElementById('divNovoSetorModal');
    const input = document.getElementById('colab_novo_setor_digitado');
    if (valor === '__novo__') {
        div.style.display = 'block';
        input.required = true;
        input.focus();
    } else {
        div.style.display = 'none';
        input.required = false;
    }
}

function abrirModalNovoColaborador() {
    const alerta = document.getElementById('alertaModalColab');
    if (alerta) alerta.classList.add('d-none');
    const btnSubmit = document.querySelector('#formColaborador button[type="submit"]');
    if (btnSubmit) {
        btnSubmit.disabled = false;
        btnSubmit.innerHTML = 'Salvar Colaborador';
    }

    document.getElementById('colab_id').value = '0';
    document.getElementById('tituloModalColab').textContent = 'Novo Colaborador';
    document.getElementById('iconeModalColab').textContent = '👤';
    document.getElementById('colab_matricula').value = '';
    document.getElementById('colab_nome').value = '';
    document.getElementById('colab_setor').value = '';
    document.getElementById('colab_perfil').value = 'colaborador';
    document.getElementById('colab_tipo_acesso').value = 'comum';
    document.getElementById('colab_ativo').value = '1';
    document.getElementById('colab_pin').value = '';
    document.getElementById('colab_senha').value = '';
    toggleNovoSetorModal('');

    const modal = new bootstrap.Modal(document.getElementById('modalColaborador'));
    modal.show();
}

function abrirModalEditarColaborador(dados) {
    const alerta = document.getElementById('alertaModalColab');
    if (alerta) alerta.classList.add('d-none');
    const btnSubmit = document.querySelector('#formColaborador button[type="submit"]');
    if (btnSubmit) {
        btnSubmit.disabled = false;
        btnSubmit.innerHTML = 'Salvar Colaborador';
    }

    document.getElementById('colab_id').value = dados.id;
    document.getElementById('tituloModalColab').textContent = 'Editar Colaborador: ' + dados.nome;
    document.getElementById('iconeModalColab').textContent = '✏️';
    document.getElementById('colab_matricula').value = dados.matricula;
    document.getElementById('colab_nome').value = dados.nome;
    
    // Setor
    const selectSetor = document.getElementById('colab_setor');
    let achouSetor = false;
    for (let i = 0; i < selectSetor.options.length; i++) {
        if (selectSetor.options[i].value === dados.setor) {
            selectSetor.selectedIndex = i;
            achouSetor = true;
            break;
        }
    }
    if (!achouSetor) {
        selectSetor.value = '__novo__';
        document.getElementById('colab_novo_setor_digitado').value = dados.setor;
        toggleNovoSetorModal('__novo__');
    } else {
        toggleNovoSetorModal(dados.setor);
    }

    document.getElementById('colab_perfil').value = dados.perfil || 'colaborador';
    document.getElementById('colab_tipo_acesso').value = dados.tipo_acesso_lojinha || 'comum';
    document.getElementById('colab_ativo').value = dados.ativo !== undefined ? String(dados.ativo) : '1';
    document.getElementById('colab_pin').value = '';
    document.getElementById('colab_senha').value = '';

    const modal = new bootstrap.Modal(document.getElementById('modalColaborador'));
    modal.show();
}

// ----------------------------------------------------------------------
// MODAL DE RESET DE PIN
// ----------------------------------------------------------------------
function abrirModalResetPin(id, nome, matricula) {
    const alerta = document.getElementById('alertaModalResetPin');
    if (alerta) alerta.classList.add('d-none');
    const btnSubmit = document.querySelector('#formResetPin button[type="submit"]');
    if (btnSubmit) {
        btnSubmit.disabled = false;
        btnSubmit.innerHTML = 'Confirmar Reset';
    }

    document.getElementById('resetModalUsuarioId').value = id;
    document.getElementById('resetModalNome').textContent = nome;
    document.getElementById('resetModalMatricula').textContent = matricula;

    const modal = new bootstrap.Modal(document.getElementById('modalConfirmarResetPin'));
    modal.show();
}

// ----------------------------------------------------------------------
// SUBMISSÃO ASSÍNCRONA E RESILIENTE (BLINDAGEM CONTRA FALHAS OFFLINE)
// ----------------------------------------------------------------------
document.getElementById('formColaborador').addEventListener('submit', async function(e) {
    e.preventDefault();
    const btnSubmit = this.querySelector('button[type="submit"]');
    const textoOriginal = btnSubmit.innerHTML;
    const alerta = document.getElementById('alertaModalColab');
    alerta.classList.add('d-none');
    alerta.textContent = '';

    btnSubmit.disabled = true;
    btnSubmit.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Salvando...';

    try {
        const formData = new FormData(this);
        const resp = await fetch(this.action, {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            body: formData
        });

        const contentType = resp.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
            const data = await resp.json();
            if (resp.ok && (data.sucesso || data.status === 'success')) {
                btnSubmit.innerHTML = '✅ Salvo com Sucesso!';
                setTimeout(() => {
                    window.location.reload();
                }, 350);
                return;
            } else {
                throw new Error(data.mensagem || 'Falha ao salvar colaborador.');
            }
        }

        if (resp.redirected) {
            window.location.href = resp.url;
            return;
        }

        window.location.reload();
    } catch (err) {
        console.error('Erro ao salvar colaborador:', err);
        let msg = err.message || 'Erro de comunicação ao salvar colaborador. Verifique sua conexão e tente novamente.';
        if (!navigator.onLine || err.name === 'TypeError' || msg.includes('Failed to fetch') || msg.includes('NetworkError') || msg.includes('Load failed')) {
            msg = '📡 Conexão instável ou sem internet no momento. Seus dados continuam preenchidos no formulário! Aguarde o sinal restabelecer e clique em "Salvar Colaborador" novamente.';
        }
        alerta.textContent = msg;
        alerta.classList.remove('d-none');
        btnSubmit.disabled = false;
        btnSubmit.innerHTML = textoOriginal;
    }
});

document.getElementById('formResetPin').addEventListener('submit', async function(e) {
    e.preventDefault();
    const btnSubmit = this.querySelector('button[type="submit"]');
    const textoOriginal = btnSubmit.innerHTML;
    const alerta = document.getElementById('alertaModalResetPin');
    alerta.classList.add('d-none');
    alerta.textContent = '';

    btnSubmit.disabled = true;
    btnSubmit.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Resetando...';

    try {
        const formData = new FormData(this);
        const resp = await fetch(this.action, {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            body: formData
        });

        const contentType = resp.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
            const data = await resp.json();
            if (resp.ok && (data.sucesso || data.status === 'success')) {
                btnSubmit.innerHTML = '✅ PIN Resetado!';
                setTimeout(() => {
                    window.location.reload();
                }, 350);
                return;
            } else {
                throw new Error(data.mensagem || 'Falha ao resetar PIN.');
            }
        }

        if (resp.redirected) {
            window.location.href = resp.url;
            return;
        }

        window.location.reload();
    } catch (err) {
        console.error('Erro ao resetar PIN:', err);
        let msg = err.message || 'Erro de comunicação ao resetar PIN. Tente novamente.';
        if (!navigator.onLine || err.name === 'TypeError' || msg.includes('Failed to fetch') || msg.includes('NetworkError') || msg.includes('Load failed')) {
            msg = '📡 Conexão instável ou sem internet. Aguarde o sinal restabelecer e clique em "Confirmar Reset" novamente.';
        }
        alerta.textContent = msg;
        alerta.classList.remove('d-none');
        btnSubmit.disabled = false;
        btnSubmit.innerHTML = textoOriginal;
    }
});
</script>

<?php require_once __DIR__ . '/../layouts/gestao_footer.php'; ?>
