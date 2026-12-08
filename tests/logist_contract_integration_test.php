<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require $root . '/bootstrap/app.php';
require_once $root . '/app/Support/company_database.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $path = $root . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($path)) require_once $path;
    }
});

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function rejects(callable $action, string $message): void {
    try { $action(); } catch (Throwable) { return; }
    throw new RuntimeException($message);
}

$schema = (string)getenv('PLANEX_TEST_FIXED_DB');
check($schema !== '' && in_array($schema, explode(',', (string)getenv('PLANEX_TEST_FIXED_DB_ALLOWLIST')), true), 'disposable schema required');
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('PLANEX_SCHEMA_DB_HOST') ?: '127.0.0.1', getenv('PLANEX_SCHEMA_DB_PORT') ?: '33316', $schema);
$pdo = new PDO($dsn, (string)getenv('PLANEX_SCHEMA_DB_USER'), (string)getenv('PLANEX_SCHEMA_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
cleanCompanyPoolDatabase($pdo);
\App\Service\LocalMigrationService::apply($pdo);
check(\App\Service\LogistContractService::schemaReady($pdo), 'migration 164 missing');

$_SESSION = ['role_code'=>'logist','user_id'=>101];
$companyId = 900000 + (int)(abs(crc32($schema)) % 90000);
$scopes = array_fill_keys(['client','contractor','vehicle_unit','driver','linear_trip','waste_trip'],'all');
$scopes['waste_trip'] = 'own';
\App\Security\AccessRuntime::setCurrent(\App\Security\EffectiveAccess::member(1,$companyId,['company.logistics.contracts'=>true],$scopes,'logist'));
$pdo->exec("INSERT INTO users(id,membership_id,full_name,login,password_hash,role_code,status) VALUES(101,1,'Карина Г.','karina','hash','logist','active'),(102,2,'Руководитель','owner','hash','company_owner','active')");
$pdo->exec("INSERT INTO clients(id,name,inn,status) VALUES(1,'ООО Клиент','7700000000','active')");
$pdo->exec("INSERT INTO contractors(id,name,inn,kpp,ogrn,contractor_type,legal_address,physical_address,bank_account,bank_name,bank_bik,bank_corr_account,director_full_name,director_position,created_by_user_id,status) VALUES(1,'ООО Исполнитель','7701234567','770101001','1027700000001','legal','Москва','Москва','40702810900000000001','Банк','044525225','30101810400000000225','Петров Петр Петрович','Директор',101,'active')");
$pdo->exec("INSERT INTO drivers(id,full_name,phone,passport_number,passport_issued_by,passport_issue_date,license_number,license_issue_date,created_by_user_id,status) VALUES(1,'Иванов Иван Иванович','+70000000000','4510 123456','ОВД','2020-01-02','77 11 123456','2021-02-03',101,'active')");
$pdo->exec("INSERT INTO vehicle_units(id,unit_type,brand,model,plate_number,vin,created_by_user_id,status) VALUES(1,'truck','КАМАЗ','5490','А123АА77','XTCVIN00000000001',101,'active')");
$pdo->exec("INSERT INTO vehicle_sets(id,primary_vehicle_unit_id,set_type,created_by_user_id,status) VALUES(1,1,'single',101,'active')");
$pdo->exec("INSERT INTO driver_vehicle_blocks(id,driver_id,vehicle_set_id,created_by_user_id,status) VALUES(1,1,1,101,'active')");
$pdo->exec("INSERT INTO crews(id,contractor_id,vehicle_id,driver_id,driver_vehicle_block_id,created_by_user_id,status) VALUES(1,1,1,1,1,101,'active')");
$pdo->exec("INSERT INTO crew_drivers(crew_id,driver_id,position) VALUES(1,1,1)");
$pdo->exec("INSERT INTO feo_requests(zayavka_id,mass_netto,naim_oo_gruzootpravitel,mno_adres_pogruzki,adres_vygruzki_otkhodov) VALUES('300001',1.0,'Отправитель','Москва, погрузка','Воскресенск')");
$requestId = (int)$pdo->query("SELECT id FROM feo_requests WHERE zayavka_id='300001'")->fetchColumn();
$pdo->exec("INSERT INTO waste_trips(id,business_id,client_id,route_executor_id,responsible_user_id,destination_type,status,planned_start_mode,planned_start_date,comment,created_by_user_id,created_by_role) VALUES(1,463,1,NULL,101,'warehouse','searching_executor','exact','2026-11-03','Кемерово — Воскресенск',101,'logist')");
$pdo->exec("INSERT INTO waste_trips(id,business_id,client_id,route_executor_id,responsible_user_id,destination_type,status,planned_start_mode,planned_start_date,comment,created_by_user_id,created_by_membership_id,created_by_role) VALUES(2,464,1,NULL,102,'warehouse','searching_executor','exact','2026-11-03','Чужой рейс',101,1,'logist')");
$pdo->prepare('INSERT INTO waste_trip_requests(waste_trip_id,feo_request_id,snapshot_mass_kg,position_no) VALUES(1,?,1000,1)')->execute([$requestId]);

\App\Service\GoogleSheetsRequestContactService::setDefaultFetcherForTests(static fn(string $url): string => "id,c1,c2,c3,c4,c5,c6,c7,c8,contacts\n300001,,,,,,,,,Контакт\n");
\App\Service\DocumentGeneratorService::seedDefaultTemplates($pdo, $companyId, 0, 'system');
$company = ['id'=>$companyId,'name'=>'ООО «ПЛАНЭКС»','inn'=>'5005061234','kpp'=>'500501001','ogrn'=>'1205000000001','legal_address'=>'Воскресенск','physical_address'=>'Воскресенск','bank_name'=>'Банк ПЛАНЭКС','bank_account'=>'40702810000000000001','bank_corr_account'=>'30101810000000000001','bank_bik'=>'044525001','contact_phone'=>'','contact_email'=>'','director_full_name'=>'Карина Артуровна','director_position'=>'Генеральный директор'];
$input = ['trip_id'=>1,'route_executor_id'=>1,'contract_type'=>'lease','start_date'=>'2026-11-03','finish_date'=>'2026-11-10','price'=>'185000','vat_mode'=>'Без НДС'];
$actor = ['user_id'=>101,'role_code'=>'logist'];
check(array_column(\App\Service\LogistContractService::trips($pdo,$actor),'id') === [1], 'Logist sees only assigned trips, even when creator scope includes another trip');
rejects(static fn() => \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['trip_id'=>2])), 'Logist cannot contract another assigned manager trip');
$logistAccess=\App\Security\AccessRuntime::current();
$customAccess=\App\Security\EffectiveAccess::member(1,$companyId,['company.logistics.contracts'=>true],$scopes,'custom_role');
\App\Security\AccessRuntime::setCurrent($customAccess);
$_SESSION['role_code']='custom_role';
$customActor=['user_id'=>101,'role_code'=>'custom_role'];
check(array_column(\App\Service\LogistContractService::trips($pdo,$customActor),'id') === [1], 'Custom role sees only assigned trips');
rejects(static fn() => \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'custom_role',$customActor,array_replace($input,['trip_id'=>2])), 'Custom role cannot contract another manager trip');
$first = \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'custom_role',$customActor,$input);
\App\Security\AccessRuntime::setCurrent($logistAccess);
$_SESSION['role_code']='logist';
check((int)$first['version_no'] === 1 && $first['status'] === 'pending', 'first immutable version');
check((int)$pdo->query('SELECT route_executor_id FROM waste_trips WHERE id=1')->fetchColumn() === 1, 'chosen executor is saved in the trip');
check((string)$pdo->query('SELECT status FROM waste_trips WHERE id=1')->fetchColumn() === 'executor_assigned', 'trip moves out of executor search');
check((string)$pdo->query('SELECT amount FROM waste_trip_carrier_payments WHERE waste_trip_id=1')->fetchColumn() === '185000.00', 'contract rate becomes carrier cost in the trip');
$paymentId = (int)$pdo->query('SELECT id FROM waste_trip_carrier_payments WHERE waste_trip_id=1')->fetchColumn();
check((int)$pdo->query("SELECT COUNT(*) FROM waste_trip_audit_log WHERE waste_trip_id=1 AND action='update' AND JSON_EXTRACT(after_json, '$.executor_sync_disabled')=true")->fetchColumn() === 1, 'manual executor assignment survives later source synchronization');
check(str_contains((string)$first['notification_warning'], 'Договор логиста — создан'), 'unconfigured MAX event gives actionable warning');
check($first['pdf_name'] === 'Рейс 463 Иванов.pdf', 'PDF name follows the main contract generator');
check(($first['snapshot']['company']['name'] ?? '') === 'ООО «ПЛАНЭКС»'
    && ($first['snapshot']['executor']['name'] ?? '') === 'ООО Исполнитель', 'Planex contracts with the carrier');
