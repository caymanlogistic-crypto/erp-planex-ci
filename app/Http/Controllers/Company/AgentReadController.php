<?php
declare(strict_types=1);

namespace App\Http\Controllers\Company;

use App\Core\Database;
use App\Security\AccessRuntime;
use App\Service\AccessControlService;
use App\Service\DocumentGeneratorService;
use App\Service\ClientPackageInvoiceNumberPolicy;
use App\Service\TripCompletionService;
use App\Service\UserSyncService;
use App\Service\FinanceReceivedPaidService;
use App\Service\LogistContractService;
use App\Service\WasteTripClosingService;
use App\Service\WasteTripService;
use PDO;
use Throwable;

/** Session-authenticated ERP projection and guarded client-package creation for local agents. */
final class AgentReadController
{
    public function __construct(private readonly array $config, private readonly Database $db) {}

    public function trips(): void
    {
        $this->respond(function (PDO $pdo): array {
            if (!WasteTripService::schemaReady($pdo)) return ['error'=>'schema_unavailable'];
            $finance = $this->canSeeFinance();
            $filters = array_intersect_key($_GET, array_flip(['status','company','q','manager','sort']));
            $rows = array_values(array_filter(WasteTripService::fetchTrips($pdo, $filters, $finance),
                static fn(array $row): bool => WasteTripService::canAccessTrip($pdo,$row,[])));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $page=array_slice($rows,0,$limit);
            $settlements=$finance?$this->settlements($pdo,array_map(static fn(array $row): int => (int)$row['id'],$page)):[];
            return ['items'=>array_map(fn(array $row): array => $this->tripProjection($row, $finance, $settlements[(int)$row['id']]??null), $page),
                'returned'=>min(count($rows), $limit), 'more'=>count($rows)>$limit, 'source_cap'=>500];
        });
    }

    public function trip(string $id): void
    {
        $this->respond(function (PDO $pdo) use ($id): array {
            if (!ctype_digit($id) || (int)$id < 1) return ['error'=>'invalid_id'];
            $finance = $this->canSeeFinance();
            $row = WasteTripService::fetchTrip($pdo, (int)$id, $finance);
            if ($row === null) return ['error'=>'not_found'];
            $settlements=$finance?$this->settlements($pdo,[(int)$row['id']]):[];
            $result = $this->tripProjection($row, $finance, $settlements[(int)$row['id']]??null);
            if ($finance) {
                $result['client_package_suggested_dates']=DocumentGeneratorService::suggestClientPackageDates($pdo,$row);
                $result['default_client_contract_number']=ClientPackageInvoiceNumberPolicy::tripDocumentNumber((int)$row['business_id']);
            }
            $result['requests'] = array_map(static fn(array $request): array =>
                ['id'=>(int)($request['id']??0), 'request_number'=>(string)($request['zayavka_id']??'')], $row['requests']??[]);
            return $result;
        });
    }

    public function closingDocuments(): void
    {
        $this->respond(function (PDO $pdo): array {
            if (!WasteTripClosingService::ready($pdo)) return ['error'=>'schema_unavailable'];
            $id = (int)($_GET['trip_id']??0);
            $rows = WasteTripClosingService::trips($pdo, $id > 0 ? $id : null);
            if ($id > 0) $rows = array_values(array_filter($rows, static fn(array $row): bool => (int)$row['id']===$id));
            $limit = min(100, max(1, (int)($_GET['limit']??50)));
            return ['items'=>array_map(static function (array $row): array {
                $tripId=(int)$row['id'];
                return ['trip_id'=>$tripId,'business_id'=>(int)$row['business_id'],
                    'review_state'=>(string)$row['review_state'],
                    'documents'=>array_map(static fn(array $doc): array => [
                        'id'=>(int)$doc['id'], 'slot'=>(string)$doc['slot_code'],
                        'name'=>(string)$doc['original_name'], 'mime_type'=>(string)$doc['mime_type'],
                        'size'=>(int)$doc['file_size'],
                        'download_path'=>app_url('/company/agent-read/closing-documents/'.$tripId.'/documents/'.(int)$doc['id']),
                    ], $row['documents']??[])];
            }, array_slice($rows,0,$limit)), 'more'=>count($rows)>$limit, 'source_cap'=>500];
        });
    }

