<?php

declare(strict_types=1);

use App\Service\FinanceAuditLogService;
use App\Service\FinanceSettlementCascadeService;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi') {
    throw new RuntimeException('CLI only');
}

$root = rtrim((string)getenv('PLANEX_ROOT'), '/');
$mode = (string)(getenv('PLANEX_PRICE_MODE') ?: 'verify');
if (!in_array($mode, ['verify', 'apply'], true) || !is_file($root . '/bootstrap/app.php')) {
    throw new RuntimeException('Invalid PLANEX_ROOT or mode');
}
if ($mode === 'apply' && !hash_equals('APPLY_MG_LOGISTIC_425_431', (string)getenv('PLANEX_PRICE_CONFIRM'))) {
    throw new RuntimeException('Explicit correction confirmation required');
}

$config = require $root . '/bootstrap/app.php';
require_once $root . '/app/Support/crypto_helper.php';
require_once $root . '/app/Support/company_database.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (!str_starts_with($class, 'App\\')) return;
    $path = $root . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) require_once $path;
});

$connect = static fn(array $cfg): PDO => new PDO(
    'mysql:host=' . $cfg['host'] . ';port=' . ($cfg['port'] ?? 3306) . ';dbname=' . $cfg['database'] . ';charset=utf8mb4',
    $cfg['username'],
    $cfg['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);
$central = $connect($config['database']);
$companyRows = $central->query("SELECT id,db_identifier,db_host,db_port,db_username,db_password FROM companies WHERE status='active' AND db_identifier IS NOT NULL AND db_identifier<>''")->fetchAll(PDO::FETCH_ASSOC);
$matches = [];
foreach ($companyRows as $company) {
    $candidate = $connect(companyDatabaseConfig($config, $company));
    $q = $candidate->prepare('SELECT id FROM bank_accounts WHERE account_number=?');
    $q->execute(['40702810500810141833']);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $accountId) {
        $matches[] = [$candidate, (int)$accountId, (int)$company['id']];
    }
}
if (count($matches) !== 1) {
    throw new RuntimeException('Expected exactly one PLANEX bank account across tenants');
}
[$pdo, $accountId, $companyId] = $matches[0];

$targets = [
    ['trip' => 232, 'business' => 425, 'invoice' => 109, 'number' => '26-425', 'bank' => 848, 'operation' => 528, 'before' => '95000.00', 'after' => '138000.00', 'delta' => '43000.00'],
    ['trip' => 238, 'business' => 431, 'invoice' => 116, 'number' => '26-431', 'bank' => 853, 'operation' => 533, 'before' => '230000.00', 'after' => '455574.00', 'delta' => '225574.00'],
];

$one = static function (PDO $pdo, string $sql, array $params, string $label): array {
    $q = $pdo->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) {
        throw new RuntimeException($label . ': expected exactly one row, got ' . count($rows));
    }
    return $rows[0];
};
$money = static fn(mixed $value): string => number_format((float)$value, 2, '.', '');

