-- Projeto Repack - Migration 013: Limpeza de Históricos Anteriores a 27/11/2026
-- Expurgar dados de testes/simulações prévios ao início oficial da operação em produção

-- 1. Carrinho temporário de compras de teste
DELETE FROM carrinho_temporario WHERE created_at < '2026-11-27 00:00:00';

-- 2. Itens de pedidos de teste
DELETE pi FROM pedido_itens pi
JOIN pedidos p ON p.id = pi.pedido_id
WHERE p.created_at < '2026-11-27 00:00:00';

-- 3. Pedidos de teste
DELETE FROM pedidos WHERE created_at < '2026-11-27 00:00:00';

-- 4. Apontamentos de B.O. (avarias e perdas simuladas)
DELETE FROM apontamentos_bo WHERE created_at < '2026-11-27 00:00:00';

-- 5. Apontamentos de Produtividade (cronômetro e pacotes montados)
DELETE FROM apontamentos_produtividade WHERE created_at < '2026-11-27 00:00:00';

-- 6. Histórico de balanços de inventário de teste
DELETE FROM inventarios_estoque_historico WHERE created_at < '2026-11-27 00:00:00';

-- 7. Histórico de importações CSV corporativas de teste
DELETE FROM importacoes_csv_log WHERE created_at < '2026-11-27 00:00:00';

-- 8. Reservas manuais de gestão e baixas administrativas de teste
DELETE FROM reservas_gestao_historico WHERE created_at < '2026-11-27 00:00:00';
DELETE FROM baixas_administrativas WHERE created_at < '2026-11-27 00:00:00';

-- 9. Logs do sistema de depuração de desenvolvimento
DELETE FROM logs_sistema WHERE created_at < '2026-11-27 00:00:00';
