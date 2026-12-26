<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/ReturnReceipt.php';

$catalogue = [
  'itens' => [[
    'id' => 'obj-1',
    'status' => 'devolvido',
    'encontrado_em' => '2026-11-01',
    'devolvido_em' => '2026-11-04',
    'historico' => [
      ['evento' => 'encontrado', 'data' => '2026-11-01'],
      ['evento' => 'devolvido', 'data' => '2026-11-04'],
    ]
  ]]
];

$receipt = ReturnReceipt::build($catalogue, 'obj-1');
if ($receipt['status'] !== 'devolvido' ||
    $receipt['referencia'] !== ReturnReceipt::build($catalogue, 'obj-1')['referencia'] ||
    array_key_exists('name', $receipt)) {
    throw new RuntimeException('Recibo inconsistente');
}

function fails(callable $operation): void {
    try { $operation(); }
    catch (InvalidArgumentException $e) { return; }
    throw new RuntimeException('A operação inválida deveria falhar');
}

fails(fn() => ReturnReceipt::build($catalogue, 'id-inexistente'));
$pending = $catalogue;
$pending['itens'][0]['status'] = 'pendente';
fails(fn() => ReturnReceipt::build($pending, 'obj-1'));
$badDate = $catalogue;
$badDate['itens'][0]['devolvido_em'] = '2026-10-30';
fails(fn() => ReturnReceipt::build($badDate, 'obj-1'));
$badHistory = $catalogue;
$badHistory['itens'][0]['historico'] = [];
fails(fn() => ReturnReceipt::build($badHistory, 'obj-1'));

// The CLI consumes a full, bounded catalog, unlike the legacy build helper.
$folder = sys_get_temp_dir() . '/receipt-test-' . bin2hex(random_bytes(8));
mkdir($folder, 0700);
$file = $folder . '/catalog.json';
$link = $folder . '/alias.json';
$run = static function (string $source): array {
    $proc = proc_open([PHP_BINARY, __DIR__ . '/../src/ReturnReceipt.php', $source, 'obj-1'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('CLI failed to start');
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
};
try {
    $full = $catalogue;
    $full['itens'][0]['objeto'] = 'Objeto fictício';
    $full['itens'][0]['categoria'] = 'objetos';
    $raw = json_encode($full, JSON_THROW_ON_ERROR);
    file_put_contents($file, $raw);
    [$code, $out, $err] = $run($file);
    if ($code !== 0 || $err !== '' || json_decode($out, true, 128, JSON_THROW_ON_ERROR) !== $receipt) {
        throw new RuntimeException('Real catalog receipt should be unchanged');
    }
    $invalid = [];
    if (DIRECTORY_SEPARATOR === '/') {
        symlink($file, $link);
        $invalid[] = [$link, $raw, 'symbolic link'];
    }
    $duplicate = $full;
    $duplicate['itens'][] = $full['itens'][0];
    $objectItems = $full;
    $objectItems['itens'] = (object)$full['itens'];
    $invalid[] = [$file, json_encode($duplicate, JSON_THROW_ON_ERROR), 'duplicate ID'];
    $invalid[] = [$file, json_encode($objectItems, JSON_THROW_ON_ERROR), 'object instead of list'];
    $invalid[] = [$file, str_repeat('x', 2_000_001), 'oversize'];
    $failures = [];
    foreach ($invalid as [$source, $bytes, $reason]) {
        file_put_contents($file, $bytes);
        [$code, $out, $err] = $run($source);
        if ($code !== 2 || $out !== '' || $err === '' ||
            str_contains($err, $folder) || file_get_contents($file) !== $bytes) {
            $failures[] = $reason;
        }
    }
    if ($failures !== []) throw new RuntimeException('Invalid input accepted: ' . implode(', ', $failures));
} finally {
    if (is_link($link)) unlink($link);
    if (is_file($file)) unlink($file);
    rmdir($folder);
}

echo "Recibos de devolução: verificações OK\n";