$snapshot = static function (array $target, bool $lock) use ($pdo, $accountId, $one, $money): array {
    $forUpdate = $lock ? ' FOR UPDATE' : '';
    $trip = $one($pdo, 'SELECT * FROM waste_trips WHERE id=? AND business_id=? AND legal_entity_code=? AND deleted_at IS NULL' . $forUpdate,
        [$target['trip'], $target['business'], 'planex'], 'trip');
    if ((int)$trip['financial_model_version'] !== 2 || (string)$trip['status'] !== 'completed') {
        throw new RuntimeException('Unexpected trip financial model or status');
    }
    $bank = $one($pdo, 'SELECT * FROM bank_transactions WHERE id=? AND account_id=?' . $forUpdate,
        [$target['bank'], $accountId], 'bank transaction');
    if ((string)$bank['operation_date'] !== '2026-12-02'
        || (string)$bank['counterparty_inn'] !== '6685231046'
        || $money($bank['debit_amount']) !== '0.00'
        || $money($bank['credit_amount']) !== $target['after']
        || !str_contains((string)$bank['purpose'], $target['number'])) {
        throw new RuntimeException('Bank transaction identity or amount changed');
    }
    $operation = $one($pdo, 'SELECT * FROM finance_operations WHERE id=? AND bank_transaction_id=?' . $forUpdate,
        [$target['operation'], $target['bank']], 'finance operation');
    if ((string)$operation['operation_type'] !== 'INCOME' || (string)$operation['status'] !== 'POSTED'
        || $money($operation['amount']) !== $target['after']) {
        throw new RuntimeException('Finance operation identity or amount changed');
    }
    $invoice = $one($pdo, 'SELECT * FROM finance_invoices WHERE id=? AND number=?' . $forUpdate,
        [$target['invoice'], $target['number']], 'invoice');
    if ((string)$invoice['direction'] !== 'OUTGOING' || (string)$invoice['counterparty_inn'] !== '6685231046'
        || (string)$invoice['status'] !== 'paid' || $invoice['cancelled_at'] !== null) {
        throw new RuntimeException('Invoice identity or status changed');
    }
    $payment = $one($pdo, 'SELECT * FROM waste_trip_customer_payments WHERE waste_trip_id=?' . $forUpdate,
        [$target['trip']], 'trip customer payment');
    $obligation = $one($pdo, "SELECT * FROM finance_obligations WHERE source_type='WASTE_TRIP_CUSTOMER_PAYMENT' AND source_id=? AND source_parent_type='WASTE_TRIP' AND source_parent_id=? AND party_role='customer' AND direction='RECEIVABLE' AND cancelled_at IS NULL" . $forUpdate,
        [(int)$payment['id'], $target['trip']], 'receivable obligation');
    $link = $one($pdo, 'SELECT * FROM finance_invoice_links WHERE invoice_id=? AND obligation_id=?' . $forUpdate,
        [$target['invoice'], (int)$obligation['id']], 'invoice obligation link');
    $q = $pdo->prepare('SELECT COUNT(*) FROM finance_invoice_links WHERE invoice_id=?');
    $q->execute([$target['invoice']]);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Invoice has unexpected additional obligation links');
    $q = $pdo->prepare('SELECT * FROM finance_operation_allocations WHERE operation_id=? AND cancelled_at IS NULL' . $forUpdate);
    $q->execute([$target['operation']]);
    $allocations = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($allocations) < 1 || count($allocations) > 2) {
        throw new RuntimeException('Unexpected allocation count');
    }
    $allocatedCents = 0;
    foreach ($allocations as $allocation) {
        if ((int)$allocation['invoice_id'] !== $target['invoice'] || (int)$allocation['obligation_id'] !== (int)$obligation['id']) {
            throw new RuntimeException('Operation has allocation to another target');
        }
        $allocatedCents += (int)round((float)$allocation['amount'] * 100);
    }
    $allocated = number_format($allocatedCents / 100, 2, '.', '');
    $fields = [$money($invoice['amount']), $money($payment['amount']), $money($obligation['amount']), $money($link['amount'])];
    $before = count($allocations) === 1 && $allocated === $target['before']
        && count(array_unique($fields)) === 1 && $fields[0] === $target['before']
        && $money($invoice['paid_amount']) === $target['before']
        && $money($obligation['paid_amount']) === $target['before'];
    $after = count($allocations) === 2 && $allocated === $target['after']
        && count(array_unique($fields)) === 1 && $fields[0] === $target['after']
        && $money($invoice['paid_amount']) === $target['after']
        && $money($obligation['paid_amount']) === $target['after']
        && (string)$obligation['status'] === 'paid'
        && (string)$bank['classification_status'] === 'MANUAL'
        && (string)$operation['classification_status'] === 'MANUAL'
        && (int)$bank['classification_locked'] === 1
        && (int)$operation['classification_locked'] === 1;
    if (!$before && !$after) {
        throw new RuntimeException('Target differs from approved before and after states');
    }
    return compact('trip', 'bank', 'operation', 'invoice', 'payment', 'obligation', 'link', 'allocations') + ['state' => $before ? 'BEFORE' : 'AFTER'];
};