$firstPath = \App\Service\LogistContractService::pdfPath($first,$companyId);
check(file_get_contents($firstPath,false,null,0,5) === '%PDF-', 'first signed PDF');
$firstHash = hash_file('sha256',$firstPath);
$pdo->exec("INSERT INTO max_bots(id,name,token_encrypted,webhook_secret_encrypted,is_active) VALUES(1,'Бэрримор','local-test','local-test',1)");
$pdo->exec("INSERT INTO max_chats(id,bot_id,chat_id,name,max_title,chat_type,max_status,is_active) VALUES(1,1,'-9001','ТЕСТОВЫЙ','Чтобы не забыть','chat','active',1)");
(new \App\Service\MaxEventNotificationService($pdo))->saveRule([
    'event_key'=>'logist.contract.created','is_enabled'=>1,'chat_config_id'=>1,
    'message_template'=>\App\Service\MaxEventCatalog::event('logist.contract.created')['template'],
    'message_format'=>'plain','notify'=>1,
],102);
$pdo->exec("UPDATE max_chats SET max_status='removed' WHERE id=1");
$restrictedScopes = $scopes;
foreach (['contractor','driver','vehicle_unit'] as $entity) $restrictedScopes[$entity] = 'none';
$restrictedAccess = \App\Security\EffectiveAccess::member(1,$companyId,['company.logistics.contracts'=>true],$restrictedScopes,'logist');
\App\Security\AccessRuntime::setCurrent($restrictedAccess);
check(\App\Service\DocumentGeneratorService::listAccessibleExecutors($pdo,101,'logist') === [], 'restricted manager cannot browse crew catalog');
check(array_column(\App\Service\LogistContractService::executors($pdo,101,'logist',$actor),'crew_id') === [1], 'assigned trip still offers its driver to manager');
$second = \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['price'=>'190000']));
check(\App\Security\AccessRuntime::current() === $restrictedAccess, 'assigned executor access restores manager scope');
\App\Security\AccessRuntime::setCurrent($logistAccess);
check((int)$second['version_no'] === 2 && (int)$second['id'] !== (int)$first['id'], 'new version appended');
check((string)$pdo->query('SELECT amount FROM waste_trip_carrier_payments WHERE waste_trip_id=1')->fetchColumn() === '185000.00', 'new contract version does not silently rewrite trip cost when executor is already assigned');
check(str_contains((string)$second['notification_warning'], 'Выбранная группа или бот MAX неактивны.'), 'configured event selects group despite its unrelated ERP and MAX titles');
check($second['pdf_name'] === $first['pdf_name'], 'version is tracked in ERP, not appended to the contract filename');
check(hash_file('sha256',$firstPath) === $firstHash, 'first PDF not overwritten');
check(\App\Service\LogistContractService::pendingCount($pdo) === 1, 'only latest pending counts');
rejects(static fn() => \App\Service\LogistContractService::review($pdo,(int)$first['id'],102,'approved',''), 'superseded version approved');
\App\Service\LogistContractService::review($pdo,(int)$second['id'],102,'rejected','Уточнить ставку');
check(\App\Service\LogistContractService::pendingCount($pdo) === 0, 'review clears attention');
rejects(static fn() => \App\Service\LogistContractService::get($pdo,(int)$second['id'],102,false), 'another logist can read contract');
rejects(static fn() => \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['route_executor_id'=>2])), 'unlisted executor accepted');
$pdo->exec('CREATE TABLE warehouses(id INT PRIMARY KEY,name VARCHAR(255),full_address VARCHAR(255))');
$pdo->exec('CREATE TABLE flights(id INT PRIMARY KEY,route_type VARCHAR(64),source_warehouse_id INT,destination_warehouse_id INT,zayavki_ids TEXT,direct_zayavki_ids TEXT)');
$pdo->exec('CREATE TABLE warehouse_movements(id INT PRIMARY KEY,flight_id INT,warehouse_id INT,zayavka_id INT,movement_type VARCHAR(32),status VARCHAR(20),mass_netto DECIMAL(12,4))');
$pdo->exec("INSERT INTO warehouses VALUES(1,'Склад Север','Новосибирск, Складская, 1'),(2,'Склад Юг','Новосибирск, Южная, 2')");
$pdo->exec("INSERT INTO flights VALUES(463,'warehouse_to_warehouse',1,2,'300001',NULL)");
$pdo->exec("INSERT INTO warehouse_movements VALUES(1,460,1,300001,'receipt','active',1)");
$pdo->exec("UPDATE waste_trips SET legacy_route_type='warehouse_to_warehouse',legacy_source_warehouse_id=1,legacy_destination_warehouse_id=2,legacy_flight_id=463 WHERE id=1");
foreach (['HOST'=>'127.0.0.1','PORT'=>(string)(getenv('PLANEX_SCHEMA_DB_PORT') ?: '33316'),'DATABASE'=>$schema,'USERNAME'=>(string)getenv('PLANEX_SCHEMA_DB_USER'),'PASSWORD'=>(string)getenv('PLANEX_SCHEMA_DB_PASSWORD')] as $key=>$value) putenv('LEGACY_FLIGHTS_DB_'.$key.'='.$value);
$warehouse = \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,$input);
$request = $warehouse['snapshot']['requests'][0] ?? [];
check(($request['document_loading_address'] ?? '') === 'Новосибирск, Складская, 1', 'warehouse to warehouse uses source warehouse loading address');
check(($request['document_unloading_address'] ?? '') === 'Новосибирск, Южная, 2', 'warehouse to warehouse uses destination warehouse unloading address');
check(($request['contacts'] ?? '') === '—', 'warehouse loading removes direct request contacts');
$sublease = \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['contract_type'=>'sublease']));
check(file_get_contents(\App\Service\LogistContractService::pdfPath($sublease,$companyId),false,null,0,5) === '%PDF-', 'sublease uses the same signed PDF rendering');
$pdo->exec("UPDATE waste_trips SET route_executor_id=NULL,status='searching_executor',lock_version=lock_version+1 WHERE id=1");
$beforeCount = (int)$pdo->query('SELECT COUNT(*) FROM logist_contracts')->fetchColumn();
rejects(static fn() => \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['price'=>'190000'])), 'existing different trip cost must not be overwritten');
check((int)$pdo->query('SELECT COUNT(*) FROM logist_contracts')->fetchColumn() === $beforeCount
    && $pdo->query('SELECT route_executor_id FROM waste_trips WHERE id=1')->fetchColumn() === null
    && (int)$pdo->query('SELECT id FROM waste_trip_carrier_payments WHERE waste_trip_id=1')->fetchColumn() === $paymentId,
    'cost conflict rolls back executor assignment and preserves payment identity');
