<?php
declare(strict_types=1);

/**
 * Projeto Repack - Gestão de Colaboradores e Controle de PIN de Compras
 * Baseado estritamente em docs/FSD.md (Seções 12.3 e 15), docs/DESIGN.md e AGENTS.md
 */

$pageTitle = 'Gestão de Colaboradores & PINs - Repack';
$rotaAtual = '/gestao/colaboradores';
require_once __DIR__ . '/../layouts/gestao_header.php';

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

<div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2">
            <h1 class="headline-lg mb-0" style="color: var(--gestao-text); font-weight: 700;">Gestão de Colaboradores & PINs</h1>
            <span class="badge bg-secondary px-2.5 py-1" style="font-size: 13px; font-weight: 700; border-radius: 8px;">
                <?= count($colaboradores) ?> colaboradores
            </span>
        </div>
        <p class="body-md text-muted mb-0 mt-1">
            Controle de acesso à Lojinha dos Colaboradores e suporte operacional para redefinição de PIN de 4 dígitos.
        </p>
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
<div class="card-gestao p-3 mb-4" style="background: #FFFFFF;">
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

<!-- Tabela Oficial de Colaboradores no Padrão Gestão -->
<div class="card-gestao p-0" style="overflow: hidden; border: 1px solid var(--gestao-border); border-radius: 14px; background: #FFFFFF;">
    <div class="table-responsive">
        <table class="table table-hover table-gestao mb-0 align-middle" id="tabelaColaboradores">
            <thead>
                <tr style="background: #F8FAFC; border-bottom: 2px solid var(--gestao-border); color: #475569; font-size: 12.5px; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px;">
                    <th class="py-3 px-3" style="width: 140px;">Matrícula</th>
                    <th class="py-3 px-3">Nome do Colaborador</th>
                    <th class="py-3 px-3">Setor</th>
                    <th class="py-3 px-3">Perfil de Acesso</th>
                    <th class="py-3 px-3 text-center">Status do PIN</th>
                    <th class="py-3 px-3 text-end" style="width: 180px;">Ações de Suporte</th>
                </tr>
            </thead>
            <tbody style="font-size: 14.5px;">
                <?php if (empty($colaboradores)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-5 text-muted">
                            Nenhum colaborador localizado no cadastro.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($colaboradores as $c): 
                        $temPin = !empty($c['tem_pin']);
                        $perfilFormatado = mb_strtolower(trim((string)$c['perfil']), 'UTF-8');
                        $termoBusca = mb_strtolower($c['matricula'] . ' ' . $c['nome'] . ' ' . $c['setor'] . ' ' . $c['perfil'], 'UTF-8');
                    ?>
                        <tr class="linha-colaborador" 
                            data-tem-pin="<?= $temPin ? '1' : '0' ?>"
                            data-termo="<?= sanitize_html($termoBusca) ?>"
                            style="border-bottom: 1px solid #E2E8F0;">
                            
                            <!-- Matrícula -->
                            <td class="px-3">
                                <span class="badge" style="background: #F1F5F9; color: #0F172A; border: 1.5px solid #CBD5E1; font-size: 13px; font-weight: 700; font-family: monospace; letter-spacing: 0.5px; padding: 6px 10px; border-radius: 6px;">
                                    <?= sanitize_html($c['matricula']) ?>
                                </span>
                            </td>

                            <!-- Nome -->
                            <td class="px-3">
                                <span class="fw-bold" style="color: #0F172A; font-size: 14.5px;">
                                    <?= sanitize_html($c['nome']) ?>
                                </span>
                            </td>

                            <!-- Setor -->
                            <td class="px-3">
                                <span class="badge" style="background: #F3F4F6; color: #1E293B; border: 1px solid #E5E7EB; font-size: 12px; font-weight: 600; padding: 5px 10px; border-radius: 6px;">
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

                            <!-- Status do PIN -->
                            <td class="px-3 text-center">
                                <?php if ($temPin): ?>
                                    <span class="badge d-inline-flex align-items-center gap-1" style="background: #DCFCE7; color: #15803D; border: 1px solid #86EFAC; font-size: 12.5px; font-weight: 700; padding: 6px 12px; border-radius: 8px;">
                                        <span>🔒</span> PIN Ativo
                                    </span>
                                <?php else: ?>
                                    <span class="badge d-inline-flex align-items-center gap-1" style="background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; font-size: 12.5px; font-weight: 700; padding: 6px 12px; border-radius: 8px;">
                                        <span>⚠️</span> Pendente de Cadastro
                                    </span>
                                <?php endif; ?>
                            </td>

                            <!-- Ações -->
                            <td class="px-3 text-end">
                                <?php if ($temPin): ?>
                                    <button type="button" 
                                            class="btn btn-sm btn-reset-pin fw-bold d-inline-flex align-items-center gap-1" 
                                            onclick="abrirModalResetPin(<?= (int)$c['id'] ?>, '<?= sanitize_html(addslashes($c['nome'])) ?>', '<?= sanitize_html(addslashes($c['matricula'])) ?>')"
                                            style="background: #FFFBEB; color: #B45309; border: 1.5px solid #F59E0B; border-radius: 8px; font-size: 13px; padding: 6px 14px; transition: all 0.15s ease;">
                                        <span>🔄</span> Resetar PIN
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted small fst-italic" style="color: #64748B !important;">
                                        Criação no 1º acesso
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal Oficial de Confirmação de Reset de PIN -->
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
                <div class="alert alert-info py-2.5 px-3 small mb-0 d-flex align-items-start gap-2" style="background: #EFF6FF; border: 1px solid #BFDBFE; color: #1E40AF; border-radius: 10px;">
                    <span class="fs-5 lh-1">ℹ️</span>
                    <div>
                        O PIN de 4 dígitos atual será removido com segurança. O colaborador poderá <strong>cadastrar uma nova senha de 4 dígitos</strong> imediatamente em seu próximo acesso à Lojinha.
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="border-top: 1px solid var(--gestao-border); padding: 16px 24px;">
                <form method="POST" action="<?= APP_URL ?>/gestao/colaboradores/reset-pin" class="w-100 d-flex gap-2">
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

// Abertura do modal de reset
function abrirModalResetPin(id, nome, matricula) {
    document.getElementById('resetModalUsuarioId').value = id;
    document.getElementById('resetModalNome').textContent = nome;
    document.getElementById('resetModalMatricula').textContent = matricula;

    const modal = new bootstrap.Modal(document.getElementById('modalConfirmarResetPin'));
    modal.show();
}
</script>

<?php require_once __DIR__ . '/../layouts/gestao_footer.php'; ?>
