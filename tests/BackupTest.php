<?php
declare(strict_types=1);
function callCli(array $args): array {
    $process = proc_open([PHP_BINARY, ...$args], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); return [proc_close($process),$out,$err];
}
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$dir = sys_get_temp_dir().'/achados-backup-'.bin2hex(random_bytes(8));
mkdir($dir,0700); $file="$dir/catalog.json"; $backup="$dir/backup.json";
$cli=__DIR__.'/../main.php';
try {
    check(callCli([$cli,'adicionar',$file,'item-1','Objeto ficticio','objetos','2026-12-24'])[0]===0,'insert');
    $before=file_get_contents($file);
    check(callCli([$cli,'backup',$file,$backup])[0]===0,'backup published');
    check(file_get_contents($backup)===$before && file_get_contents($file)===$before,'bytes preserved');
    check((fileperms($backup)&077)===0,'private backup');
    check(callCli([$cli,'backup',$file,$backup])[0]===2 && file_get_contents($backup)===$before,'exclusive destination');
    check(callCli([$cli,'devolver',$file,'item-1','2026-12-24'])[0]===0,'return');
    check(json_decode(callCli([$cli,'pendentes',$backup])[1],true)[0]['id']==='item-1','recover via backup');
    $bad="$dir/bad.json"; file_put_contents($bad,'{"itens":[{}]}');
    check(callCli([$cli,'adicionar',$bad,'new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject malformed catalog before update');
    check(file_get_contents($bad)==='{"itens":[{}]}','preserve malformed');
    check(callCli([$cli,'backup',$bad,"$dir/new.json"])[0]===2 && !file_exists("$dir/new.json"),'reject corrupt backup');
    symlink($backup,"$dir/link.json");
    check(callCli([$cli,'todos',"$dir/link.json"])[0]===2,'reject symlink');
    check(callCli([$cli,'adicionar',"$dir/link.json",'new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject link write');
    check(is_link("$dir/link.json") && file_get_contents($backup)===$before,'preserve link and target');
    check(callCli([__DIR__.'/../reports.php','resumo',"$dir/link.json"])[0]===2,'report rejects link');
    symlink($backup,"$dir/other.json.lock");
    check(callCli([$cli,'adicionar',"$dir/other.json",'new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject lock link');
    check(!file_exists("$dir/other.json") && file_get_contents($backup)===$before,'preserve lock target');
    check(glob("$dir/.achados-*")===[],'no temporary files');
    echo "PASS: validated exclusive backup, recovery and unsafe catalog rejection\n";
} finally { foreach (glob("$dir/*") as $path) unlink($path); rmdir($dir); }
