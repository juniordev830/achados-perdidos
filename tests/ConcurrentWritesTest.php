<?php
declare(strict_types=1);

// This test launches separate CLI processes: a single-process unit test cannot
// detect lost updates caused by concurrent read-modify-write operations.
function runParallel(array $commands): array
{
    $running = [];
    foreach ($commands as $command) {
        $pipes = [];
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start subprocess');
        }
        fclose($pipes[0]);
        $running[] = [$process, $pipes];
    }

    $results = [];
    foreach ($running as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $results[] = [proc_close($process), $out, $err];
    }
    return $results;
}

if (!function_exists('proc_open')) {
    throw new RuntimeException('proc_open is required to test concurrent CLI writes');
}

$folder = sys_get_temp_dir() . '/achados-lock-' . bin2hex(random_bytes(8));
if (!mkdir($folder, 0700)) {
    throw new RuntimeException('Could not create private temp directory');
}
$file = $folder . '/catalog.json';
$entrypoint = __DIR__ . '/../main.php';

try {
    $commands = [];
    for ($i = 1; $i <= 24; $i++) {
        $commands[] = [
            PHP_BINARY, $entrypoint, 'adicionar', $file, 'item-' . $i,
            'Objeto de teste ' . $i, 'objetos', '2026-11-14',
        ];
    }
    foreach (runParallel($commands) as [$status, $out, $err]) {
        if ($status !== 0) {
            throw new RuntimeException('Concurrent insert failed: ' . $err);
        }
    }
    $data = json_decode((string) file_get_contents($file), true, 128, JSON_THROW_ON_ERROR);
    $ids = array_column($data['itens'], 'id');
    if (count($ids) !== 24 || count(array_unique($ids)) !== 24) {
        throw new RuntimeException('Concurrent writes lost or duplicated catalog entries');
    }

    $returns = array_fill(0, 6, [
        PHP_BINARY, $entrypoint, 'devolver', $file, 'item-1', '2026-11-14',
    ]);
    $successes = 0;
    foreach (runParallel($returns) as [$status, $out, $err]) {
        if ($status === 0) {
            $successes++;
        } elseif ($status !== 2) {
            throw new RuntimeException('Unexpected return exit status ' . $status . ': ' . $err);
        }
    }
    $data = json_decode((string) file_get_contents($file), true, 128, JSON_THROW_ON_ERROR);
    $returned = array_values(array_filter($data['itens'], static fn(array $item): bool =>
        $item['id'] === 'item-1'))[0];
    if ($successes !== 1 || $returned['status'] !== 'devolvido' ||
        count($returned['historico']) !== 2 || count($data['itens']) !== 24) {
        throw new RuntimeException('Concurrent returns did not preserve a single transition');
    }
    // A contender must examine the catalog only after acquiring the sidecar.
    // While holding that lock, temporarily give a valid catalog a second name.
    // This models an unstable link-count observation before the lock, without
    // relying on a particular kernel scheduling window during rename.
    $alias = $folder . '/temporary-alias.json';
    $held = fopen($file . '.lock', 'c');
    if ($held === false || !flock($held, LOCK_EX) || !link($file, $alias)) {
        throw new RuntimeException('Could not prepare lock-order fixture');
    }
    $probe = <<<'PHP'
$entry = $argv[1]; $catalog = $argv[2];
$argv = [$entry, 'todos', $catalog];
ob_start();
require $entry;
ob_end_clean();
echo "ready\n";
fflush(STDOUT);
try {
    updateDataFile($catalog, static fn(array $data): array => $data);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage());
    exit(2);
}
PHP;
    $process = proc_open([PHP_BINARY, '-r', $probe, $entrypoint, $file], [
        1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start lock-order probe');
    try {
        stream_set_timeout($pipes[1], 5);
        $ready = fgets($pipes[1]) === "ready\n";
        // A premature error makes the stderr pipe readable (including EOF).
        $read = [$pipes[2]];
        $write = $except = null;
        $premature = stream_select($read, $write, $except, 1) !== 0;
    } finally {
        unlink($alias);
        flock($held, LOCK_UN);
        fclose($held);
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $probeStatus = proc_close($process);
    if (!$ready || $premature || $probeStatus !== 0 || $out !== '' || $err !== '') {
        throw new RuntimeException('Contender validated the catalog before the lock: ' . $err);
    }

    // Fill a synthetic catalog to the exact byte budget after one valid insertion.
    $data['metadados_de_teste'] = '';
    $next = $data;
    $next['itens'][] = [
        'id' => 'item-limite',
        'objeto' => 'Objeto fictício',
        'categoria' => 'objetos',
        'encontrado_em' => '2026-11-14',
        'status' => 'pendente',
        'historico' => [['evento' => 'encontrado', 'data' => '2026-11-14']],
    ];
    $encode = static fn(array $catalog): string =>
        json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    $data['metadados_de_teste'] = str_repeat('x', 2_000_000 - strlen($encode($next)));
    file_put_contents($file, $encode($data));
    [[$status, $out, $err]] = runParallel([[
        PHP_BINARY, $entrypoint, 'adicionar', $file, 'item-limite',
        'Objeto fictício', 'objetos', '2026-11-14',
    ]]);
    $before = file_get_contents($file);
    if ($status !== 0 || strlen($before) !== 2_000_000) {
        throw new RuntimeException('Exact byte limit should be accepted: ' . $err);
    }

    foreach ([
        [PHP_BINARY, $entrypoint, 'devolver', $file, 'item-limite', '2026-11-14'],
        [PHP_BINARY, $entrypoint, 'adicionar', $file, 'item-excedente',
         'Outro objeto fictício', 'objetos', '2026-11-14'],
    ] as $command) {
        [[$status, $out, $err]] = runParallel([$command]);
        if ($status !== 2 || $out !== '' || !str_contains($err, '2 MB') ||
            file_get_contents($file) !== $before) {
            throw new RuntimeException('Oversized update did not preserve the original catalog');
        }
    }
    if (glob($folder . '/.achados-*') !== []) {
        throw new RuntimeException('Temporary catalog file left behind');
    }

    echo "PASS: 24 concurrent inserts, 6 competing returns, lock-before-validation and byte-limit rollback\n";
} finally {
    if (file_exists($file)) unlink($file);
    if (file_exists($file . '.lock')) unlink($file . '.lock');
    rmdir($folder);
}