    public function contracts(): void
    {
        $this->respond(function (PDO $pdo, array $company): array {
            if (!LogistContractService::schemaReady($pdo)) return ['error'=>'schema_unavailable'];
            $membership=AccessControlService::effectiveMembershipId();
            $userId=DocumentGeneratorService::resolveActorTenantUserId($pdo,$membership,(int)($_SESSION['user_id']??0));
            $mgViewer=AccessControlService::canAccessPage('company.documents.logist_contracts_mg')
                && !AccessControlService::canAccessPage('company.logistics.contracts')
                && !AccessControlService::canAccessPage('company.documents.logist_contracts');
            $owner=$this->canSeeFinance() || $mgViewer;
            $rows=LogistContractService::list($pdo,$userId,$owner,$mgViewer ? LogistContractService::ISSUER_MG : null);
            $limit=min(100,max(1,(int)($_GET['limit']??50)));
            return ['items'=>array_map(static fn(array $row): array => [
                'id'=>(int)$row['id'],'trip_id'=>(int)$row['trip_id'],
                'issuer'=>LogistContractService::issuer($row),
                'type'=>(string)$row['contract_type'],'version'=>(int)$row['version_no'],
                'status'=>(string)$row['status'],'pdf_name'=>(string)$row['pdf_name'],
                'download_path'=>app_url('/company/agent-read/contracts/'.(int)$row['id'].'/download'),
            ],array_slice($rows,0,$limit)), 'more'=>count($rows)>$limit,'source_cap'=>500];
        });
    }

    public function carrierDocuments(string $tripId): void
    {
        $this->respond(function (PDO $pdo, array $company) use ($tripId): array {
            if (!ctype_digit($tripId) || (int)$tripId < 1) return ['error'=>'invalid_id'];
            $service = new TripCompletionService($pdo, (int)$company['id']);
            if (!$service->ready()) return ['error'=>'schema_unavailable'];
            $trip = $service->trip((int)$tripId);
            return ['trip_id'=>(int)$trip['id'], 'business_id'=>(int)$trip['business_id'],
                'source'=>'trip_completion_scans', 'requests'=>array_map(static fn(array $request): array => [
                    'request_id'=>(int)$request['id'], 'request_number'=>(string)$request['zayavka_id'],
                    'documents'=>array_map(static fn(array $doc): array => [
                        'id'=>(int)$doc['id'], 'name'=>(string)$doc['download_name'],
                        'mime_type'=>(string)$doc['mime_type'], 'size'=>(int)$doc['size_bytes'],
                        'download_path'=>app_url('/company/logistics-assistant/'.(int)$trip['id'].'/documents/'.(int)$doc['id']),
                    ], $request['documents']),
                ], $trip['requests'])];
        });
    }

