<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/CatalogReports.php';
require_once __DIR__ . '/../reports.php';

$checks = 0;
$failures = [];
function check(bool $condition, string $message): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) $failures[] = $message;
}
function rejects(callable $callback, string $message): void
{
    global $checks, $failures;
    $checks++;
    try {
        $callback();
        $failures[] = $message . ' (accepted invalid input)';
    } catch (InvalidArgumentException|RuntimeException|JsonException $expected) {
        // Expected rejection.
    }
}
function fixture(): array
{
    return ['itens' => [
        [
            'id' => 'chave-1', 'objeto' => 'Chave azul', 'categoria' => 'objetos',
            'encontrado_em' => '2026-11-01', 'status' => 'pendente',
            'historico' => [['evento' => 'encontrado', 'data' => '2026-11-01']],
        ],
        [
            'id' => 'casaco-2', 'objeto' => 'Casaco cinza', 'categoria' => 'roupas',
            'encontrado_em' => '2026-10-30', 'status' => 'devolvido',
            'devolvido_em' => '2026-11-02',
            'historico' => [
                ['evento' => 'encontrado', 'data' => '2026-10-30'],
                ['evento' => 'devolvido', 'data' => '2026-11-02'],
            ],
        ],
        [
            'id' => 'garrafa-3', 'objeto' => 'Garrafa verde', 'categoria' => 'objetos',
            'encontrado_em' => '2026-11-04', 'status' => 'pendente',
            'historico' => [['evento' => 'encontrado', 'data' => '2026-11-04']],
        ],
    ]];
}

$data = fixture();
check(CatalogReports::validate($data) === $data, 'valid catalog preserved');
check(CatalogReports::validDate('2024-02-29'), 'leap day accepted');
check(!CatalogReports::validDate('2025-02-29'), 'invalid leap day rejected');
check(!CatalogReports::validDate('2026-13-01'), 'invalid month rejected');
check(!CatalogReports::validDate('2026-1-01'), 'non-ISO date rejected');

$all = CatalogReports::search($data);
check($all['total'] === 3, 'search counts all items');
check($all['itens'][0]['id'] === 'casaco-2', 'search sorts by date');
check($all['paginas'] === 1, 'page count');
check(CatalogReports::search($data, ['status' => 'pendente'])['total'] === 2, 'pending filter');
check(CatalogReports::search($data, ['status' => 'devolvido'])['total'] === 1, 'returned filter');
check(CatalogReports::search($data, ['categoria' => 'objetos'])['total'] === 2, 'category filter');
check(CatalogReports::search($data, ['desde' => '2026-11-02'])['total'] === 1, 'start date filter');
check(CatalogReports::search($data, ['ate' => '2026-11-01'])['total'] === 2, 'end date filter');
check(CatalogReports::search($data, ['busca' => 'CHAVE'])['total'] === 1, 'case insensitive search');
check(CatalogReports::search($data, ['busca' => 'garrafa-3'])['total'] === 1, 'search by ID');
check(CatalogReports::search($data, ['busca' => 'sem-match'])['total'] === 0, 'empty search');
check(CatalogReports::search($data, ['pagina' => 2, 'limite' => 2])['itens'][0]['id'] === 'garrafa-3', 'second page');
check(CatalogReports::search($data, ['pagina' => 3, 'limite' => 2])['itens'] === [], 'out of range page');
check(CatalogReports::search($data, ['ordem' => 'id'])['itens'][0]['id'] === 'casaco-2', 'sort by id');
check(CatalogReports::search($data, ['ordem' => 'categoria'])['itens'][2]['categoria'] === 'roupas', 'sort by category');
check(CatalogReports::search($data, ['status' => 'pendente', 'categoria' => 'roupas'])['total'] === 0, 'combined filters');

foreach ([
    ['status' => 'cancelado'], ['categoria' => 'INVÁLIDA'],
    ['desde' => '2026-02-30'], ['ate' => 'yesterday'],
    ['desde' => '2026-11-02', 'ate' => '2026-11-01'],
    ['busca' => str_repeat('x', 81)], ['pagina' => 0],
    ['pagina' => '-1'], ['pagina' => '999999999'],
    ['limite' => 0], ['limite' => 201], ['limite' => 'abc'],
    ['ordem' => 'random'],
] as $invalid) {
    rejects(fn() => CatalogReports::search($data, $invalid), 'invalid search option: ' . json_encode($invalid));
}

