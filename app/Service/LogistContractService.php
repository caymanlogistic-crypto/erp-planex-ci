<?php

namespace App\Service;

use App\Security\AccessRuntime;
use App\Security\EffectiveAccess;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/DocumentGeneratorService.php';
require_once __DIR__ . '/LogistContractPdfService.php';
require_once __DIR__ . '/MaxMessagingService.php';
require_once __DIR__ . '/MaxEventCatalog.php';
require_once __DIR__ . '/WasteTripCarrierPaymentService.php';
require_once __DIR__ . '/FinanceObligationService.php';

final class LogistContractService
{
    public const ISSUER_PLANEX = 'planex';
    public const ISSUER_MG = 'mg_logistic';

    public static function issuer(array $row): string
    {
        return (string)($row['snapshot']['logist_contract']['issuer'] ?? self::ISSUER_PLANEX);
    }

    private static function mgCompany(): array
    {
        return [
            'name'=>'ООО «МГ ЛОГИСТИК»', 'inn'=>'6685231046', 'kpp'=>'668501001',
            'ogrn'=>'1269600001120',
            'legal_address'=>'620100, Свердловская область, г.о. город Екатеринбург, г. Екатеринбург, ул. Куйбышева, д. 159а, пом. 137',
            'physical_address'=>'143026, г. Москва, ул. Зворыкина, 1 к2, 8',
            'bank_name'=>'АО «АЛЬФА-БАНК»', 'bank_account'=>'40702810801020003650',
            'bank_corr_account'=>'30101810200000000593', 'bank_bik'=>'044525593',
            'contact_phone'=>'+7 999 799 2422', 'contact_email'=>'Shibanov@mg-log.ru',
            'director_full_name'=>'Кушнарева Наталья Юрьевна', 'director_position'=>'Директор',
        ];
    }

    private static function mgTemplate(string $type): array
    {
        [$file, $sha] = match ($type) {
            'lease' => ['mg_vehicle_lease_crew_v1.docx', 'e83efd9117faf61357fb4dfb9e105c4a989f7bbed9fe062d84355c18dc0df79f'],
            'sublease' => ['mg_carrier_sublease_crew_v1.docx', 'b3f1068c42b9a9659f4774934eeb8924cf20c58e83e44a9298df98f3e35c0be7'],
            default => throw new RuntimeException('Выберите вид договора.'),
        };
        $path = base_path('resources/document-templates/' . $file);
        if (!is_file($path) || !hash_equals($sha, hash_file('sha256', $path) ?: '')) {
            throw new RuntimeException('Контрольная сумма шаблона МГ Логистик не совпадает.');
        }
        return [$path, $file, $sha];
    }
    public static function schemaReady(PDO $pdo): bool
    {
        $q = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='logist_contracts'");
        return (int)$q->fetchColumn() === 1;
    }

