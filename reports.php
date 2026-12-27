<?php
declare(strict_types=1);
require_once __DIR__ . '/src/CatalogReports.php';

/** Read-only CLI: never modifies the source catalog. */
function reportUsage(): string
{
    return <<<'HELP'
Uso:
  php reports.php lista ARQUIVO [--status=pendente|devolvido|todos] [--categoria=NOME]
    [--desde=AAAA-MM-DD] [--ate=AAAA-MM-DD] [--busca=TEXTO]
    [--pagina=NUMERO] [--limite=NUMERO] [--ordem=data|id|categoria] [--metadados=sim]
  php reports.php csv ARQUIVO [filtros acima]
  php reports.php resumo ARQUIVO [--referencia=AAAA-MM-DD] [--categoria=NOME] [--somente-contagens=sim]
  php reports.php historico ARQUIVO [--desde=AAAA-MM-DD] [--ate=AAAA-MM-DD] [--id=ID] [--categoria=NOME]

Saida padrao: JSON, exceto csv. Redirecione CSV para um arquivo local privado.
O comando e somente leitura; dados de proprietarios nao devem ser registrados.
HELP;
}

function parseReportOptions(array $args): array
{
    $allowed = ['status', 'categoria', 'desde', 'ate', 'busca', 'pagina', 'limite', 'ordem', 'referencia', 'id', 'metadados', 'somente-contagens'];
    $options = [];
    foreach ($args as $arg) {
        if (!str_starts_with($arg, '--') || !str_contains($arg, '=')) {
            throw new InvalidArgumentException('Opcao invalida; use --nome=valor');
        }
        [$name, $value] = explode('=', substr($arg, 2), 2);
        if (!in_array($name, $allowed, true) || array_key_exists($name, $options)) {
            throw new InvalidArgumentException('Opcao desconhecida ou repetida; consulte --help');
        }
        $options[$name] = $value;
    }
    return $options;
}

function reportOutput(string $command, array $data, array $options): string
{
    if ($command === 'lista' || $command === 'csv') {
        if (array_key_exists('somente-contagens', $options)) {
            throw new InvalidArgumentException('Somente contagens permitido apenas em resumo');
        }
        if (isset($options['id'])) {
            throw new InvalidArgumentException('ID somente para historico');
        }
        if (isset($options['referencia'])) {
            throw new InvalidArgumentException('Referencia somente para resumo');
        }
        $metadataOnly = array_key_exists('metadados', $options);
        if ($metadataOnly && $options['metadados'] !== 'sim') {
            throw new InvalidArgumentException('Use --metadados=sim');
        }
        unset($options['metadados']);
        $result = CatalogReports::search($data, $options);
        if ($metadataOnly) {
            $fields = array_flip(['id', 'categoria', 'encontrado_em', 'status', 'devolvido_em']);
            $result['itens'] = array_map(static fn(array $item): array =>
                array_intersect_key($item, $fields), $result['itens']);
        }
        return $command === 'csv'
            ? CatalogReports::toCsv($result['itens'], $metadataOnly)
            : json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
    if ($command === 'resumo') {
        if (array_diff(array_keys($options), ['referencia', 'categoria', 'somente-contagens']) !== []) {
            throw new InvalidArgumentException('Resumo aceita apenas --referencia, --categoria e --somente-contagens');
        }
        $countsOnly = array_key_exists('somente-contagens', $options);
        if ($countsOnly && $options['somente-contagens'] !== 'sim') {
            throw new InvalidArgumentException('Use --somente-contagens=sim');
        }
        $result = CatalogReports::summary($data, $options['referencia'] ?? date('Y-m-d'), $options['categoria'] ?? null);
        if ($countsOnly) {
            $result = array_intersect_key($result, array_flip([
                'total', 'pendentes', 'devolvidos', 'encontrados_no_futuro',
            ]));
        }
        return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
    if ($command === 'historico') {
        if (array_diff(array_keys($options), ['desde', 'ate', 'id', 'categoria']) !== []) {
            throw new InvalidArgumentException('Historico aceita apenas datas, ID e categoria');
        }
        $result = CatalogReports::timeline(
            $data, $options['desde'] ?? null, $options['ate'] ?? null, $options['id'] ?? null, $options['categoria'] ?? null
        );
        return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
    throw new InvalidArgumentException('Comando desconhecido; consulte --help');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if (($argv[1] ?? '') === '--help' || ($argv[1] ?? '') === '-h') {
            echo reportUsage() . "\n";
            exit(0);
        }
        $command = $argv[1] ?? '';
        $file = $argv[2] ?? '';
        if ($file === '' || !in_array($command, ['lista', 'csv', 'resumo', 'historico'], true)) {
            throw new InvalidArgumentException(reportUsage());
        }
        $options = parseReportOptions(array_slice($argv, 3));
        echo reportOutput($command, CatalogReports::read($file), $options);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Erro: ' . $error->getMessage() . "\n");
        exit(2);
    }
}
