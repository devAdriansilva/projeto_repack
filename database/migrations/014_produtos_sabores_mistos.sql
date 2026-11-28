-- ==============================================================
-- Projeto Repack - Migration 014: Produtos Mestres para Sabores Mistos / Sortidos
-- Baseado em docs/FSD.md, docs/STATUS.md e diretrizes operacionais de Separação
-- ==============================================================

-- 1. Cria o Produto Mestre para Refrigerantes Caçulinha 200ml (se não existir)
INSERT INTO produtos (codigo, nome, pacote_padrao, ativo, created_at, updated_at)
SELECT 'MIX-REFRI-200', 'REFRIGERANTE 200ML PET (SABORES SORTIDOS)', 'SH C/12', 1, NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM produtos WHERE codigo = 'MIX-REFRI-200');

-- 2. Cria o Produto Mestre para Skol Beats 269ml (se não existir)
INSERT INTO produtos (codigo, nome, pacote_padrao, ativo, created_at, updated_at)
SELECT 'MIX-BEATS-269', 'SKOL BEATS LATA 269ML (SABORES SORTIDOS)', 'CX C/8', 1, NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM produtos WHERE codigo = 'MIX-BEATS-269');

-- 3. Vincula os sabores de refrigerante 200ml ao produto mestre MIX-REFRI-200
UPDATE produtos 
SET produto_pai_id = (SELECT id FROM (SELECT id FROM produtos WHERE codigo = 'MIX-REFRI-200' LIMIT 1) AS tmp),
    updated_at = NOW()
WHERE codigo IN ('18152', '19321', '18266', '4293', '18267', '18268')
  AND deleted_at IS NULL;

-- 4. Vincula os sabores de Skol Beats 269ml ao produto mestre MIX-BEATS-269
UPDATE produtos 
SET produto_pai_id = (SELECT id FROM (SELECT id FROM produtos WHERE codigo = 'MIX-BEATS-269' LIMIT 1) AS tmp),
    updated_at = NOW()
WHERE codigo IN ('13566', '21119', '28137', '23194', '23193', '32349', '33734', '35617', '21735', '21737')
  AND deleted_at IS NULL;

-- 5. Garante registro em estoque_lojinha para os produtos mestres
INSERT INTO estoque_lojinha (produto_id, quantidade_total, quantidade_reservada_gestao, created_at, updated_at)
SELECT p.id, 0, 0, NOW(), NOW()
FROM produtos p
WHERE p.codigo IN ('MIX-REFRI-200', 'MIX-BEATS-269')
  AND NOT EXISTS (SELECT 1 FROM estoque_lojinha el WHERE el.produto_id = p.id);

-- 6. Consolida eventuais saldos existentes nos filhos diretamente para o Pai
-- Caçulinha 200ml
UPDATE estoque_lojinha el_pai
JOIN produtos p_pai ON p_pai.id = el_pai.produto_id AND p_pai.codigo = 'MIX-REFRI-200'
SET el_pai.quantidade_total = el_pai.quantidade_total + COALESCE((
    SELECT SUM(el_filho.quantidade_total)
    FROM estoque_lojinha el_filho
    JOIN produtos p_filho ON p_filho.id = el_filho.produto_id
    WHERE p_filho.produto_pai_id = p_pai.id
), 0),
el_pai.updated_at = NOW();

UPDATE estoque_lojinha el_filho
JOIN produtos p_filho ON p_filho.id = el_filho.produto_id
JOIN produtos p_pai ON p_pai.id = p_filho.produto_pai_id AND p_pai.codigo = 'MIX-REFRI-200'
SET el_filho.quantidade_total = 0, el_filho.updated_at = NOW();

-- Skol Beats 269ml
UPDATE estoque_lojinha el_pai
JOIN produtos p_pai ON p_pai.id = el_pai.produto_id AND p_pai.codigo = 'MIX-BEATS-269'
SET el_pai.quantidade_total = el_pai.quantidade_total + COALESCE((
    SELECT SUM(el_filho.quantidade_total)
    FROM estoque_lojinha el_filho
    JOIN produtos p_filho ON p_filho.id = el_filho.produto_id
    WHERE p_filho.produto_pai_id = p_pai.id
), 0),
el_pai.updated_at = NOW();

UPDATE estoque_lojinha el_filho
JOIN produtos p_filho ON p_filho.id = el_filho.produto_id
JOIN produtos p_pai ON p_pai.id = p_filho.produto_pai_id AND p_pai.codigo = 'MIX-BEATS-269'
SET el_filho.quantidade_total = 0, el_filho.updated_at = NOW();