    public static function list(PDO $pdo, int $userId, bool $owner, ?string $issuerScope = null): array
    {
        $where = $owner ? '' : 'WHERE created_by_user_id=' . (int)$userId;
        if ($issuerScope !== null) {
            if (!in_array($issuerScope, [self::ISSUER_PLANEX,self::ISSUER_MG], true)) throw new RuntimeException('Неизвестное юридическое лицо.');
            $where .= ($where === '' ? 'WHERE ' : ' AND ')
                . "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.logist_contract.issuer')),'planex')=" . $pdo->quote($issuerScope);
        }
        $sql = "SELECT c.*,u.full_name AS logist_name FROM logist_contracts c LEFT JOIN users u ON u.id=c.created_by_user_id WHERE c.id IN
            (SELECT MAX(id) FROM logist_contracts {$where} GROUP BY trip_id,contract_type,COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.logist_contract.issuer')),'planex')" . ($owner ? '' : ',created_by_user_id') . ") ORDER BY c.id DESC LIMIT 500";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['snapshot'] = self::decodeSnapshot($row);
        return $rows;
    }

    public static function pendingCount(PDO $pdo): int
    {
        $sql = "SELECT COUNT(*) FROM logist_contracts c JOIN
            (SELECT trip_id,contract_type,COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,'$.logist_contract.issuer')),'planex') issuer,MAX(id) id FROM logist_contracts GROUP BY trip_id,contract_type,issuer) latest ON latest.id=c.id
            WHERE c.status='pending'";
        return (int)$pdo->query($sql)->fetchColumn();
    }

    public static function trips(PDO $pdo, array $actor): array
    {
        $role = (string)($actor['role_code'] ?? '');
        $userId = (int)($actor['user_id'] ?? 0);
        self::assertCurrentLogist($pdo, $userId, $role);
        $trips = self::withTripReadScope($role, static fn(): array => DocumentGeneratorService::listDocumentTrips($pdo));
        return array_values(array_filter($trips, static function(array $trip) use ($pdo, $actor, $role, $userId): bool {
            return self::isLogist($role)
                ? (int)($trip['responsible_user_id'] ?? 0) === $userId
                : WasteTripService::canAccessTrip($pdo, $trip, $actor);
        }));
    }

    public static function executors(PDO $pdo, int $userId, string $role, array $actor): array
    {
        $rows = DocumentGeneratorService::listAccessibleExecutors($pdo, $userId, $role);
        $known = array_fill_keys(array_map(static fn(array $row): int => (int)$row['crew_id'], $rows), true);
        // A manager may contract an assigned trip even when the crew's component
        // records belong to another employee. Only add crews of their own trips.
        foreach (self::trips($pdo, $actor) as $trip) {
            $crewId = (int)($trip['route_executor_id'] ?? 0);
            if ($crewId <= 0 || isset($known[$crewId])) continue;
            $assigned = self::withAssignedExecutorScope($role,
                static fn(): ?array => DocumentGeneratorService::loadAccessibleExecutor($pdo, $crewId, $userId, $role));
            if ($assigned === null) continue;
            $rows[] = $assigned;
            $known[$crewId] = true;
        }
        return $rows;
    }

    public static function create(PDO $pdo, array $company, int $companyId, int $userId, string $role, array $actor, array $input): array
    {
        $issuer = (string)($input['issuer'] ?? self::ISSUER_PLANEX);
        if (!in_array($issuer, [self::ISSUER_PLANEX,self::ISSUER_MG], true)) throw new RuntimeException('Выберите юридическое лицо договора.');
        $tripId = (int)($input['trip_id'] ?? 0);
        self::assertCurrentLogist($pdo, $userId, $role);
        $trip = self::withTripReadScope($role, static fn(): ?array => WasteTripService::fetchTrip($pdo, $tripId, false));
        if (!$trip || (self::isLogist($role)
            ? (int)($trip['responsible_user_id'] ?? 0) !== $userId
            : !WasteTripService::canAccessTrip($pdo, $trip, $actor))) {
            throw new RuntimeException('Рейс не найден или недоступен.');
        }
        $type = (string)($input['contract_type'] ?? '');
        $templateType = match ($type) {
            'lease' => 'vehicle_lease_crew',
            'sublease' => 'carrier_sublease_crew',
            default => throw new RuntimeException('Выберите вид договора.'),
        };
        $crew = (int)($trip['route_executor_id'] ?? 0);
        $chosen = (int)($input['route_executor_id'] ?? 0);
        if ($crew > 0 && $chosen !== $crew) throw new RuntimeException('Исполнитель рейса изменился. Откройте форму заново.');
        $assignedCrew = $crew > 0;
        if ($crew <= 0) $crew = $chosen;
        if ($crew <= 0) throw new RuntimeException('Выберите действующего исполнителя рейса.');
        $executor = $assignedCrew
            ? self::withAssignedExecutorScope($role,
                static fn(): ?array => DocumentGeneratorService::loadAccessibleExecutor($pdo, $crew, $userId, $role))
            : DocumentGeneratorService::loadAccessibleExecutor($pdo, $chosen, $userId, $role);
        if ($executor === null) {
            throw new RuntimeException('Выберите действующего исполнителя рейса.');
        }
        $start = self::startDate($trip);
        if ($start === '') throw new RuntimeException('У рейса отсутствует дата начала.');
        if ((string)($input['start_date'] ?? '') !== $start) throw new RuntimeException('Начало рейса изменилось. Откройте форму заново.');
        $finish = (new \DateTimeImmutable($start))->modify('+7 days')->format('Y-m-d');
        if ((string)($input['finish_date'] ?? '') !== $finish) throw new RuntimeException('Дата окончания должна быть через 7 дней после начала рейса.');
        $price = str_replace([' ', "\u{00a0}", ','], ['', '', '.'], trim((string)($input['price'] ?? '')));
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $price) || (float)$price <= 0) throw new RuntimeException('Укажите положительную ставку.');
        $vat = (string)($input['vat_mode'] ?? '');
        if (!in_array($vat, ['Без НДС', 'С НДС'], true)) throw new RuntimeException('Выберите режим НДС.');
        $template = null;
        foreach (DocumentGeneratorService::listTemplates($pdo, true) as $item) {
            if ((string)$item['document_type'] !== $templateType) continue;
            if ($template !== null) throw new RuntimeException('Для вида договора найдено несколько активных шаблонов.');
            $template = $item;
        }
        if (!$template) throw new RuntimeException('Актуальный шаблон договора не найден.');
        $params = ['contract_date'=>$start,'start_date'=>$start,'finish_date'=>$finish,'price'=>$price,'vat_mode'=>$vat];
        $contractCompany = $issuer === self::ISSUER_MG ? array_replace($company, self::mgCompany()) : $company;
        $prepared = $assignedCrew
            ? self::withAssignedExecutorScope($role, static fn(): array => self::withTripReadScope($role,
                static fn(): array => DocumentGeneratorService::prepareFromTrip($pdo, $contractCompany, $companyId, $userId, $role, (int)$template['id'], $tripId, $params, null, $crew)))
            : self::withTripReadScope($role, static fn(): array => DocumentGeneratorService::prepareFromTrip($pdo, $contractCompany, $companyId, $userId, $role, (int)$template['id'], $tripId, $params, null, $crew));
        if (!($prepared['ok'] ?? false)) throw new RuntimeException(implode(' ', $prepared['errors'] ?? ['Договор не прошёл проверку.']));
        $businessId = (int)($trip['business_id'] ?? 0);
        if ($issuer === self::ISSUER_MG) {
            $number = 'А-' . $businessId;
            $prepared['values']['contract.number'] = $number;
            $prepared['snapshot']['document']['number'] = $number;
            $prepared['snapshot']['parameters']['contract_number'] = $number;
        }
        $active = $prepared['template'];
        $templatePath = DocumentService::resolveStoredPath($companyId, (string)$active['stored_path']);
        if (!$templatePath || !hash_equals((string)$active['sha256'], hash_file('sha256', $templatePath) ?: '')) {
            throw new RuntimeException('Контрольная сумма актуального шаблона не совпадает.');
        }
        $mgTemplate = $issuer === self::ISSUER_MG ? self::mgTemplate($type) : null;
        if ($businessId <= 0) throw new RuntimeException('Не найден ID рейса.');
        $lockName = 'erp_logist_contract_' . substr(hash('sha256', $companyId . ':' . $tripId . ':' . $type), 0, 24);
        $lock = $pdo->prepare('SELECT GET_LOCK(?,10)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Договор этого рейса уже формируется. Повторите позже.');
        $path = null;
        try {
            $v = $pdo->prepare('SELECT COALESCE(MAX(version_no),0)+1 FROM logist_contracts WHERE trip_id=? AND contract_type=?');
            $v->execute([$tripId,$type]);
            $version = (int)$v->fetchColumn();
            $relativeDir = sprintf('companies/%d/logist-contracts/%s', $companyId, date('Y/m'));
            $absoluteDir = storage_path($relativeDir);
            if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0775, true) && !is_dir($absoluteDir)) throw new RuntimeException('Не удалось создать каталог договора.');
            $relativePath = $relativeDir . '/' . bin2hex(random_bytes(16)) . '.pdf';
            $path = storage_path($relativePath);
            LogistContractPdfService::render($mgTemplate[0] ?? $templatePath, $prepared['values'], $prepared['request_values'], $path, $issuer === self::ISSUER_PLANEX);
            $sha = hash_file('sha256', $path) ?: '';
            if ($sha === '') throw new RuntimeException('Не удалось проверить PDF договора.');
            $snapshot = $prepared['snapshot'];
            $snapshot['logist_contract'] = ['type'=>$type,'version'=>$version,'trip_id'=>$tripId,'business_id'=>$businessId,'issuer'=>$issuer];
            if ($mgTemplate !== null) $snapshot['logist_contract']['template'] = ['file'=>$mgTemplate[1], 'sha256'=>$mgTemplate[2]];
            $name = DocumentGeneratorService::contractDownloadName($businessId, (string)($snapshot['driver']['full_name'] ?? ''), $templateType, 'pdf');
            $pdo->beginTransaction();
            $currentQuery = $pdo->prepare('SELECT * FROM waste_trips WHERE id=? AND deleted_at IS NULL FOR UPDATE');
            $currentQuery->execute([$tripId]);
            $current = $currentQuery->fetch(PDO::FETCH_ASSOC);
            if (!$current || (int)$current['lock_version'] !== (int)$trip['lock_version']
                || (int)($current['route_executor_id'] ?? 0) !== (int)($trip['route_executor_id'] ?? 0)) {
                throw new RuntimeException('Рейс изменился во время формирования договора. Откройте форму заново.');
            }
            if ((int)($trip['route_executor_id'] ?? 0) === 0) {
                self::assignExecutorAndCost($pdo, $current, $crew, $price, $vat, $actor);
            }
            $stmt = $pdo->prepare('INSERT INTO logist_contracts(trip_id,business_id,contract_type,version_no,template_id,template_version_id,route_executor_id,snapshot_json,pdf_path,pdf_name,pdf_sha256,created_by_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$tripId,$businessId,$type,$version,(int)$active['template_id'],(int)$active['version_id'],$crew,json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$relativePath,$name,$sha,$userId]);
            $id = (int)$pdo->lastInsertId();
            $pdo->commit();
            $notificationWarning = null;
            try { self::notifyConfiguredGroup($pdo, $id, $businessId, $version, $type, $userId); }
            catch (Throwable $error) {
                $notificationWarning = 'Договор сохранён, но уведомление в MAX не отправлено: ' . $error->getMessage();
                error_log('Logist contract MAX notification failed for #' . $id . ': ' . $error->getMessage());
            }
            $created = self::get($pdo, $id, $userId, false);
            $created['notification_warning'] = $notificationWarning;
            return $created;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($path && is_file($path)) @unlink($path);
            throw $error;
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    public static function get(PDO $pdo, int $id, int $userId, bool $owner, ?string $issuerScope = null): array
    {
        $stmt = $pdo->prepare('SELECT c.*,u.full_name AS logist_name FROM logist_contracts c LEFT JOIN users u ON u.id=c.created_by_user_id WHERE c.id=? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (!$owner && (int)$row['created_by_user_id'] !== $userId)) throw new RuntimeException('Договор не найден.');
        $row['snapshot'] = self::decodeSnapshot($row);
        if ($issuerScope !== null && self::issuer($row) !== $issuerScope) throw new RuntimeException('Договор не найден.');
        return $row;
    }

    public static function versions(PDO $pdo, array $row, int $userId, bool $owner): array
    {
        $sql = 'SELECT id,version_no,status,review_reason,created_at FROM logist_contracts WHERE trip_id=? AND contract_type=? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,\'$.logist_contract.issuer\')),\'planex\')=?';
        if (!$owner) $sql .= ' AND created_by_user_id=' . (int)$userId;
        $sql .= ' ORDER BY version_no DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([(int)$row['trip_id'],(string)$row['contract_type'],self::issuer($row)]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function review(PDO $pdo, int $id, int $reviewer, string $decision, string $reason): void
    {
        if (!in_array($decision, ['approved','rejected'], true)) throw new RuntimeException('Выберите решение.');
        $reason = trim($reason);
        if ($decision === 'rejected' && ($reason === '' || mb_strlen($reason) > 1000)) throw new RuntimeException('Укажите причину отказа до 1000 символов.');
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT trip_id,contract_type,status FROM logist_contracts WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['status'] !== 'pending') throw new RuntimeException('Договор уже рассмотрен или не найден.');
            $issuerQuery = $pdo->prepare('SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,\'$.logist_contract.issuer\')),\'planex\') FROM logist_contracts WHERE id=?');
            $issuerQuery->execute([$id]);
            $issuer = (string)$issuerQuery->fetchColumn();
            $latest = $pdo->prepare('SELECT MAX(id) FROM logist_contracts WHERE trip_id=? AND contract_type=? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json,\'$.logist_contract.issuer\')),\'planex\')=?');
            $latest->execute([(int)$row['trip_id'],(string)$row['contract_type'],$issuer]);
            if ((int)$latest->fetchColumn() !== $id) throw new RuntimeException('Этот договор заменён новой версией.');
            $pdo->prepare('UPDATE logist_contracts SET status=?,review_reason=?,reviewed_by_user_id=?,reviewed_at=NOW() WHERE id=?')
                ->execute([$decision,$decision === 'rejected' ? $reason : null,$reviewer,$id]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public static function pdfPath(array $row, int $companyId): string
    {
        $path = DocumentService::resolveStoredPath($companyId, (string)$row['pdf_path']);
        if (!$path || !hash_equals((string)$row['pdf_sha256'], hash_file('sha256', $path) ?: '')) {
            throw new RuntimeException('PDF договора недоступен или повреждён.');
        }
        return $path;
    }

    public static function startDate(array $trip): string
    {
        foreach (['actual_start_date','planned_start_date','planned_start_date_from'] as $key) {
            $value = substr((string)($trip[$key] ?? ''),0,10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return $value;
        }
        return '';
    }

    private static function decodeSnapshot(array $row): array
    {
        $snapshot = json_decode((string)$row['snapshot_json'], true);
        return is_array($snapshot) ? $snapshot : [];
    }

    private static function isLogist(string $role): bool
    {
        return in_array($role, ['logist', 'senior_logist', 'custom_role'], true);
    }

    private static function assertCurrentLogist(PDO $pdo, int $userId, string $role): void
    {
        if (!self::isLogist($role)) return;
        $access = AccessRuntime::current();
        if (!$access->isActive() || !$access->canAccessPage('company.logistics.contracts')
            || $access->membershipId() === null
            || DocumentGeneratorService::resolveActorTenantUserId($pdo, $access->membershipId(), $userId) !== $userId) {
            throw new RuntimeException('Рейсы недоступны текущему логисту.');
        }
    }

    private static function withTripReadScope(string $role, callable $read): mixed
    {
        if (!self::isLogist($role)) return $read();
        // Legacy sync rows may have been created by the owner. Read them here,
        // then expose only trips assigned to the authenticated tenant user.
        $access = AccessRuntime::current();
        $scopes = [];
        foreach (['client','contractor','vehicle_unit','driver','linear_trip','waste_trip'] as $entity) {
            $scopes[$entity] = $entity === 'waste_trip' ? EffectiveAccess::SCOPE_ALL : $access->dataScope($entity);
        }
        AccessRuntime::setCurrent(EffectiveAccess::member(
            (int)$access->membershipId(), (int)$access->companyId(),
            ['company.logistics.contracts'=>true], $scopes, $role
        ));
        try {
            return $read();
        } finally {
            AccessRuntime::setCurrent($access);
        }
    }

    private static function withAssignedExecutorScope(string $role, callable $read): mixed
    {
        if (!self::isLogist($role)) return $read();
        $access = AccessRuntime::current();
        $scopes = [];
        foreach (['client','contractor','vehicle_unit','driver','linear_trip','waste_trip'] as $entity) {
            $scopes[$entity] = in_array($entity, ['contractor','vehicle_unit','driver'], true)
                ? EffectiveAccess::SCOPE_ALL : $access->dataScope($entity);
        }
        AccessRuntime::setCurrent(EffectiveAccess::member(
            (int)$access->membershipId(), (int)$access->companyId(),
            ['company.logistics.contracts'=>true], $scopes, $role
        ));
        try {
            return $read();
        } finally {
            AccessRuntime::setCurrent($access);
        }
    }

    private static function assignExecutorAndCost(PDO $pdo, array $trip, int $crew, string $price, string $vat, array $actor): void
    {
        if (in_array((string)$trip['status'], ['completed', 'cancelled'], true)) {
            throw new RuntimeException('В завершённом рейсе нельзя назначить исполнителя.');
        }
        if ((string)($trip['legal_entity_code'] ?? '') === 'mg_logistic') {
            throw new RuntimeException('Для рейса ООО «МГ Логистик» себестоимость не заполняется.');
        }
        if (WasteTripService::hasPreservedSettlements($trip)) {
            throw new RuntimeException('По рейсу сохранены прежние взаиморасчёты. Исполнителя и ставку нужно согласовать в карточке рейса.');
        }
        $contractor = $pdo->prepare('SELECT contractor_id FROM crews WHERE id=?');
        $contractor->execute([$crew]);
        $chosenContractor = (int)$contractor->fetchColumn();
        if ((int)($trip['carrier_contractor_id'] ?? 0) > 0
            && $chosenContractor !== (int)$trip['carrier_contractor_id']) {
            throw new RuntimeException('У выбранного исполнителя другой подрядчик. Проверьте перевозчика в рейсе.');
        }
        $tripId = (int)$trip['id'];
        $targetCents = self::moneyCents($price);
        $oldPayments = WasteTripCarrierPaymentService::fetchForTrip($pdo, $tripId);
        if ($oldPayments !== []) {
            $sum = $pdo->prepare('SELECT SUM(amount) FROM waste_trip_carrier_payments WHERE waste_trip_id=?');
            $sum->execute([$tripId]);
            if (self::moneyCents((string)$sum->fetchColumn()) !== $targetCents) {
                throw new RuntimeException('Ставка договора отличается от существующей себестоимости рейса. Проверьте расчёты в карточке рейса.');
            }
        }
        if (!empty($trip['no_markup'])) {
            $sale = WasteTripCustomerPaymentService::fetchForTrip($pdo, $tripId);
            if (WasteTripCarrierPaymentService::noMarkupCents($sale) !== $targetCents) {
                throw new RuntimeException('В рейсе «Без наценки» ставка договора должна совпадать с суммой продажи.');
            }
        }
        $update = $pdo->prepare("UPDATE waste_trips SET route_executor_id=?,status=IF(status='searching_executor','executor_assigned',status),updated_by_user_id=?,updated_by_role=?,lock_version=lock_version+1 WHERE id=? AND route_executor_id IS NULL");
        $update->execute([$crew, (int)$actor['user_id'], (string)$actor['role_code'], $tripId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Исполнитель рейса изменился. Откройте форму заново.');
        if ($oldPayments === []) {
            if (!empty($trip['no_markup'])) {
                WasteTripCarrierPaymentService::synchronizeNoMarkup($pdo, $tripId, $actor);
            } else {
                $payment = WasteTripCarrierPaymentService::parseRows([[
                    'amount'=>$price, 'payment_method'=>'cashless',
                    'vat_rate'=>$vat === 'Без НДС' ? '' : 'unknown',
                    'condition_type'=>'after_end', 'days_count'=>'7', 'days_kind'=>'working',
                ]], true);
                WasteTripCarrierPaymentService::store($pdo, $tripId, $payment, $actor);
            }
        }
        FinanceObligationService::syncWasteTrip($pdo, $tripId);
        $audit = $pdo->prepare('INSERT INTO waste_trip_audit_log(waste_trip_id,action,before_json,after_json,actor_user_id,actor_role) VALUES(?,?,?,?,?,?)');
        $audit->execute([
            $tripId, 'update',
            json_encode(['trip'=>['route_executor_id'=>null,'status'=>$trip['status']],'carrier_payments'=>$oldPayments], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            json_encode(['trip'=>['route_executor_id'=>$crew,'status'=>$trip['status']==='searching_executor'?'executor_assigned':$trip['status']],'executor_sync_disabled'=>true,'manual_route_executor_id'=>$crew,'carrier_cost'=>$price,'reason'=>'logist_contract'], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            (int)$actor['user_id'], (string)$actor['role_code'],
        ]);
    }

    private static function moneyCents(string $amount): int
    {
        $normalized = LinearRouteService::parseAmount($amount);
        if ($normalized === null) throw new RuntimeException('Некорректная ставка перевозчика.');
        [$whole, $fraction] = explode('.', $normalized, 2);
        return (int)$whole * 100 + (int)$fraction;
    }

    private static function notifyConfiguredGroup(PDO $pdo, int $id, int $businessId, int $version, string $type, int $userId): void
    {
        $key = 'logist.contract.created';
        $rule = $pdo->prepare('SELECT is_enabled,chat_config_id,message_template,message_format,notify FROM max_event_rules WHERE event_key=?');
        $rule->execute([$key]);
        $settings = $rule->fetch(PDO::FETCH_ASSOC);
        if (!$settings || !(int)$settings['is_enabled'] || (int)$settings['chat_config_id'] <= 0) {
            throw new RuntimeException('Настройте событие «Договор логиста — создан» и выберите чат на вкладке «События» в настройках MAX.');
        }
        $name = $pdo->prepare('SELECT full_name FROM users WHERE id=?');
        $name->execute([$userId]);
        $event = MaxEventCatalog::event($key);
        $template = MaxEventCatalog::currentTemplate($key, (string)($settings['message_template'] ?: $event['template']));
        $format = MaxEventCatalog::formatForTemplate($key, (string)$settings['message_format'], $template);
        $message = MaxEventCatalog::render($key, $template, $format, [
            'trip'=>(string)$businessId,
            'version'=>(string)$version,
            'contract_type'=>$type === 'lease' ? 'Аренда' : 'Субаренда',
            'logist'=>(string)($name->fetchColumn() ?: '—'),
            'url'=>'https://plan-ex.ru' . app_url('/company/document-generator/logist-contracts?open=' . $id),
        ]);
        (new MaxMessagingService($pdo))->sendToChat((int)$settings['chat_config_id'], $message, $format, (bool)$settings['notify'], 'event', $userId);
    }
}