$summary = CatalogReports::summary($data, '2026-11-08');
check($summary['total'] === 3, 'summary total');
check($summary['pendentes'] === 2, 'summary pending');
check($summary['devolvidos'] === 1, 'summary returned');
check($summary['taxa_devolucao_percentual'] === 33.33, 'return rate');
check($summary['idade_media_pendentes_dias'] === 5.5, 'pending age');
check($summary['tempo_medio_devolucao_dias'] === 3.0, 'return duration');
check($summary['por_categoria']['objetos']['pendente'] === 2, 'category breakdown');
check($summary['por_mes']['2026-10']['devolvido'] === 1, 'month breakdown');
check($summary['encontrados_no_futuro'] === 0, 'no future found dates');
check(CatalogReports::summary(['itens' => []], '2026-11-08')['taxa_devolucao_percentual'] === 0.0, 'empty summary rate');
check(CatalogReports::summary(['itens' => []], '2026-11-08')['idade_media_pendentes_dias'] === null, 'empty average');
check(CatalogReports::summary($data, '2026-10-01')['encontrados_no_futuro'] === 3, 'future count');
$early = CatalogReports::summary($data, '2026-10-01');
check($early['total'] === 0 && $early['pendentes'] === 0 && $early['devolvidos'] === 0,
    'historical summary excludes all items found after reference');
check($early['taxa_devolucao_percentual'] === 0.0 && $early['idade_media_pendentes_dias'] === null &&
    $early['tempo_medio_devolucao_dias'] === null, 'empty historical summary has no age averages');
check($early['por_categoria'] === [] && $early['por_mes'] === [], 'future items do not create historical groups');

$historical = CatalogReports::summary($data, '2026-11-01');
check($historical['total'] === 2 && $historical['pendentes'] === 2 && $historical['devolvidos'] === 0 &&
    $historical['encontrados_no_futuro'] === 1, 'reference includes same-day find but not future return');
check($historical['taxa_devolucao_percentual'] === 0.0 && $historical['idade_media_pendentes_dias'] === 1.0 &&
    $historical['tempo_medio_devolucao_dias'] === null, 'historical age includes then-pending returned item');
check($historical['por_categoria'] === [
    'objetos' => ['pendente' => 1, 'devolvido' => 0],
    'roupas' => ['pendente' => 1, 'devolvido' => 0],
], 'historical category grouping respects reference');
check($historical['por_mes'] === [
    '2026-10' => ['pendente' => 1, 'devolvido' => 0],
    '2026-11' => ['pendente' => 1, 'devolvido' => 0],
], 'historical found-month grouping respects reference');
$onReturn = CatalogReports::summary($data, '2026-11-02');
check($onReturn['pendentes'] === 1 && $onReturn['devolvidos'] === 1 &&
    $onReturn['taxa_devolucao_percentual'] === 50.0 &&
    $onReturn['tempo_medio_devolucao_dias'] === 3.0, 'same-day return counts as returned');
$historicalCategory = CatalogReports::summary($data, '2026-11-01', 'roupas');
check($historicalCategory['total'] === 1 && $historicalCategory['pendentes'] === 1 &&
    $historicalCategory['devolvidos'] === 0 && $historicalCategory['encontrados_no_futuro'] === 0 &&
    $historicalCategory['idade_media_pendentes_dias'] === 2.0, 'category subset respects historical return status');

rejects(fn() => CatalogReports::summary($data, '2026-11-31'), 'invalid summary date');

$byCategory = json_decode(reportOutput('resumo', $data, ['categoria' => 'roupas', 'referencia' => '2026-11-08']), true, 512, JSON_THROW_ON_ERROR);
check($byCategory['total'] === 1 && $byCategory['devolvidos'] === 1 && $byCategory['pendentes'] === 0, 'summary counts filtered category only');
check(array_keys($byCategory['por_categoria']) === ['roupas'] && array_keys($byCategory['por_mes']) === ['2026-10'], 'category summary groups only matching items');
check(json_decode(reportOutput('resumo', $data, ['categoria' => 'diversos']), true)['total'] === 0, 'no matching category');
rejects(fn() => reportOutput('resumo', ['itens' => []], ['categoria' => '']), 'invalid category even when empty');
$invalidOutsideFilter = $data;
$invalidOutsideFilter['itens'][0]['historico'] = [];
rejects(fn() => reportOutput('resumo', $invalidOutsideFilter, ['categoria' => 'roupas']), 'summary validates items outside filtered category');

