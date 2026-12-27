<?php
declare(strict_types=1);
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

putenv('CACHE_STORE=array');
putenv('APP_DEBUG=false');
$testToken = bin2hex(random_bytes(32));
putenv('REPORTS_API_TOKEN='.$testToken);
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
set_exception_handler(function (Throwable $error): void { fwrite(STDERR, (string) $error); exit(1); });
$checks = 0;
function http(string $method, string $uri, int $status, ?string $body = null, ?callable $verify = null, array $server = [], array $headers = []) {
    global $kernel, $checks, $testToken;
    $request = Request::create($uri, $method, [], [], [], $server + ['HTTP_ACCEPT'=>'application/json', 'CONTENT_TYPE'=>'application/json', 'HTTP_AUTHORIZATION'=>'Bearer '.$testToken], $body);
    foreach ($headers as $name=>$values) {
        $request->headers->set($name, $values);
    }
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if (str_starts_with($uri, '/api/relatorios/')
        && (!$response->headers->hasCacheControlDirective('no-store')
            || !$response->headers->hasCacheControlDirective('private'))) {
        throw new RuntimeException("$method $uri: missing report privacy cache directives");
    }
    if ($response->getStatusCode() !== $status || ($verify && !$verify($response))) {
        throw new RuntimeException("$method $uri: expected $status, got ".$response->getStatusCode().' '.$response->getContent());
    }
    $checks++;
    return $response;
}
function payload($response): array { return json_decode($response->getContent(), true, 64, JSON_THROW_ON_ERROR); }

$catalog = ['itens'=>[
    ['id'=>'chave-1','objeto'=>'Chave','categoria'=>'chaves','encontrado_em'=>'2026-11-01','status'=>'pendente',
     'historico'=>[['evento'=>'encontrado','data'=>'2026-11-01']], 'return_reference'=>'segredo', 'contato'=>'privado', 'cpf'=>'privado'],
]];
$body = json_encode(['catalogo'=>$catalog,'filtros'=>(object)[]], JSON_THROW_ON_ERROR);
$summary = json_encode(['catalogo'=>$catalog,'data_referencia'=>'2026-11-28'], JSON_THROW_ON_ERROR);
// Duplicate members are ambiguous, even when an earlier value is ignored
// or an equivalent key is written with a Unicode escape. Reject the entire body.
foreach (['/api/relatorios/consulta'=>$body, '/api/relatorios/resumo'=>$summary] as $uri=>$reportBody) {
    $duplicates = [
        '{"catalogo":null,' . substr($reportBody, 1),
        str_replace('"catalogo":{"itens":', '"catalogo":{"itens":null,"itens":', $reportBody),
        str_replace('"status":"pendente"', '"status":"devolvido","status":"pendente"', $reportBody),
        str_replace('"evento":"encontrado"', '"evento":"devolvido","\u0065vento":"encontrado"', $reportBody),
        str_replace('"cpf":"privado"', '"cpf":{"token":"PRIVATE_SENTINEL","token":"value"}', $reportBody),
    ];
    foreach ($duplicates as $duplicate) {
        http('POST', $uri, 422, $duplicate, static fn($r) =>
            payload($r)['erro'] === 'Catalog contains duplicate JSON members' &&
            !str_contains($r->getContent(), 'PRIVATE_SENTINEL'));
    }
}
http('POST', '/api/relatorios/consulta', 422,
    str_replace('"filtros":{}', '"filtros":{"status":"devolvido","\u0073tatus":"todos"}', $body));
http('POST', '/api/relatorios/resumo', 422,
    str_replace('"data_referencia":"2026-11-28"', '"data_referencia":"2026-11-01","data_referencia":"2026-11-28"', $summary));
// A valid JSON string can contain punctuation that looks like a member.
$punctuated = $catalog;
$punctuated['itens'][0]['objeto'] = 'Objeto, {"status":"pendente","status":"devolvido"}';
http('POST', '/api/relatorios/consulta', 200, json_encode(['catalogo'=>$punctuated], JSON_THROW_ON_ERROR),
    static fn($r) => payload($r)['itens'][0]['objeto'] === $punctuated['itens'][0]['objeto']);
// Separate parser fixtures from the subsequent contract checks; the dedicated
// rate-limit block below still exercises 60 requests and the next denial.
Cache::store('array')->flush();