    public function clientDocuments(): void
    {
        $this->respond(function (PDO $pdo): array {
            if (!DocumentGeneratorService::schemaReady($pdo)) return ['error'=>'schema_unavailable'];
            $userId=$this->tenantUserId($pdo);
            $role=(string)($_SESSION['role_code']??'');
            $tripId=(int)($_GET['trip_id']??0);
            if ($tripId<1) return ['error'=>'invalid_id'];
            $rows=DocumentGeneratorService::listHistory($pdo,500,$userId,$role);
            $types=['client_sublease_crew','client_invoice','client_act','client_upd_contract','client_upd_invoice','client_upd_status2'];
            $items=[];
            foreach ($rows as $row) {
                if (!in_array((string)$row['document_type'],$types,true)) continue;
                $snapshot=json_decode((string)($row['snapshot_json']??''),true);
                if (!is_array($snapshot) || (int)($snapshot['trip']['id']??0)!==$tripId) continue;
                $items[]=['id'=>(int)$row['id'],'trip_id'=>$tripId,
                    'business_id'=>(int)($snapshot['trip']['business_id']??0),
                    'type'=>(string)$row['document_type'],'number'=>(string)$row['document_number'],
                    'date'=>(string)$row['document_date'],
                    'package_number'=>(string)($snapshot['package']['number']??''),
                    'contract_number'=>(string)($snapshot['package']['contract_number']??''),
                    'download_path'=>app_url('/company/document-generator/generated/'.(int)$row['id'].'/download')];
            }
            return ['items'=>$items,'source_cap'=>500,'more'=>count($rows)===500];
        });
    }

