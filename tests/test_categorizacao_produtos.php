<?php
declare(strict_types=1);

/**
 * Teste Automatizado: Categorização Inteligente de Bebidas e Isenção de Avisos Master
 * Validação de MANUT-120 (Resolução de falso-positivo de cervejas em refrigerantes Antarctica)
 */

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/models/Produto.php';

echo "=======================================================\n";
echo "TESTE DE CATEGORIZAÇÃO INTELIGENTE DE BEBIDAS (MANUT-120)\n";
echo "=======================================================\n\n";

$casosDeTeste = [
    // Casos Críticos apontados pelo usuário (Refrigerantes Antarctica)
    ['nome' => 'GUARANA ANTARCTICA 200ML PET C/12', 'esperado' => 'refrigerantes'],
    ['nome' => 'TONICA ANTARCTICA 350ML LATA', 'esperado' => 'refrigerantes'],
    ['nome' => 'SODA LIMONADA ANTARCTICA 200ML', 'esperado' => 'refrigerantes'],
    ['nome' => 'GUARANA ANTARCTICA ZERO 350ML', 'esperado' => 'refrigerantes'],
    ['nome' => 'SODA LIMONADA LATA 350ML', 'esperado' => 'refrigerantes'],
    ['nome' => 'AGUA TONICA ANTARCTICA 350ML', 'esperado' => 'refrigerantes'],
    ['nome' => 'PEPSI COLA 350ML', 'esperado' => 'refrigerantes'],
    ['nome' => 'SUKITA LARANJA 2L', 'esperado' => 'refrigerantes'],

    // Cervejas Antarctica e outras cervejarias
    ['nome' => 'CERVEJA ANTARCTICA PILSEN LATA 350ML', 'esperado' => 'cervejas'],
    ['nome' => 'ANTARCTICA SUB ZERO LATA 350ML', 'esperado' => 'cervejas'],
    ['nome' => 'ANTARCTICA BOA 600ML', 'esperado' => 'cervejas'],
    ['nome' => 'BRAHMA CHOPP LATA 350ML', 'esperado' => 'cervejas'],
    ['nome' => 'SKOL PURO MALTE 350ML', 'esperado' => 'cervejas'],
    ['nome' => 'CORONA EXTRA 330ML', 'esperado' => 'cervejas'],
    ['nome' => 'SPATEN MUNICH 355ML', 'esperado' => 'cervejas'],
    ['nome' => 'STELLA ARTOIS 330ML', 'esperado' => 'cervejas'],
    ['nome' => 'HEINEKEN LAGER 350ML', 'esperado' => 'cervejas'],

    // Águas
    ['nome' => 'AGUA MINERAL SEM GAS 500ML', 'esperado' => 'aguas'],
    ['nome' => 'ÁGUA MINERAL COM GÁS BONAFONT 500ML', 'esperado' => 'aguas'],
    ['nome' => 'AGUA CRYSTAL VIP 350ML', 'esperado' => 'aguas'],

    // Energéticos
    ['nome' => 'MONSTER ENERGY 473ML', 'esperado' => 'energeticos'],
    ['nome' => 'RED BULL ENERGY DRINK 250ML', 'esperado' => 'energeticos'],
    ['nome' => 'FUSION ENERGY DRINK 1L', 'esperado' => 'energeticos'],
    ['nome' => 'GATORADE TANGERINA 500ML', 'esperado' => 'energeticos'],

    // Sucos e Chás
    ['nome' => 'SUCO DEL VALLE LARANJA 1L', 'esperado' => 'sucos'],
    ['nome' => 'CHA MATTE LEAO 300ML', 'esperado' => 'sucos'],
    ['nome' => 'NECTAR MAGUARY UVA 1L', 'esperado' => 'sucos'],

    // Outros
    ['nome' => 'COPO DESCARTAVEL 200ML', 'esperado' => 'outros'],
];

$passou = 0;
$falhou = 0;

foreach ($casosDeTeste as $idx => $caso) {
    $resultado = Produto::categorizarBebida($caso['nome']);
    if ($resultado === $caso['esperado']) {
        echo " [OK] #{$idx} '{$caso['nome']}' => {$resultado}\n";
        $passou++;
    } else {
        echo " [FALHA] #{$idx} '{$caso['nome']}' => {$resultado} (Esperado: {$caso['esperado']})\n";
        $falhou++;
    }
}

echo "\n-------------------------------------------------------\n";
echo "Total de Testes: " . count($casosDeTeste) . "\n";
echo "Aprovados: {$passou}\n";
echo "Falhas: {$falhou}\n";
echo "-------------------------------------------------------\n";

if ($falhou > 0) {
    exit(1);
}

echo "\nTODOS OS TESTES DE CATEGORIZAÇÃO PASSARAM COM SUCESSO!\n";
exit(0);
