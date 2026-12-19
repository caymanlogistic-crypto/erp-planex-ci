<?php

declare(strict_types=1);

namespace App\Service {
    function imap_headerinfo($mailbox, int $message): object
    {
        return (object) [
            'from' => [(object) ['mailbox' => 'statements', 'host' => $message === 1 ? 'bank.example' : 'other.example']],
            'subject' => '=?Windows-1251?B?' . base64_encode(mb_convert_encoding('Выписка по счёту', 'Windows-1251', 'UTF-8')) . '?=',
        ];
    }

    function imap_mime_header_decode(string $value): array
    {
        if (preg_match('/^=\?([^?]+)\?B\?([^?]+)\?=$/', $value, $parts)) {
            return [(object) ['charset' => $parts[1], 'text' => base64_decode($parts[2], true)]];
        }
        return [(object) ['charset' => 'default', 'text' => $value]];
    }

    function imap_uid($mailbox, int $message): int { return $message; }
    function imap_fetch_overview($mailbox, int $message, int $flags): array { return []; }

    function imap_fetchstructure($mailbox, int $message, int $flags): object
    {
        return (object) ['dparameters' => [(object) ['attribute' => 'filename', 'value' => 'sent-2026-12-15.xlsx']]];
    }

    function imap_fetchbody(string $workbook, int $message, string $part, int $flags): string
    {
        if ($part !== '1' || $flags !== FT_PEEK) {
            throw new \RuntimeException('Expected single-part attachment fetched without marking the email read.');
        }
        return file_get_contents($workbook);
    }

    final class BankFinanceService
    {
        public static function importParsedData(\PDO $pdo, array $parsed, string $source, string $uid, string $filename, string $hash): array
        {
            if ($source !== 'imap' || $filename !== 'sent-2026-12-15.xlsx'
                || $parsed['type'] !== 'sber' || $parsed['account_number'] !== '40702810000000000001'
                || $parsed['transactions'][0]['credit_amount'] !== '50.00'
                || $parsed['daily_balances'][0]['closing_balance'] !== '150.00') {
                throw new \RuntimeException('Unexpected data sent from the mail importer.');
            }
            return ['status' => 'imported'];
        }
    }
}

namespace {
    defined('FT_PEEK') || define('FT_PEEK', 2);
    require_once __DIR__ . '/../app/Service/BankStatementFileStore.php';
    require_once __DIR__ . '/../app/Service/BankStatementXlsxParser.php';
    require_once __DIR__ . '/../app/Service/HardenedBankStatementImapImporter.php';

    $account = '40702810000000000001';
    $rows = [
        5 => ['M5' => $account],
        7 => ['C7' => 'За период с 14 декабря 2026 г.', 'P7' => '14 декабря 2026 г.'],
        12 => ['B12' => '2026-12-14 15:02:46', 'N12' => '50.0', 'O12' => '1', 'Q12' => '01'],
        14 => ['D14' => '40702'],
        17 => ['L17' => '100.0'],
        18 => ['H18' => '0.0', 'L18' => '50.0'],
        19 => ['L19' => '150.0'],
    ];
    $sheet = '<worksheet><sheetData>';
    foreach ($rows as $number => $row) {
        $sheet .= '<row r="' . $number . '">';
        foreach ($row as $coordinate => $value) {
            $sheet .= '<c r="' . $coordinate . '" t="inlineStr"><is><t>' . $value . '</t></is></c>';
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData></worksheet>';

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'planex_mail_' . bin2hex(random_bytes(6));
    mkdir($root);
    $workbook = $root . DIRECTORY_SEPARATOR . 'test.xlsx';
    try {
        $zip = new ZipArchive();
        if ($zip->open($workbook, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Cannot create a test workbook.');
        }
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="' . $account . '" id="1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="1" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        $importer = new App\Service\HardenedBankStatementImapImporter([
            'bank_code' => 'sber',
            'sender_filter' => 'statements@bank.example',
            'subject_filter' => 'выписка',
        ]);
        $filter = new ReflectionMethod($importer, 'matchesSberMessage');
        if (!$filter->invoke($importer, $workbook, 1) || $filter->invoke($importer, $workbook, 2)) {
            throw new RuntimeException('Sber sender or MIME subject filtering failed.');
        }
        $pdo = new class extends PDO { public function __construct() {} };
        $store = new App\Service\BankStatementFileStore($root);
        $process = new ReflectionMethod($importer, 'processEmail');
        $result = $process->invoke($importer, $workbook, 1, $pdo, 'INBOX', $store);
        $hash = hash_file('sha256', $workbook);
        if (($result['attachments'][0]['status'] ?? '') !== 'imported' || $store->verifiedPath($hash) === null) {
            throw new RuntimeException('Sber mail attachment was not imported: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        }
    } finally {
        foreach (glob($root . '/bank-statements/*.xlsx') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($root . '/bank-statements')) {
            rmdir($root . '/bank-statements');
        }
        if (is_file($workbook)) {
            unlink($workbook);
        }
        rmdir($root);
    }

    echo "SBER_BANK_STATEMENT_MAIL_IMPORT=PASS\n";
}