    public function prepareClientPackage(): void
    {
        $this->respond(function (PDO $pdo, array $company): array {
            $args=$this->packageArgs($_GET);
            if (isset($args['error'])) return $args;
            $prepared=$this->preparePackage($pdo,$company,$args);
            if (!($prepared['ok']??false)) return ['ok'=>false,'errors'=>$prepared['errors']??['Проверка не пройдена.']];
            $preview=[
                'trip_id'=>$args['trip_id'], 'business_id'=>(int)$prepared['trip']['business_id'],
                'client_id'=>$args['client_id'], 'client'=>(string)$prepared['client']['name'],
                'variant'=>$args['variant'], 'contract_number'=>(string)$prepared['contract_number'],
                'invoice_number'=>(string)$prepared['package_number'],
                'act_or_upd_number'=>(string)$prepared['transfer_number'],
                'dates'=>$prepared['package_dates'], 'amount'=>(string)$prepared['package_amount'],
                'existing_package'=>(bool)$prepared['package_exists'],
            ];
            if ($preview['existing_package']) return ['ok'=>false,'errors'=>['Комплект уже существует. Перезапись через агентский коннектор запрещена.'],'preview'=>$preview];
            $token=bin2hex(random_bytes(24));
            $_SESSION['agent_client_package_preview']=[
                'token'=>$token,'args'=>$args,'digest'=>hash('sha256',json_encode($preview,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
                'expires'=>time()+600,
            ];
            return ['ok'=>true,'preview'=>$preview,'preview_token'=>$token,'csrf_token'=>csrfToken(),
                'numbering_rule'=>'Номер договора по умолчанию: YY-номер рейса; фактический номер берётся из preview. Номер счёта может отличаться для исторических рейсов.'];
        });
    }

    public function createClientPackage(): void
    {
        $this->respond(function (PDO $pdo, array $company): array {
            $state=$_SESSION['agent_client_package_preview']??null;
            unset($_SESSION['agent_client_package_preview']);
            $token=(string)($_POST['preview_token']??'');
            if (!is_array($state) || $token==='' || !hash_equals((string)($state['token']??''),$token)
                || (int)($state['expires']??0)<time()) return ['error'=>'preview_expired'];
            $args=$state['args'];
            if (!is_array($args)) return ['error'=>'preview_expired'];
            $prepared=$this->preparePackage($pdo,$company,$args);
            if (!($prepared['ok']??false)) return ['ok'=>false,'errors'=>$prepared['errors']??['Проверка не пройдена.']];
            if ($prepared['package_exists']) return ['error'=>'package_exists'];
            $preview=['trip_id'=>$args['trip_id'],'business_id'=>(int)$prepared['trip']['business_id'],
                'client_id'=>$args['client_id'],'client'=>(string)$prepared['client']['name'],
                'variant'=>$args['variant'],'contract_number'=>(string)$prepared['contract_number'],
                'invoice_number'=>(string)$prepared['package_number'],
                'act_or_upd_number'=>(string)$prepared['transfer_number'],
                'dates'=>$prepared['package_dates'],'amount'=>(string)$prepared['package_amount'],
                'existing_package'=>(bool)$prepared['package_exists']];
            if (!hash_equals((string)$state['digest'],hash('sha256',json_encode($preview,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))))
                return ['error'=>'preview_changed'];
            $userId=$this->tenantUserId($pdo,true,$company);
            $role=(string)($_SESSION['role_code']??'');
            $ids=DocumentGeneratorService::generateClientPackage($pdo,(int)$company['id'],$userId,$role,$prepared,false);
            return ['ok'=>true,'trip_id'=>$args['trip_id'],'business_id'=>$preview['business_id'],
                'contract_number'=>$preview['contract_number'],'invoice_number'=>$preview['invoice_number'],
                'act_or_upd_number'=>$preview['act_or_upd_number'],
                'documents'=>array_map(static fn(string $type,int $id): array => [
                    'type'=>$type,'id'=>$id,'download_path'=>app_url('/company/document-generator/generated/'.$id.'/download')
                ],array_keys($ids),array_values($ids))];
        });
    }

    private function packageArgs(array $input): array
    {
        $tripId=(int)($input['trip_id']??0);
        $clientId=(int)($input['client_id']??0);
        $variant=(string)($input['variant']??'');
        if ($tripId<1 || $clientId<1 || !in_array($variant,['act','upd'],true)) return ['error'=>'invalid_package_args'];
        return ['trip_id'=>$tripId,'client_id'=>$clientId,'variant'=>$variant,
            'contract_date'=>(string)($input['contract_date']??''),
            'invoice_date'=>(string)($input['invoice_date']??''),
            'act_date'=>(string)($input['act_date']??''),
            'contract_number'=>(string)($input['contract_number']??'')];
    }

    private function preparePackage(PDO $pdo,array $company,array $args): array
    {
        if (!DocumentGeneratorService::schemaReady($pdo)) return ['ok'=>false,'errors'=>['Схема генератора недоступна.']];
        $userId=$this->tenantUserId($pdo);
        return DocumentGeneratorService::prepareClientPackage($pdo,$company,(int)$company['id'],$userId,
            (string)($_SESSION['role_code']??''),$args['client_id'],$args['trip_id'],$args['contract_date'],
            $args['invoice_date'],$args['act_date'],null,$args['variant'],$args['contract_number']);
    }

    private function tenantUserId(PDO $pdo,bool $sync=false,array $company=[]): int
    {
        $membership=AccessControlService::effectiveMembershipId();
        if ($sync && ($membership??0)>0) {
            $central=$this->db->connection();
            return (new UserSyncService($this->config))->resolveMembershipTenantUserId($central,$pdo,(int)$company['id'],(int)$membership);
        }
        return DocumentGeneratorService::resolveActorTenantUserId($pdo,$membership,(int)($_SESSION['user_id']??0));
    }

    public function contractDownload(string $id): void
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        try {
            if (!ctype_digit($id) || (int)$id<1) throw new \RuntimeException('Invalid contract id');
            $companyId=(int)(AccessRuntime::current()->companyId()?:getSessionCompanyId());
            if ($companyId<1) throw new \RuntimeException('Company not selected');
            $central=$this->db->connection();
            $query=$central->prepare("SELECT * FROM companies WHERE id=? AND status='active' LIMIT 1");
            $query->execute([$companyId]);
            $company=$query->fetch(PDO::FETCH_ASSOC);
            if (!$company) throw new \RuntimeException('Company unavailable');
            $pdo=(new Database(companyDatabaseConfig($this->config,$company)))->connection();
            $userId=DocumentGeneratorService::resolveActorTenantUserId($pdo,
                AccessControlService::effectiveMembershipId(),(int)($_SESSION['user_id']??0));
            $mgViewer=AccessControlService::canAccessPage('company.documents.logist_contracts_mg')
                && !AccessControlService::canAccessPage('company.logistics.contracts')
                && !AccessControlService::canAccessPage('company.documents.logist_contracts');
            $row=LogistContractService::get($pdo,(int)$id,$userId,$this->canSeeFinance() || $mgViewer,
                $mgViewer ? LogistContractService::ISSUER_MG : null);
            $path=LogistContractService::pdfPath($row,$companyId);
            header('Content-Type: application/pdf');
            header('Content-Length: '.filesize($path));
            header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode((string)$row['pdf_name']));
            readfile($path);
        } catch (Throwable $error) {
            error_log('agent-read contract download: '.$error->getMessage());
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Документ недоступен.';
        }
    }

