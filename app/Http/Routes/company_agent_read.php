<?php
declare(strict_types=1);

require_once base_path('app/Http/Controllers/Company/AgentReadController.php');
$agentRead = new \App\Http\Controllers\Company\AgentReadController($config, $db);
$router->get('/company/agent-read/trips', [$agentRead, 'trips'], 'company.trips.waste');
$router->get('/company/agent-read/trips/{id}', [$agentRead, 'trip'], 'company.trips.waste');
$router->get('/company/agent-read/closing-documents', [$agentRead, 'closingDocuments'], ['company.documents.trip_closing', 'company.documents.trip_closing_registry']);
$router->get('/company/agent-read/contracts', [$agentRead, 'contracts'], ['company.logistics.contracts', 'company.documents.logist_contracts']);
$router->get('/company/agent-read/contracts/{id}/download', [$agentRead, 'contractDownload'], ['company.logistics.contracts', 'company.documents.logist_contracts']);