$timeline = CatalogReports::timeline($data);
check(count($timeline) === 4, 'timeline includes returns');
check($timeline[0]['evento'] === 'encontrado', 'timeline first event');
check($timeline[3]['id'] === 'garrafa-3', 'timeline chronological order');
check(count(CatalogReports::timeline($data, '2026-11-02', '2026-11-02')) === 1, 'timeline date bounds');
check(CatalogReports::timeline($data, '2027-01-01') === [], 'timeline future empty');
rejects(fn() => CatalogReports::timeline($data, '2026-11-08', '2026-11-01'), 'invalid timeline interval');

$csv = CatalogReports::toCsv($all['itens']);
check(str_contains($csv, 'chave-1,"Chave azul",objetos'), 'CSV row');
check(substr_count($csv, "\n") === 4, 'CSV header plus rows');
$malicious = $data['itens'][0];
$malicious['objeto'] = "  =HYPERLINK(\"bad\")";
$csvInjection = CatalogReports::toCsv([$malicious]);
check(str_contains($csvInjection, "'  =HYPERLINK"), 'CSV formula neutralized');
foreach (['+1+1', '-2+2', '@SUM(1)', "\t=1+1"] as $formula) {
    $malicious['objeto'] = $formula;
    check(str_contains(CatalogReports::toCsv([$malicious]), "'" . $formula), 'CSV formula prefix blocked');
}

$invalidData = $data;
$invalidData['itens'][] = $data['itens'][0];
rejects(fn() => CatalogReports::validate($invalidData), 'duplicate ID');
$invalidData = $data;
$invalidData['itens'][0]['status'] = 'inexistente';
rejects(fn() => CatalogReports::validate($invalidData), 'unknown status');
$invalidData = $data;
$invalidData['itens'][0]['devolvido_em'] = '2026-11-05';
rejects(fn() => CatalogReports::validate($invalidData), 'pending return date');
$invalidData = $data;
$invalidData['itens'][1]['devolvido_em'] = '2026-10-01';
rejects(fn() => CatalogReports::validate($invalidData), 'return before found');
$invalidData = $data;
$invalidData['itens'][1]['historico'][1]['data'] = '2026-11-03';
rejects(fn() => CatalogReports::validate($invalidData), 'tampered history');
$invalidData = $data;
$invalidData['itens'][0]['objeto'] = '';
rejects(fn() => CatalogReports::validate($invalidData), 'empty object');
$invalidData = $data;
$invalidData['itens'][0]['categoria'] = '99';
rejects(fn() => CatalogReports::validate($invalidData), 'invalid category');
rejects(fn() => CatalogReports::validate(['itens' => ['not-an-item']]), 'non-object item');
rejects(fn() => CatalogReports::validate(['itens' => 'string']), 'non-list items');
rejects(fn() => CatalogReports::validate(['itens' => array_fill(0, 20001, [])]), 'oversized catalog');

$options = parseReportOptions(['--status=pendente', '--limite=2']);
check($options['status'] === 'pendente', 'CLI parser status');
check($options['limite'] === '2', 'CLI parser limit');
rejects(fn() => parseReportOptions(['--status=pendente', '--status=todos']), 'duplicate CLI options');
rejects(fn() => parseReportOptions(['--surpresa=1']), 'unknown CLI option');
rejects(fn() => parseReportOptions(['--status']), 'malformed CLI option');
check(str_contains(reportOutput('lista', $data, ['status' => 'pendente']), 'chave-1'), 'CLI JSON listing');
check(str_contains(reportOutput('csv', $data, ['limite' => 1]), 'casaco-2'), 'CLI CSV export');
check(str_contains(reportOutput('resumo', $data, ['referencia' => '2026-11-08']), '33.33'), 'CLI summary');
check(str_contains(reportOutput('historico', $data, []), 'devolvido'), 'CLI history');
rejects(fn() => reportOutput('resumo', $data, ['limite' => '1']), 'CLI summary options');
rejects(fn() => reportOutput('historico', $data, ['status' => 'todos']), 'CLI history options');
rejects(fn() => reportOutput('csv', $data, ['referencia' => '2026-11-08']), 'CLI CSV options');
rejects(fn() => reportOutput('unknown', $data, []), 'unknown CLI command');

