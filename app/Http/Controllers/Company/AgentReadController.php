<?php
declare(strict_types=1);

namespace App\Http\Controllers\Company;

use App\Core\Database;
use App\Security\AccessRuntime;
use App\Service\AccessControlService;
use App\Service\DocumentGeneratorService;
use App\Service\FinanceReceivedPaidService;
use App\Service\LogistContractService;
use App\Service\WasteTripClosingService;
use App\Service\WasteTripService;
use PDO;
use Throwable;

/** Read-only, session-authenticated projection for local agent connectors. */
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
            $owner=$this->canSeeFinance();
            $rows=LogistContractService::list($pdo,$userId,$owner);
            $limit=min(100,max(1,(int)($_GET['limit']??50)));
            return ['items'=>array_map(static fn(array $row): array => [
                'id'=>(int)$row['id'],'trip_id'=>(int)$row['trip_id'],
                'type'=>(string)$row['contract_type'],'version'=>(int)$row['version_no'],
                'status'=>(string)$row['status'],'pdf_name'=>(string)$row['pdf_name'],
                'download_path'=>app_url('/company/agent-read/contracts/'.(int)$row['id'].'/download'),
            ],array_slice($rows,0,$limit)), 'more'=>count($rows)>$limit,'source_cap'=>500];
        });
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
            $row=LogistContractService::get($pdo,(int)$id,$userId,$this->canSeeFinance());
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
