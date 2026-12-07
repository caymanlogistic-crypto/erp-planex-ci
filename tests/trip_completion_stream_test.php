<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/app/Http/Controllers/Company/TripCompletionController.php';

use App\Http\Controllers\Company\TripCompletionController;

if (($argv[1]??'')==='child') {
    ob_start(static fn(string $body):string=>$body);
    ob_start(static fn(string $body):string=>$body);
    $controller=(new ReflectionClass(TripCompletionController::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(TripCompletionController::class,'streamDownload'))->invoke($controller,$argv[2]);
    exit;
}

$source=tempnam(sys_get_temp_dir(),'trip_stream_source_');
$output=tempnam(sys_get_temp_dir(),'trip_stream_output_');
if ($source===false || $output===false) throw new RuntimeException('Cannot create stream test files');
try {
    $file=fopen($source,'wb');
    if ($file===false) throw new RuntimeException('Cannot write stream source');
    try {
        $chunk=str_repeat('x',1024*1024);
        for ($i=0;$i<48;$i++) {
            if (fwrite($file,$chunk)!==strlen($chunk)) throw new RuntimeException('Incomplete stream source');
        }
    } finally { fclose($file); }

    $process=proc_open(
        [PHP_BINARY,'-d','memory_limit=32M',__FILE__,'child',$source],
        [['pipe','r'],['file',$output,'wb'],['pipe','w']],$pipes
    );
    if (!is_resource($process)) throw new RuntimeException('Cannot start stream child');
    fclose($pipes[0]);
    $errors=stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $status=proc_close($process);
    if ($status!==0) throw new RuntimeException('Binary stream failed under 32M limit: '.$errors);
    if (filesize($output)!==filesize($source) || hash_file('sha256',$output)!==hash_file('sha256',$source)) {
        throw new RuntimeException('Binary stream was truncated or changed');
    }
    echo "TRIP_COMPLETION_STREAM=PASS 48MB binary response under 32MB PHP limit\n";
} finally {
    @unlink($source);
    @unlink($output);
}
