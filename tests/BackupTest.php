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
    // Hard aliases must never silently split after a successful mutation.
    // Every fixture is created here, inside the private test folder.
    $alias = "$dir/alias.json";
    check(link($file, $alias), 'create catalog hardlink');
    $current = file_get_contents($file);
    check(callCli([$cli,'adicionar',$alias,'alias-new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject mutation through hardlink');
    check(callCli([$cli,'adicionar',$file,'alias-new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject mutation of linked original');
    clearstatcache();
    check(file_get_contents($file)===$current && file_get_contents($alias)===$current &&
        fileinode($file)===fileinode($alias),'preserve linked catalog bytes and identity');
    check(callCli([$cli,'todos',$alias])[0]===0,'read-only hardlink query remains available');
    $copy = "$dir/independent.json";
    check(callCli([$cli,'backup',$alias,$copy])[0]===0 && file_get_contents($copy)===$current,'independent backup');
    clearstatcache();
    check(fileinode($copy)!==fileinode($alias),'backup has separate identity');
    check(callCli([$cli,'adicionar',$copy,'copy-new','Objeto ficticio','objetos','2026-12-24'])[0]===0,'edit independent copy');
    check(file_get_contents($file)===$current && file_get_contents($alias)===$current,'copy edit preserves aliases');

    // Exercise the second check: a link appears after the transaction starts.
    $late = "$dir/late.json";
    $lateAlias = "$dir/late-alias.json";
    check(callCli([$cli,'backup',$file,$late])[0]===0,'prepare callback fixture');
    $lateBefore = file_get_contents($late);
    $callback = <<<'PHP'
$entry = $argv[1]; $catalog = $argv[2]; $alias = $argv[3];
// Load the functions through a read-only command against our fixture.
$argv = [$entry, 'todos', $catalog];
ob_start();
require $entry;
ob_end_clean();
try {
    updateDataFile($catalog, static function (array $data) use ($catalog, $alias): array {
        if (!link($catalog, $alias)) throw new LogicException('fixture link failed');
        return addFound($data, 'late-new', 'Objeto ficticio', 'objetos', '2026-12-24');
    });
    exit(0);
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'link fisico')) exit(3);
    exit(2);
}
PHP;
    check(callCli(['-r',$callback,$cli,$late,$lateAlias])[0]===2,'reject alias created during transaction');
    clearstatcache();
    check(file_get_contents($late)===$lateBefore && file_get_contents($lateAlias)===$lateBefore &&
        fileinode($late)===fileinode($lateAlias),'late alias remains intact');

    // A non-cooperating editor can modify the catalog despite the sidecar.
    // Simulate these changes inside the transform using only local fixtures.
    $externalCallback = <<<'PHP'
$entry = $argv[1]; $catalog = $argv[2]; $scenario = $argv[3];
$argv = [$entry, 'todos', $catalog];
ob_start();
require $entry;
ob_end_clean();
try {
    updateDataFile($catalog, static function (array $data) use ($catalog, $scenario): array {
        if ($scenario === 'delete') {
            if (!unlink($catalog)) throw new LogicException('fixture removal failed');
        } elseif ($scenario === 'replace') {
            file_put_contents($catalog . '.new', '{"itens":[]} ');
            if (!rename($catalog . '.new', $catalog)) throw new LogicException('fixture replacement failed');
        } else {
            file_put_contents($catalog, '{"itens":[]} ');
        }
        return addFound($data, 'local-new', 'Objeto ficticio', 'objetos', '2026-12-24');
    });
    exit(0);
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'alterado durante')) exit(3);
    if (str_contains($error->getMessage(), basename($catalog))) exit(4);
    exit(2);
}
PHP;
    foreach (['edit', 'replace', 'delete', 'create'] as $scenario) {
        $external = "$dir/external-$scenario.json";
        if ($scenario !== 'create') {
            check(callCli([$cli,'backup',$file,$external])[0]===0,'prepare external edit fixture');
        }
        check(callCli(['-r',$externalCallback,$cli,$external,$scenario])[0]===2,'reject external '.$scenario);
        clearstatcache(true, $external);
        if ($scenario === 'delete') {
            check(!file_exists($external), 'preserve external removal');
        } else {
            check(file_get_contents($external)==='{"itens":[]} ', 'preserve external bytes');
        }
        check(callCli([$cli,'adicionar',$external,'retry-new','Objeto ficticio','objetos','2026-12-24'])[0]===0,'safe retry');
    }

    $empty = "$dir/empty";
    touch($empty);
    check(link($empty,"$dir/linked-lock.json.lock"),'create linked sidecar');
    check(callCli([$cli,'adicionar',"$dir/linked-lock.json",'new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject linked lock');
    check(file_get_contents($empty)==='' && !file_exists("$dir/linked-lock.json"),'preserve linked lock');
    file_put_contents("$dir/nonempty.json.lock",'synthetic unrelated file');
    check(callCli([$cli,'adicionar',"$dir/nonempty.json",'new','Objeto ficticio','objetos','2026-12-24'])[0]===2,'reject nonempty lock');
    check(file_get_contents("$dir/nonempty.json.lock")==='synthetic unrelated file' && !file_exists("$dir/nonempty.json"),'preserve nonempty lock');
    check(callCli([$cli,'backup',$file,"$dir/other.lock"])[0]===2 && !file_exists("$dir/other.lock"),'reserve lock name for backup');
    check(callCli([$cli,'adicionar',"$dir/reserved.lock",'new','Objeto ficticio','objetos','2026-12-24'])[0]===2 &&
        !file_exists("$dir/reserved.lock") && !file_exists("$dir/reserved.lock.lock"),'reserve lock name for mutation');
    $priorMask = umask(0022);
    try {
        check(callCli([$cli,'adicionar',"$dir/private.json",'new','Objeto ficticio','objetos','2026-12-24'])[0]===0,'new catalog');
    } finally { umask($priorMask); }
    check((fileperms("$dir/private.json.lock")&077)===0,'new lock private from creation');
    check(glob("$dir/.achados-*")===[],'no temporary files after aliases');
    echo "PASS: validated exclusive backup, recovery, private locks and unsafe catalog rejection\n";
} finally { foreach (glob("$dir/*") as $path) unlink($path); rmdir($dir); }
