<?php

require_once base_path('app/Service/FeoRequestInteractionService.php');
require_once base_path('app/Service/DocumentTemplateService.php');
require_once base_path('app/Service/DocumentGeneratorService.php');
require_once base_path('app/Http/Controllers/Company/DocumentGeneratorController.php');

$documentGeneratorController = new \App\Http\Controllers\Company\DocumentGeneratorController($config, $db);
$documentCreatePage = 'company.documents.create';
$documentHistoryPage = 'company.documents.history';
$documentTemplatesPage = 'company.documents.templates';
$router->get('/company/document-generator', [$documentGeneratorController, 'index'], $documentCreatePage);
$router->post('/company/document-generator/preview', [$documentGeneratorController, 'preview'], $documentCreatePage);
$router->post('/company/document-generator/generate', [$documentGeneratorController, 'generate'], $documentCreatePage);
$router->get('/company/document-generator/history', [$documentGeneratorController, 'history'], $documentHistoryPage);
$router->post('/company/document-generator/history/download', [$documentGeneratorController, 'downloadHistoryArchive'], $documentHistoryPage);
$router->get('/company/document-generator/generated/{id}/download', [$documentGeneratorController, 'downloadGenerated'], $documentHistoryPage);
$router->get('/company/document-generator/templates', [$documentGeneratorController, 'templates'], $documentTemplatesPage);
$router->post('/company/document-generator/templates/upload', [$documentGeneratorController, 'uploadTemplate'], $documentTemplatesPage);
$router->post('/company/document-generator/templates/{id}/status', [$documentGeneratorController, 'toggleTemplate'], $documentTemplatesPage);
$router->get('/company/document-generator/templates/{templateId}/versions/{versionId}/download', [$documentGeneratorController, 'downloadTemplateVersion'], $documentTemplatesPage);

require_once base_path('app/Service/LogistContractService.php');
require_once base_path('app/Http/Controllers/Company/LogistContractController.php');
$logistContractController = new \App\Http\Controllers\Company\LogistContractController($config, $db);
$router->get('/company/logistics/contracts', [$logistContractController, 'index'], 'company.logistics.contracts');
$router->get('/company/document-generator/logist-contracts', [$logistContractController, 'ownerIndex'], 'company.documents.logist_contracts');
$router->get('/company/document-generator/logist-contracts/mg', [$logistContractController, 'mgIndex'], 'company.documents.logist_contracts_mg');
$router->get('/company/document-generator/logist-contracts/mg/{id}', [$logistContractController, 'mgDetail'], 'company.documents.logist_contracts_mg');
$router->get('/company/document-generator/logist-contracts/mg/{id}/download', [$logistContractController, 'mgDownload'], 'company.documents.logist_contracts_mg');
$router->post('/company/logistics/contracts/prepare', [$logistContractController, 'prepare'], 'company.logistics.contracts');
$router->post('/company/logistics/contracts/create', [$logistContractController, 'create'], 'company.logistics.contracts');
$router->get('/company/logistics/contracts/{id}', [$logistContractController, 'detail'], 'company.logistics.contracts');
$router->get('/company/logistics/contracts/{id}/download', [$logistContractController, 'download'], 'company.logistics.contracts');
$router->post('/company/document-generator/logist-contracts/{id}/review', [$logistContractController, 'review'], 'company.documents.logist_contracts');