$file = tempnam(sys_get_temp_dir(), 'achados-test-');
if ($file === false) throw new RuntimeException('Cannot create test file');
try {
    file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
    $runLocal = static function (string $script, string $command, string ...$options) use ($file): array {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../' . $script, $command, $file, ...$options],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Unable to run local CLI');
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    };
    $fixture = [
        'id' => 'objeto-ficticio', 'objeto' => 'Peça de demonstração', 'categoria' => 'objetos',
        'encontrado_em' => '2026-11-08', 'status' => 'pendente',
        'historico' => [['evento' => 'encontrado', 'data' => '2026-11-08']],
    ];
    $historyObject = $fixture;
    $historyObject['historico'] = (object) $fixture['historico'];
    foreach ([
        ['itens' => new stdClass()],
        ['itens' => (object) [$fixture]],
        ['itens' => [$historyObject]],
    ] as $invalidShape) {
        $raw = json_encode($invalidShape, JSON_THROW_ON_ERROR);
        file_put_contents($file, $raw);
        foreach ([['reports.php', 'lista'], ['operations.php', 'diagnostico']] as [$script, $command]) {
            [$status, $stdout, $stderr] = $runLocal($script, $command);
            check($status === 2 && $stdout === '' && $stderr !== '', 'reject invalid JSON list in ' . $script);
        }
        check(file_get_contents($file) === $raw, 'leave invalid file intact');
    }
    $validJson = json_encode(['itens' => [$fixture]], JSON_THROW_ON_ERROR);
    foreach ([
        '{"itens":[],' . substr($validJson, 1),
        str_replace('"objeto":', '"objeto":"SYNTHETIC-PRIVATE","\\u006fbjeto":', $validJson),
        str_replace('"evento":', '"evento":"invalid","evento":', $validJson),
        '{"extra":{"1":0,"\\u0031":1},' . substr($validJson, 1),
    ] as $ambiguous) {
        file_put_contents($file, $ambiguous);
        foreach ([['reports.php', 'lista'], ['operations.php', 'diagnostico'],
                  ['main.php', 'adicionar', 'extra-id', 'Objeto ficticio', 'objetos', '2026-12-24'],
                  ['main.php', 'backup', $file . '.backup']] as $invocation) {
            [$status, $stdout, $stderr] = $runLocal(...$invocation);
            check($status !== 0 && $stdout === '' && !str_contains($stderr, 'SYNTHETIC-PRIVATE'),
                'ambiguous JSON refused by ' . $invocation[0]);
            check(file_get_contents($file) === $ambiguous, 'ambiguous source preserved');
            check(!file_exists($file . '.backup'), 'ambiguous backup not created');
            if (file_exists($file . '.backup')) unlink($file . '.backup');
            // Isolate each attempt even if the implementation unexpectedly writes.
            file_put_contents($file, $ambiguous);
        }
    }
    if (file_exists($file . '.lock')) unlink($file . '.lock');
    $unambiguous = '{"extra":{"a":"escapes \\" and braces {[]}", "n": [{"a":1},{"a":2}]},' . substr($validJson, 1);
    check(CatalogReports::decode($unambiguous)['itens'] === [$fixture], 'strings and independent objects remain valid');
    file_put_contents($file, '{"itens":[]}');
    [$status, $stdout] = $runLocal('reports.php', 'lista');
    check($status === 0 && json_decode($stdout, true)['total'] === 0, 'real empty list is allowed');
    file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
    check(CatalogReports::read($file) === $data, 'read local JSON');
    $original = file_get_contents($file);
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'resumo', '--referencia=2026-11-01', '--categoria=roupas');
    $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    check($status === 0 && $stderr === '' && $result['total'] === 1 &&
        $result['pendentes'] === 1 && $result['devolvidos'] === 0 &&
        $result['idade_media_pendentes_dias'] === 2,
        'CLI historical summary returns then-pending status, not future return');
    check(file_get_contents($file) === $original, 'historical summary leaves source bytes intact');

    [$status, $stdout, $stderr] = $runLocal(
        'reports.php', 'resumo', '--referencia=2026-11-01', '--categoria=roupas', '--somente-contagens=sim'
    );
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === [
        'total' => 1, 'pendentes' => 1, 'devolvidos' => 0, 'encontrados_no_futuro' => 0,
    ], 'counts-only summary retains historical cutoff and category without dates or labels');
    [$status, $stdout, $stderr] = $runLocal(
        'reports.php', 'resumo', '--referencia=2026-10-01', '--somente-contagens=sim'
    );
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === [
        'total' => 0, 'pendentes' => 0, 'devolvidos' => 0, 'encontrados_no_futuro' => 3,
    ], 'counts-only distinguishes future items from historical totals');
    [$status, $stdout, $stderr] = $runLocal(
        'reports.php', 'resumo', '--categoria=ausente', '--somente-contagens=sim'
    );
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === [
        'total' => 0, 'pendentes' => 0, 'devolvidos' => 0, 'encontrados_no_futuro' => 0,
    ], 'counts-only empty selection contains exactly four integer counts');
    foreach ([
        ['resumo', '--somente-contagens=nao'], ['lista', '--somente-contagens=sim'],
        ['csv', '--somente-contagens=sim'], ['historico', '--somente-contagens=sim'],
        ['resumo', '--somente-contagens=sim', '--somente-contagens=sim'],
    ] as $commandAndFlags) {
        $mode = array_shift($commandAndFlags);
        $flags = $commandAndFlags;
        [$status, $stdout, $stderr] = $runLocal('reports.php', $mode, ...$flags);
        check($status === 2 && $stdout === '' && $stderr !== '', 'reject incompatible counts-only option');
    }
    check(file_get_contents($file) === $original, 'counts-only reports preserve catalog bytes');


    // Malformed CLI arguments must not repeat confidential input or terminal controls.
    foreach (['reports.php' => 'lista', 'operations.php' => 'diagnostico'] as $script => $mode) {
        foreach (["PRIVATE-FIXTURE\033[2J", "--PRIVATE-FIXTURE\033[2J=1"] as $invalid) {
            [$status, $stdout, $stderr] = $runLocal($script, $mode, $invalid);
            check($status === 2 && $stdout === '' && $stderr !== '' &&
                !str_contains($stderr, 'PRIVATE-FIXTURE') && !str_contains($stderr, "\033"),
                'invalid options do not expose user text or terminal controls');
        }
    }
    check(file_get_contents($file) === $original, 'invalid options preserve source bytes');


    $minimized = $data;
    $minimized['itens'][0]['objeto'] = 'PRIVATE-FIXTURE';
    $minimized['itens'][0]['proprietario'] = 'PRIVATE-OWNER';
    $minimized['itens'][0]['historico'][0]['nota'] = 'PRIVATE-NOTE';
    $raw = json_encode($minimized, JSON_THROW_ON_ERROR);
    file_put_contents($file, $raw);
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'lista', '--status=pendente', '--limite=1', '--metadados=sim');
    $result = json_decode($stdout, true);
    check($status === 0 && $stderr === '' && $result === [
        'total' => 2, 'pagina' => 1, 'limite' => 1, 'paginas' => 2,
        'itens' => [['id' => 'chave-1', 'categoria' => 'objetos', 'encontrado_em' => '2026-11-01', 'status' => 'pendente']],
    ], 'metadata listing preserves filtered pagination and omits description and history');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'csv', '--busca=PRIVATE-FIXTURE', '--metadados=sim');
    check($status === 0 && $stderr === '' && $stdout ===
        "id,categoria,encontrado_em,status,devolvido_em\nchave-1,objetos,2026-11-01,pendente,\n",
        'metadata CSV matches search without exposing description');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'csv', '--status=devolvido', '--metadados=sim');
    check($status === 0 && $stderr === '' && str_contains($stdout, 'casaco-2,roupas,2026-10-30,devolvido,2026-11-02'),
        'metadata CSV retains return date');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'csv', '--busca=absent', '--metadados=sim');
    check($status === 0 && $stdout === "id,categoria,encontrado_em,status,devolvido_em\n", 'metadata CSV empty header');
    foreach ([['lista','--metadados='], ['csv','--metadados=nao'], ['resumo','--metadados=sim'], ['historico','--metadados=sim']] as [$mode, $flag]) {
        [$status, $stdout, $stderr] = $runLocal('reports.php', $mode, $flag);
        check($status === 2 && $stdout === '' && $stderr !== '', 'reject invalid metadata option');
    }
    check(file_get_contents($file) === $raw, 'metadata reports preserve source bytes');

    $sameDay = $data['itens'][1];
    $sameDay['encontrado_em'] = '2026-11-04';
    $sameDay['devolvido_em'] = '2026-11-04';
    foreach ($sameDay['historico'] as &$event) {
        $event['data'] = '2026-11-04';
    }
    unset($event);
    $raw = json_encode(['itens' => [$data['itens'][2], $data['itens'][0], $sameDay]], JSON_THROW_ON_ERROR);
    file_put_contents($file, $raw);
    $dayEvents = [
        ['data' => '2026-11-04', 'evento' => 'encontrado', 'id' => 'casaco-2', 'categoria' => 'roupas'],
        ['data' => '2026-11-04', 'evento' => 'devolvido', 'id' => 'casaco-2', 'categoria' => 'roupas'],
        ['data' => '2026-11-04', 'evento' => 'encontrado', 'id' => 'garrafa-3', 'categoria' => 'objetos'],
    ];
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'historico');
    $firstEvent = ['data' => '2026-11-01', 'evento' => 'encontrado', 'id' => 'chave-1', 'categoria' => 'objetos'];
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === [$firstEvent, ...$dayEvents],
        'CLI history sorts by date and ID while keeping found before returned on the same day');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'historico', '--desde=2026-11-04', '--ate=2026-11-04');
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === $dayEvents,
        'CLI history preserves same-day order within inclusive bounds');
    [$status, $stdout, $stderr] = $runLocal(
        'reports.php', 'historico', '--id=casaco-2', '--desde=2026-11-04', '--ate=2026-11-04'
    );
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === array_slice($dayEvents, 0, 2),
        'CLI filters history by exact item ID and inclusive dates');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'historico', '--id=casaco');
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === [], 'partial ID does not match');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'historico', '--categoria=roupas', '--desde=2026-11-04');
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === array_slice($dayEvents, 0, 2),
        'CLI filters historical events by category and date');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'historico', '--categoria=objetos', '--id=casaco-2');
    check($status === 0 && $stderr === '' && json_decode($stdout, true) === [], 'category and ID both apply');
    [$status, $stdout, $stderr] = $runLocal('reports.php', 'historico', '--categoria=');
    check($status === 2 && $stdout === '' && str_contains($stderr, 'Invalid category filter'), 'reject empty category');
    foreach ([['historico', '--id=Casaco 2'], ['lista', '--id=casaco-2']] as [$command, $option]) {
        [$status, $stdout, $stderr] = $runLocal('reports.php', $command, $option);
        check($status === 2 && $stdout === '' && $stderr !== '', 'invalid ID or command returns an error');
    }
    check(file_get_contents($file) === $raw, 'CLI history leaves catalog bytes intact');
    file_put_contents($file, '{invalid');
    rejects(fn() => CatalogReports::read($file), 'reject malformed JSON');
    file_put_contents($file, 'null');
    rejects(fn() => CatalogReports::read($file), 'reject JSON null');
    file_put_contents($file, str_repeat('x', 2_000_001));
    rejects(fn() => CatalogReports::read($file), 'reject large file');
} finally {
    unlink($file);
}
rejects(fn() => CatalogReports::read(sys_get_temp_dir() . '/achados-missing-very-unlikely.json'), 'reject missing file');

if ($failures !== []) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: $failure\n");
    fwrite(STDERR, count($failures) . " failures in $checks checks\n");
    exit(1);
}
echo "PASS: $checks checks\n";
