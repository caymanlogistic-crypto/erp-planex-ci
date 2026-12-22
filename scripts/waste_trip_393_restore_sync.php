<?php

declare(strict_types=1);

use App\Service\WasteTripLegacySourceService;
use App\Service\WasteTripService;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi') throw new RuntimeException('CLI only');
$root = rtrim((string)getenv('PLANEX_ROOT'), '/');
$mode = (string)getenv('PLANEX_REPAIR_MODE');
$expectedDigest = (string)getenv('PLANEX_REPAIR_EXPECTED_DIGEST');
if (!is_file($root.'/bootstrap/app.php') || !in_array($mode, ['preview', 'apply'], true)) throw new RuntimeException('Invalid repair inputs');
if ($mode === 'apply' && !preg_match('/^[a-f0-9]{64}$/D', $expectedDigest)) throw new RuntimeException('Expected digest required');

$config = require $root.'/bootstrap/app.php';
require_once $root.'/app/Support/entrypoint_dependencies.php';
require_once $root.'/app/Support/crypto_helper.php';
require_once $root.'/app/Support/company_database.php';
require_once $root.'/app/Service/WasteTripLegacySourceService.php';
require_once $root.'/app/Service/WasteTripService.php';

$connect = static function (array $db): PDO {
    return new PDO('mysql:host='.$db['host'].';port='.($db['port'] ?? 3306).';dbname='.$db['database'].';charset=utf8mb4',
        $db['username'], $db['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
};
$central = $connect($config['database']);
$central->exec('SET SESSION TRANSACTION READ ONLY');
$companyQuery = $central->prepare("SELECT * FROM companies WHERE id=25 AND status='active' LIMIT 1");
$companyQuery->execute();
$company = $companyQuery->fetch();
if (!is_array($company)) throw new RuntimeException('Company 25 unavailable');
$tenant = $connect(companyDatabaseConfig($config, $company));
if ($mode === 'preview') $tenant->exec('SET SESSION TRANSACTION READ ONLY');
$legacy = WasteTripLegacySourceService::connectionFromEnvironment();
if (!$legacy instanceof PDO) throw new RuntimeException('Legacy source unavailable');
if ($mode === 'apply') {
    $databaseName = (string)$tenant->query('SELECT DATABASE()')->fetchColumn();
    $lockName = 'erp_waste_trip_legacy_sync_'.substr(hash('sha256', $databaseName), 0, 24);
    $lock = $tenant->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Legacy synchronization is already running');
    register_shutdown_function(static function () use ($tenant, $lockName): void {
        try { $release = $tenant->prepare('SELECT RELEASE_LOCK(?)'); $release->execute([$lockName]); } catch (Throwable) {}
    });
}

$source = WasteTripLegacySourceService::fetchFlight($legacy, 393);
if (!is_array($source)) throw new RuntimeException('Source flight 393 missing');
$state = WasteTripLegacySourceService::authoritativeState($source);
$expectedRequests = ['309916','309918','314881','314887','314892','315694','316213','320082','320966','322709','322878','322931','323621','324350','324517','324555','325164'];
if ($state['status'] !== 'completed' || $state['request_ids'] !== $expectedRequests || (int)$state['business_id'] !== 393) {
    throw new RuntimeException('Source state differs from OWNER-confirmed restoration');
}
$column = $tenant->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='waste_trip_requests' AND COLUMN_NAME='removed_at'")->fetchColumn();
if ($column === false) throw new RuntimeException('Request archival migration missing');

$tripQuery = $tenant->prepare('SELECT * FROM waste_trips WHERE business_id=393 OR legacy_flight_id=393 ORDER BY id');
$requestQuery = $tenant->prepare('SELECT fr.zayavka_id,wtr.removed_at FROM waste_trip_requests wtr JOIN feo_requests fr ON fr.id=wtr.feo_request_id WHERE wtr.waste_trip_id=? ORDER BY wtr.position_no,wtr.id');
$deletionQuery = $tenant->prepare("SELECT after_json FROM waste_trip_audit_log WHERE waste_trip_id=? AND action='cancel' ORDER BY id DESC");
$financeTables = ['waste_trip_general_payments','waste_trip_customer_payments','waste_trip_carrier_payments'];
$snapshot = static function () use ($tenant, $tripQuery, $requestQuery, $deletionQuery, $financeTables): array {
    $tripQuery->execute();
    $rows = $tripQuery->fetchAll();
    if (count($rows) !== 1 || (int)$rows[0]['id'] !== 202 || (int)$rows[0]['business_id'] !== 393
        || (int)$rows[0]['legacy_flight_id'] !== 393 || $rows[0]['source_system'] !== 'legacy_sync') {
        throw new RuntimeException('ERP trip identity mismatch');
    }
    $trip = $rows[0];
    $deletionQuery->execute([202]);
    $deletionReason = null;
    foreach ($deletionQuery->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $event = json_decode((string)$json, true);
        if (($event['deleted'] ?? false) === true) { $deletionReason = $event['reason'] ?? null; break; }
    }
    $requestQuery->execute([202]);
    $links = $requestQuery->fetchAll();
    $active = array_values(array_map('strval', array_column(array_filter($links, static fn(array $r): bool => $r['removed_at'] === null), 'zayavka_id')));
    $finance = [];
    foreach ($financeTables as $table) {
        $query = $tenant->prepare('SELECT * FROM '.$table.' WHERE waste_trip_id=? ORDER BY id');
        $query->execute([202]);
        $finance[$table] = $query->fetchAll();
    }
    return ['trip'=>$trip, 'deletion_reason'=>$deletionReason, 'active'=>$active, 'links'=>$links,
        'finance_hash'=>hash('sha256', json_encode($finance, JSON_THROW_ON_ERROR))];
};
$before = $snapshot();
$digest = hash('sha256', json_encode([$state, $before], JSON_THROW_ON_ERROR));
echo 'WASTE_TRIP_393_PREVIEW='.json_encode([
    'trip_id'=>202, 'source_status'=>$state['status'], 'erp_status'=>$before['trip']['status'],
    'source_request_count'=>count($expectedRequests), 'erp_active_request_count'=>count($before['active']),
    'extra_active_request_ids'=>array_values(array_diff($before['active'], $expectedRequests)),
    'missing_active_request_ids'=>array_values(array_diff($expectedRequests, $before['active'])),
    'soft_deleted'=>$before['trip']['deleted_at'] !== null,
    'deletion_reason'=>$before['deletion_reason'],
    'sync_error'=>$before['trip']['legacy_sync_error'],
    'last_success_at'=>$before['trip']['legacy_last_success_at'], 'digest'=>$digest,
], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
if ($mode === 'preview') { echo "WASTE_TRIP_393_PREVIEW_PASS\n"; exit(0); }
if (!hash_equals($expectedDigest, $digest)) throw new RuntimeException('Source or ERP changed after preview');
if ($before['trip']['deleted_at'] !== null && ($before['trip']['status'] !== 'cancelled'
    || $before['trip']['cancellation_reason'] !== 'Рейс удалён из старой БД'
    || $before['deletion_reason'] !== 'legacy_source_deleted')) {
    throw new RuntimeException('ERP trip was not soft-deleted by legacy source sync');
}

WasteTripService::syncLegacyOwnedState($tenant, 202, $state);
if ($before['trip']['deleted_at'] !== null) {
    $tenant->beginTransaction();
    try {
        $restore = $tenant->prepare("UPDATE waste_trips SET deleted_at=NULL,cancellation_reason=NULL,cancelled_at=NULL,
            cancelled_by_user_id=NULL,cancelled_by_role=NULL,lock_version=lock_version+1
            WHERE id=202 AND business_id=393 AND legacy_flight_id=393 AND source_system='legacy_sync'
              AND deleted_at=? AND cancellation_reason='Рейс удалён из старой БД'");
        $restore->execute([$before['trip']['deleted_at']]);
        if ($restore->rowCount() !== 1) throw new RuntimeException('ERP restoration conflicted with another update');
        \App\Service\FinanceObligationService::syncWasteTrip($tenant, 202);
        $audit = $tenant->prepare("INSERT INTO waste_trip_audit_log (waste_trip_id,action,before_json,after_json,actor_user_id,actor_role) VALUES (202,'update',?,?,NULL,'legacy_sync')");
        $audit->execute([
            json_encode(['deleted'=>true,'reason'=>'legacy_source_deleted'], JSON_THROW_ON_ERROR),
            json_encode(['source'=>'legacy_restore_393','deleted'=>false,'business_id'=>393], JSON_THROW_ON_ERROR),
        ]);
        $tenant->commit();
    } catch (Throwable $error) {
        if ($tenant->inTransaction()) $tenant->rollBack();
        throw $error;
    }
}
$after = $snapshot();
if ($after['trip']['status'] !== 'completed' || $after['trip']['legacy_sync_error'] !== null
    || $after['trip']['deleted_at'] !== null || $after['active'] !== $expectedRequests
    || $after['finance_hash'] !== $before['finance_hash']) {
    throw new RuntimeException('Post-sync invariant failed');
}
echo 'WASTE_TRIP_393_APPLY='.json_encode([
    'trip_id'=>202, 'status'=>$after['trip']['status'], 'active_request_count'=>count($after['active']),
    'extra_request_archived'=>!in_array('325266', $after['active'], true),
    'soft_deleted'=>false,
    'sync_error'=>$after['trip']['legacy_sync_error'], 'last_success_at'=>$after['trip']['legacy_last_success_at'],
    'financial_rows_unchanged'=>true,
], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
echo "WASTE_TRIP_393_APPLY_PASS\n";
