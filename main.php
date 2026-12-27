<?php
declare(strict_types=1);

require_once __DIR__ . '/src/CatalogReports.php';

const CATALOG_MAX_BYTES = 2_000_000;

function dateIsValid(string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function items(array $data): array {
    if (!isset($data['itens']) || !is_array($data['itens']) || !array_is_list($data['itens'])) {
        throw new InvalidArgumentException('Catalogo precisa de lista de itens');
    }
    return $data['itens'];
}

function addFound(array $data, string $id, string $name, string $category, string $foundAt): array {
    if (!preg_match('/^[a-z0-9-]{1,50}$/', $id) ||
        trim($name)==='' || strlen($name)>80 ||
        !preg_match('/^[a-z-]{2,30}$/', $category) ||
        !dateIsValid($foundAt)) {
        throw new InvalidArgumentException('Identificador, objeto, categoria ou data invalidos');
    }
    foreach (items($data) as $item) {
        if (($item['id'] ?? null) === $id) throw new InvalidArgumentException('ID duplicado');
    }
    $data['itens'][] = [
        'id' => $id, 'objeto' => trim($name), 'categoria' => $category,
        'encontrado_em' => $foundAt, 'status' => 'pendente',
        'historico' => [['evento' => 'encontrado', 'data' => $foundAt]]
    ];
    return $data;
}

function markReturned(array $data, string $id, string $returnedAt): array {
    if (!dateIsValid($returnedAt)) throw new InvalidArgumentException('Data invalida');
    foreach (items($data) as $index => $item) {
        if (($item['id'] ?? null) !== $id) continue;
        if (($item['status'] ?? null) !== 'pendente') throw new InvalidArgumentException('Item ja devolvido');
        if ($returnedAt < $item['encontrado_em']) throw new InvalidArgumentException('Devolucao anterior ao encontro');
        $data['itens'][$index]['status'] = 'devolvido';
        $data['itens'][$index]['devolvido_em'] = $returnedAt;
        $data['itens'][$index]['historico'][] = ['evento' => 'devolvido', 'data' => $returnedAt];
        return $data;
    }
    throw new InvalidArgumentException('Item nao encontrado');
}

function pending(array $data, string $category='todos'): array {
    $out = array_values(array_filter(items($data), static fn($item): bool =>
        ($item['status'] ?? null) === 'pendente' &&
        ($category === 'todos' || ($item['categoria'] ?? null) === $category)));
    usort($out, static fn($left,$right): int =>
        [$left['encontrado_em'], $left['id']] <=> [$right['encontrado_em'], $right['id']]);
    return $out;
}

function readData(string $file): array {
    if (!file_exists($file) && !is_link($file)) return ['itens' => []];
    return CatalogReports::read($file);
}

// The .lock suffix belongs to the writer protocol, not to catalog or backup files.
function requireCatalogDestination(string $file): void {
    $name = basename($file);
    if (DIRECTORY_SEPARATOR === '\\') $name = rtrim($name, " .");
    if (str_ends_with(strtolower($name), '.lock')) {
        throw new InvalidArgumentException('Nome reservado para trava do catalogo');
    }
}

function requireWritableCatalog(string $file): void {
    clearstatcache(true, $file);
    $stat = @lstat($file);
    if ($stat === false) return; // New catalog.
    if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
        throw new RuntimeException('Destino precisa ser arquivo regular com um unico link fisico');
    }
}