    private function tripProjection(array $row, bool $finance, ?array $settlement=null): array
    {
        $result=['id'=>(int)$row['id'],'business_id'=>(int)$row['business_id'],
            'status'=>(string)$row['status'],'client'=>(string)($row['client_name']??''),
            'client_id'=>(int)($row['client_id']??0),
            'executor'=>(string)($row['executor_contractor_name']??''),
            'manager'=>(string)($row['responsible_name']??''),
            'planned_start'=>(string)($row['planned_start_date']??''),
            'actual_start'=>(string)($row['actual_start_date']??''),
            'actual_end'=>(string)($row['actual_end_date']??''),
            'legal_entity'=>(string)($row['legal_entity_code']??''),
            'description'=>(string)($row['comment']??'')];
        if ($finance) {
            foreach (['customer_payments','carrier_payments','general_payments'] as $name) {
                $amounts=array_map(static fn(array $payment): string => (string)($payment['amount']??'0'), $row[$name]??[]);
                $result[$name]=['amounts'=>$amounts,'total'=>number_format(array_sum(array_map('floatval',$amounts)),2,'.','')];
            }
            $result['no_markup']=(bool)($row['no_markup']??false);
            $result['financial_model_version']=(int)($row['financial_model_version']??0);
            if ($settlement!==null) $result['posted_settlements']=$settlement;
        }
        return $result;
    }

    private function settlements(PDO $pdo, array $ids): array
    {
        if ($ids===[]) return [];
        $result=[];
        foreach (FinanceReceivedPaidService::fetch($pdo,$ids) as $row) {
            $sides=$row['sides'];
            $sum=static fn(array $payments): string => number_format(array_sum(array_map(
                static fn(array $payment): float => (float)($payment['amount']??0),$payments)),2,'.','');
            $result[(int)$row['id']]=[
                'customer_rate'=>$sides['customer']['rate'],
                'customer_paid'=>$sum($sides['customer']['payments']),
                'carrier_rate'=>$sides['carrier']['rate'],
                'carrier_paid'=>$sum($sides['carrier']['payments']),
            ];
        }
        return $result;
    }

    private function canSeeFinance(): bool
    {
        return AccessRuntime::current()->isSystemOwner()
            || (string)($_SESSION['role_code']??'')==='company_owner';
    }

    private function respond(callable $query): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        try {
            $companyId=(int)(AccessRuntime::current()->companyId()?:getSessionCompanyId());
            if ($companyId<1) { http_response_code(403); echo json_encode(['error'=>'company_required']); return; }
            $central=$this->db->connection();
            $stmt=$central->prepare("SELECT * FROM companies WHERE id=? AND status='active' LIMIT 1");
            $stmt->execute([$companyId]);
            $company=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$company) { http_response_code(404); echo json_encode(['error'=>'company_unavailable']); return; }
            $pdo=(new Database(companyDatabaseConfig($this->config,$company)))->connection();
            $payload=$query($pdo,$company);
            if (isset($payload['error'])) http_response_code(in_array($payload['error'],['not_found','company_unavailable'],true)?404:422);
            echo json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            error_log('agent-read: '.$error->getMessage());
            http_response_code(500);
            echo json_encode(['error'=>'internal_error']);
        }
    }
}
