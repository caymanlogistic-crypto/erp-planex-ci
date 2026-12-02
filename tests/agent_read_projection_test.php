<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/app/Http/Controllers/Company/AgentReadController.php';

use App\Http\Controllers\Company\AgentReadController;

$controller=(new ReflectionClass(AgentReadController::class))->newInstanceWithoutConstructor();
$method=new ReflectionMethod(AgentReadController::class,'tripProjection');
$row=[
    'id'=>7,'business_id'=>322,'status'=>'completed','client_name'=>'Тестовый клиент',
    'executor_contractor_name'=>'Тестовый перевозчик','responsible_name'=>'Логист',
    'customer_payments'=>[['amount'=>'1000.20']],
    'carrier_payments'=>[['amount'=>'750.10']],
    'general_payments'=>[['amount'=>'100.00']],
    'relative_path'=>'private/secret.pdf','password_hash'=>'secret',
];
$ordinary=$method->invoke($controller,$row,false,null);
if (isset($ordinary['customer_payments']) || isset($ordinary['posted_settlements'])
    || isset($ordinary['relative_path']) || isset($ordinary['password_hash'])) {
    throw new RuntimeException('Restricted projection leaked financial or internal data.');
}
$owner=$method->invoke($controller,$row,true,['customer_paid'=>'500.00','carrier_paid'=>'0.00']);
if ($owner['customer_payments']['total']!=='1000.20'
    || $owner['carrier_payments']['total']!=='750.10'
    || $owner['posted_settlements']['customer_paid']!=='500.00') {
    throw new RuntimeException('Financial amounts lost their distinct meaning.');
}
echo "AGENT_READ_PROJECTION_PASS\n";