// A numeric-keyed JSON object decodes to a PHP list in associative mode.
// It must nevertheless be rejected by both report endpoints, just as by the CLI.
foreach (['/api/relatorios/consulta'=>$body, '/api/relatorios/resumo'=>$summary] as $uri=>$reportBody) {
    $malformed = json_decode($reportBody, false, 64, JSON_THROW_ON_ERROR);
    $malformed->catalogo->itens[0]->historico = (object) $malformed->catalogo->itens[0]->historico;
    http('POST', $uri, 422, json_encode($malformed, JSON_THROW_ON_ERROR));
    $malformed->catalogo->itens[0]->historico = [['encontrado', '2026-11-01']];
    http('POST', $uri, 422, json_encode($malformed, JSON_THROW_ON_ERROR));
}
foreach (['/api/relatorios/consulta'=>$body, '/api/relatorios/resumo'=>$summary] as $uri=>$reportBody) {
    http('POST',$uri,403,$reportBody,null,['REMOTE_ADDR'=>'192.0.2.10']);
    http('POST',$uri,403,$reportBody,null,['HTTP_X_FORWARDED_FOR'=>'127.0.0.1']);
    http('POST',$uri,403,$reportBody,null,['HTTP_FORWARDED'=>'for=192.0.2.11']);
    http('POST',$uri,403,$reportBody,null,['HTTP_X_REAL_IP'=>'192.0.2.11']);
    foreach ([
        'HTTP_X_FORWARDED_HOST'=>'example.test', 'HTTP_X_FORWARDED_PROTO'=>'https',
        'HTTP_X_FORWARDED_PORT'=>'443', 'HTTP_X_FORWARDED_PREFIX'=>'/proxy',
        'HTTP_VIA'=>'1.1 proxy.example.test',
    ] as $header=>$value) {
        http('POST',$uri,403,$reportBody,null,[$header=>$value]);
    }
    foreach (['127.0.0.1', '::1', '::ffff:127.0.0.1'] as $peer) {
        http('POST',$uri,200,$reportBody,null,['REMOTE_ADDR'=>$peer]);
    }
    http('POST',$uri,401,$reportBody,fn ($r) => $r->headers->get('WWW-Authenticate') === 'Bearer',
        ['HTTP_AUTHORIZATION'=>'']);
    http('POST',$uri,401,$reportBody,null,['HTTP_AUTHORIZATION'=>'Bearer '.bin2hex(random_bytes(32))]);
    http('POST',$uri,401,$reportBody,null,['HTTP_AUTHORIZATION'=>'Basic '.$testToken]);
    http('POST',$uri,401,$reportBody,null,[],['Authorization'=>['Bearer '.$testToken,'Bearer '.$testToken]]);
    http('POST',$uri,401,$reportBody,null,['HTTP_AUTHORIZATION'=>'Bearer '.$testToken.', Bearer '.$testToken]);
}
http('GET','/api/relatorios/consulta',405);
// No administrative HTTP operation exists, even for a local authenticated client.
foreach (['/api/items', '/api/items/1/return'] as $route) {
    http('POST', $route, 404, '{}');
    http('POST', $route, 404, '{}', null, ['HTTP_AUTHORIZATION'=>'']);
}
config(['reports.api_token'=>null]);
http('POST','/api/relatorios/consulta',503,$body);
http('GET','/up',200,null,null,['HTTP_AUTHORIZATION'=>'']);
config(['reports.api_token'=>'placeholder']);
http('POST','/api/relatorios/consulta',503,$body);
config(['reports.api_token'=>$testToken]);
http('POST','/api/relatorios/consulta',200,$body,fn ($r) => payload($r)['total'] === 1 && !str_contains($r->getContent(),'privado') && !str_contains($r->getContent(),'segredo') && !isset(payload($r)['itens'][0]['historico']));
http('POST','/api/relatorios/resumo',200,json_encode(['catalogo'=>$catalog,'data_referencia'=>'2026-11-28'], JSON_THROW_ON_ERROR),
    fn ($r) => payload($r) == CatalogReports::summary($catalog,'2026-11-28'));
$historicalCatalog = ['itens'=>[
    ['id'=>'demo-1','objeto'=>'Objeto fictício','categoria'=>'objetos','encontrado_em'=>'2026-12-29',
     'status'=>'devolvido','devolvido_em'=>'2027-01-02',
     'historico'=>[['evento'=>'encontrado','data'=>'2026-12-29'],['evento'=>'devolvido','data'=>'2027-01-02']]],
    ['id'=>'demo-2','objeto'=>'Objeto fictício','categoria'=>'objetos','encontrado_em'=>'2027-01-01',
     'status'=>'pendente','historico'=>[['evento'=>'encontrado','data'=>'2027-01-01']]],
]];
http('POST','/api/relatorios/resumo',200,json_encode(['catalogo'=>$historicalCatalog,'data_referencia'=>'2026-12-31'], JSON_THROW_ON_ERROR),
    function ($r) {
        $result = payload($r);
        return $result['total'] === 1 && $result['pendentes'] === 1 && $result['devolvidos'] === 0
            && $result['encontrados_no_futuro'] === 1 && $result['idade_media_pendentes_dias'] === 2
            && $result['tempo_medio_devolucao_dias'] === null && $result['taxa_devolucao_percentual'] === 0
            && $result['por_mes'] === ['2026-12'=>['pendente'=>1,'devolvido'=>0]];
    });

foreach (['[]','{"catalogo":[]}','{"catalogo":{"itens":[]},"filtros":[]}','{','null'] as $invalid) {
    http('POST','/api/relatorios/consulta',422,$invalid);
}
http('POST','/api/relatorios/consulta',422,'{"catalogo":{"itens":[]},"filtros":null}');
http('POST','/api/relatorios/consulta',422,json_encode(['catalogo'=>['itens'=>(object)[0=>$catalog['itens'][0]]]], JSON_THROW_ON_ERROR));
http('POST','/api/relatorios/resumo',422,'{"catalogo":{"itens":{}},"data_referencia":"2026-11-28"}');
http('POST','/api/relatorios/consulta',200,'{"catalogo":{"itens":[]}}',fn($r)=>payload($r)['total']===0);
http('POST','/api/relatorios/resumo',422,'{"catalogo":{"itens":[]},"data_referencia":[]}');
http('POST','/api/relatorios/resumo',422,'{"catalogo":{"itens":[]},"data_referencia":"2026-02-30"}');
http('POST','/api/relatorios/consulta',415,$body,null,['CONTENT_TYPE'=>'text/plain']);
http('POST','/api/relatorios/consulta',413,str_repeat(' ',2000001));
Cache::store('array')->flush();
for ($i=0;$i<60;$i++) http('POST','/api/relatorios/consulta',200,$body);
http('POST','/api/relatorios/consulta',429,$body,fn ($r) => $r->headers->has('Retry-After'));
http('GET','/up',200);
http('PUT','/storage/probe',404);
echo "API regression checks passed: $checks\n";