$equalCost = \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,$input);
check((int)$equalCost['id'] > 0
    && (int)$pdo->query('SELECT route_executor_id FROM waste_trips WHERE id=1')->fetchColumn() === 1
    && (int)$pdo->query('SELECT id FROM waste_trip_carrier_payments WHERE waste_trip_id=1')->fetchColumn() === $paymentId,
    'existing matching trip cost keeps its payment row while assigning the executor');
$mg = \App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['issuer'=>'mg_logistic']));
check(($mg['snapshot']['company']['inn'] ?? '') === '6685231046'
    && ($mg['snapshot']['company']['bank_account'] ?? '') === '40702810801020003650'
    && ($mg['snapshot']['company']['director_full_name'] ?? '') === 'Кушнарева Наталья Юрьевна',
    'MG contract uses the supplied company card');
check(($mg['snapshot']['document']['number'] ?? '') === 'А-463'
    && ($mg['snapshot']['logist_contract']['issuer'] ?? '') === 'mg_logistic', 'MG has its own issuer and contract prefix');
check(file_get_contents(\App\Service\LogistContractService::pdfPath($mg,$companyId),false,null,0,5) === '%PDF-', 'MG unsigned PDF generated');
check(array_column(\App\Service\LogistContractService::list($pdo,102,true,'mg_logistic'),'id') === [(int)$mg['id']], 'MG viewer sees all MG contracts');
rejects(static fn()=>\App\Service\LogistContractService::get($pdo,(int)$first['id'],102,true,'mg_logistic'), 'MG viewer cannot open Planex contract by direct id');
check(count(\App\Service\LogistContractService::versions($pdo,$mg,102,true)) === 1, 'MG history excludes Planex versions');
rejects(static fn()=>\App\Service\LogistContractService::create($pdo,$company,$companyId,101,'logist',$actor,array_replace($input,['issuer'=>'unknown'])), 'unknown issuer rejected');
echo "LOGIST_CONTRACT_IMMUTABLE_PDF_REVIEW=PASS\n";