$verify = static function () use ($targets, $snapshot): array {
    $states = [];
    foreach ($targets as $target) {
        $s = $snapshot($target, false);
        $states[$target['number']] = $s['state'];
    }
    return $states;
};

if ($mode === 'apply') {
    $pdo->beginTransaction();
    try {
        $before = [];
        foreach ($targets as $target) {
            $s = $snapshot($target, true);
            if ($s['state'] !== 'BEFORE') throw new RuntimeException('Correction already applied or target changed');
            $before[$target['number']] = $s;
        }
        $backupDir = (string)getenv('PLANEX_PRICE_BACKUP_DIR');
        if ($backupDir === '' || !is_dir($backupDir) || !is_writable($backupDir)) throw new RuntimeException('Private backup directory required');
        $backupPath = rtrim($backupDir, '/') . '/mg_logistic_425_431_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.json';
        $bytes = json_encode(['company_id' => $companyId, 'targets' => $before], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $handle = fopen($backupPath, 'x');
        if ($handle === false) throw new RuntimeException('Backup create failed');
        chmod($backupPath, 0600);
        try {
            if (fwrite($handle, $bytes . "\n") !== strlen($bytes) + 1 || !fflush($handle)) throw new RuntimeException('Backup write failed');
        } finally { fclose($handle); }

        foreach ($targets as $target) {
            $s = $before[$target['number']];
            foreach ([
                ['waste_trip_customer_payments', (int)$s['payment']['id']],
                ['finance_obligations', (int)$s['obligation']['id']],
                ['finance_invoice_links', (int)$s['link']['id']],
                ['finance_invoices', $target['invoice']],
            ] as [$table, $id]) {
                $q = $pdo->prepare("UPDATE {$table} SET amount=? WHERE id=? AND amount=?");
                $q->execute([$target['after'], $id, $target['before']]);
                if ($q->rowCount() !== 1) throw new RuntimeException('Guarded price update failed for ' . $table);
            }
            FinanceAuditLogService::log($pdo, 'finance_invoice', $target['invoice'], 'invoice_update',
                ['amount' => $target['before']], ['amount' => $target['after'], 'reason' => 'OWNER agreed increased customer price 2026-12-16'], 0, 'system');
            $q = $pdo->prepare("INSERT INTO finance_operation_allocations
                (operation_id,invoice_id,obligation_id,amount,allocation_date,method,comment,created_by_role)
                VALUES (?,?,?,?,?,'manual',?,'system')");
            $q->execute([$target['operation'], $target['invoice'], (int)$s['obligation']['id'], $target['delta'], '2026-12-02',
                'Разнесение остатка поступления после согласованного увеличения цены рейса и счёта.']);
            FinanceSettlementCascadeService::cascadeAfterAllocationCreate($pdo, (int)$pdo->lastInsertId());
            $q = $pdo->prepare("UPDATE bank_transactions SET classification_status='MANUAL',classification_rule_id=NULL,classification_locked=1,classification_updated_at=NOW() WHERE id=?");
            $q->execute([$target['bank']]);
            $q = $pdo->prepare("UPDATE finance_operations SET classification_status='MANUAL',classification_rule_id=NULL,classification_locked=1,classification_updated_at=NOW() WHERE id=?");
            $q->execute([$target['operation']]);
        }
        foreach ($targets as $target) {
            if ($snapshot($target, true)['state'] !== 'AFTER') throw new RuntimeException('Post-apply target verification failed');
        }
        $pdo->commit();
        echo 'MG_PRICE_APPLIED backup=' . $backupPath . ' sha256=' . hash_file('sha256', $backupPath) . "\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

$states = $verify();
echo 'MG_PRICE_STATES=' . json_encode($states, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
echo "MG_PRICE_VERIFY_OK\n";
