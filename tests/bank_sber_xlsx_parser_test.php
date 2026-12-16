<?php

require_once __DIR__ . '/../app/Service/BankStatementXlsxParser.php';

$parser = new \App\Service\BankStatementXlsxParser();
$method = new ReflectionMethod($parser, 'parseSberStatement');
$account = '40702810144750008631';
$rows = [
    5 => ['M5' => $account],
    7 => ['C7' => 'За период с 14 декабря 2026 г.', 'P7' => '14 декабря 2026 г.'],
    12 => [
        'B12' => '2026-12-14 15:02:46',
        'E12' => "40702810500810141833\n5406854242\nООО «ПЛАНЭКС»",
        'I12' => "{$account}\n5406854242\nООО «ПЛАНЭКС»",
        'N12' => '886800.0', 'O12' => '1', 'Q12' => '01',
        'R12' => 'БИК 044525411', 'U12' => 'Перевод между своими счетами',
    ],
    14 => ['D14' => '40702'],
    17 => ['L17' => '562500.0'],
    18 => ['H18' => '0.0', 'L18' => '886800.0'],
    19 => ['L19' => '1449300.0'],
];
$parsed = $method->invoke($parser, $rows, $account, 'СберБизнес_2026-12-14_Выписка_8631.xlsx');
if (count($parsed['transactions']) !== 1 || count($parsed['daily_balances']) !== 1
    || $parsed['transactions'][0]['credit_amount'] !== '886800.00'
    || $parsed['transactions'][0]['counterparty_account'] !== '40702810500810141833'
    || $parsed['daily_balances'][0]['closing_balance'] !== '1449300.00') {
    throw new RuntimeException('Sber transaction or balance was parsed incorrectly.');
}
$bad = $rows;
$bad[19]['L19'] = '1449200.0';
try {
    $method->invoke($parser, $bad, $account, 'СберБизнес_2026-12-14_Выписка_8631.xlsx');
    throw new RuntimeException('Unbalanced Sber statement was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Unbalanced Sber statement was accepted.') {
        throw $error;
    }
}
$bad = $rows;
$bad[12]['U12'] = "Повреждён \xEF\xBF\xBD текст";
try {
    $method->invoke($parser, $bad, $account, 'СберБизнес_2026-12-14_Выписка_8631.xlsx');
    throw new RuntimeException('Damaged Sber text was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Damaged Sber text was accepted.') {
        throw $error;
    }
}

echo "SBER_XLSX_PARSER_PASS\n";