function requireCatalogLock(string $path, $handle): void {
    clearstatcache(true, $path);
    $stat = fstat($handle);
    $current = @lstat($path);
    if ($stat === false || $current === false || ($stat['mode'] & 0170000) !== 0100000 ||
        ($current['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 ||
        $current['nlink'] !== 1 || $stat['size'] !== 0 || $current['size'] !== 0 ||
        $stat['dev'] !== $current['dev'] || $stat['ino'] !== $current['ino']) {
        throw new RuntimeException('Trava precisa ser arquivo regular vazio com um unico link fisico');
    }
}

function publishData(string $file, string $json, bool $replace, ?callable $beforeReplace = null): void {
    requireCatalogDestination($file);
    $directory = dirname($file);
    if (!is_dir($directory)) throw new RuntimeException('Pasta de destino nao existe');
    if ($replace) requireWritableCatalog($file);
    $temp = @tempnam($directory, '.achados-');
    if ($temp === false) throw new RuntimeException('Falha ao criar temporario');
    try {
        if (realpath(dirname($temp)) !== realpath($directory)) throw new RuntimeException('Temporario fora do destino');
        $handle = @fopen($temp, 'wb');
        if ($handle === false) throw new RuntimeException('Falha de gravacao');
        try {
            if (fwrite($handle, $json) !== strlen($json) || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('Falha de gravacao');
            }
        } finally {
            fclose($handle);
        }
        // Recheck immediately before replacing the name. A stable hard-link
        // alias would otherwise retain the previous bytes after success.
        if ($replace) {
            requireWritableCatalog($file);
            if ($beforeReplace !== null) $beforeReplace();
        }
        if (!($replace ? @rename($temp, $file) : @link($temp, $file))) {
            throw new RuntimeException('Falha de gravacao; backup requer destino novo');
        }
    } finally {
        if (file_exists($temp)) unlink($temp);
    }
}

function saveData(string $file, array $data, ?callable $beforeReplace = null): void {
    CatalogReports::validate($data);
    $json = json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    if (strlen($json) > CATALOG_MAX_BYTES) {
        throw new RuntimeException('A alteracao excede o limite de 2 MB; o catalogo anterior foi preservado');
    }
    publishData($file, $json, true, $beforeReplace);
}

function backupData(string $from, string $to): void {
    $json = CatalogReports::readBytes($from);
    CatalogReports::decode($json);
    publishData($to, $json, false);
}

// Compare exact bytes; absent source and valid empty JSON are different states.
function catalogSnapshot(string $file): ?string {
    clearstatcache(true, $file);
    if (!file_exists($file) && !is_link($file)) return null;
    return CatalogReports::readBytes($file);
}

// Stable sidecar while catalog is atomically renamed. Use a private directory.
function updateDataFile(string $file, callable $change): void {
    requireCatalogDestination($file);
    // Validate the destination only after acquiring the stable sidecar.
    // A competing rename can detach an inode during an unlocked lstat.
    $lockPath = $file . '.lock';
    clearstatcache(true, $lockPath);
    $existing = @lstat($lockPath);
    if ($existing !== false && (($existing['mode'] & 0170000) !== 0100000 ||
        $existing['nlink'] !== 1 || $existing['size'] !== 0)) {
        throw new RuntimeException('Trava precisa ser arquivo regular vazio com um unico link fisico');
    }
    // fopen('c') creates files with 0666 minus umask. Restrict permissions
    // from the first open (without modifying permissions on existing files).
    $mask = umask();
    umask($mask | 0077);
    try {
        $lock = @fopen($lockPath, 'c');
    } finally {
        umask($mask);
    }
    if ($lock === false) throw new RuntimeException('Falha ao abrir trava do catalogo');
    try {
        requireCatalogLock($lockPath, $lock);
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Falha ao bloquear catalogo');
        try {
            requireCatalogLock($lockPath, $lock);
            requireWritableCatalog($file);
            $original = catalogSnapshot($file);
            $data = $original === null ? ['itens' => []] : CatalogReports::decode($original);
            $updated = $change($data);
            saveData($file, $updated, static function () use ($file, $original): void {
                // Reject edits by non-cooperating writers detected before
                // publication. This cannot make the check/rename atomic.
                if (catalogSnapshot($file) !== $original) {
                    throw new RuntimeException('Catalogo alterado durante a gravacao; confira os dados e tente novamente');
                }
            });
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        fclose($lock);
    }
}

function selfTest(): void {
    $empty = ['itens' => []];
    $one = addFound($empty, 'id-1', 'Guarda-chuva', 'acessorios', '2026-11-07');
    $two = addFound($one, 'id-2', 'Garrafa', 'objetos', '2026-11-08');
    if (count(pending($two)) !== 2 || count(pending($two,'objetos')) !== 1) throw new RuntimeException('Filtro incorreto');
    $returned = markReturned($two, 'id-1', '2026-11-08');
    if (count(pending($returned)) !== 1 || count($returned['itens'][0]['historico']) !== 2) throw new RuntimeException('Devolucao incorreta');
    if (count(pending($two)) !== 2) throw new RuntimeException('Original alterado');
    try { markReturned($returned, 'id-1', '2026-11-08'); throw new RuntimeException('Falhou'); }
    catch (InvalidArgumentException $e) {}
    try { addFound($two, 'id-1', 'Outro', 'acessorios', '2026-11-08'); throw new RuntimeException('Falhou'); }
    catch (InvalidArgumentException $e) {}
}

try {
    if (($argv[1] ?? '') === '--self-test') {
        selfTest(); echo "5 verificacoes OK\n"; exit(0);
    }
    $command = $argv[1] ?? '';
    $file = $argv[2] ?? '';
    if ($file === '') throw new InvalidArgumentException('Informe o arquivo JSON');
    if ($command === 'backup' && count($argv) === 4) {
        backupData($file, $argv[3]);
    } elseif ($command === 'adicionar' && count($argv) === 7) {
        updateDataFile($file, static fn(array $data): array =>
            addFound($data, $argv[3], $argv[4], $argv[5], $argv[6]));
    } elseif ($command === 'devolver' && count($argv) === 5) {
        updateDataFile($file, static fn(array $data): array =>
            markReturned($data, $argv[3], $argv[4]));
    } elseif ($command === 'pendentes' && (count($argv) === 3 || count($argv) === 4)) {
        echo json_encode(pending(readData($file), $argv[3] ?? 'todos'), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    } elseif ($command === 'todos' && count($argv) === 3) {
        echo json_encode(items(readData($file)), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    } else {
        throw new InvalidArgumentException('Uso: php main.php adicionar ARQUIVO ID OBJETO CATEGORIA DATA | devolver ARQUIVO ID DATA | pendentes ARQUIVO [CATEGORIA] | todos ARQUIVO | backup ARQUIVO DESTINO');
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Erro: '.$e->getMessage()."\n");
    exit(2);
}
