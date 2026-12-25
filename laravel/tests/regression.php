<?php
declare(strict_types=1);
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

putenv('CACHE_STORE=array');
$testToken = bin2hex(random_bytes(32));
putenv('REPORTS_API_TOKEN='.$testToken);
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
set_exception_handler(function (Throwable $error): void { fwrite(STDERR, (string) $error); exit(1); });
$checks = 0;
function http(string $method, string $uri, int $status, ?string $body = null, ?callable $verify = null, array $server = []) {
    global $kernel, $checks, $testToken;
    $request = Request::create($uri, $method, [], [], [], $server + ['HTTP_ACCEPT'=>'application/json', 'CONTENT_TYPE'=>'application/json', 'HTTP_AUTHORIZATION'=>'Bearer '.$testToken], $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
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
foreach (['/api/relatorios/consulta'=>$body, '/api/relatorios/resumo'=>$summary] as $uri=>$reportBody) {
    http('POST',$uri,403,$reportBody,null,['REMOTE_ADDR'=>'192.0.2.10']);
    http('POST',$uri,403,$reportBody,null,['HTTP_X_FORWARDED_FOR'=>'127.0.0.1']);
    http('POST',$uri,403,$reportBody,null,['HTTP_FORWARDED'=>'for=192.0.2.11']);
    http('POST',$uri,403,$reportBody,null,['HTTP_X_REAL_IP'=>'192.0.2.11']);
    http('POST',$uri,200,$reportBody,fn ($r) => $r->headers->hasCacheControlDirective('no-store'),
        ['REMOTE_ADDR'=>'::1']);
    http('POST',$uri,401,$reportBody,fn ($r) => $r->headers->get('WWW-Authenticate') === 'Bearer',
        ['HTTP_AUTHORIZATION'=>'']);
    http('POST',$uri,401,$reportBody,null,['HTTP_AUTHORIZATION'=>'Bearer '.bin2hex(random_bytes(32))]);
    http('POST',$uri,401,$reportBody,null,['HTTP_AUTHORIZATION'=>'Basic '.$testToken]);
}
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
