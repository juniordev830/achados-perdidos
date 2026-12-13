<?php
declare(strict_types=1);

use App\Http\Controllers\ReportController;
use App\Http\Middleware\AuthenticateReports;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Routing\Route;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = [
    'GET|HEAD up' => [HealthCheck::class, false],
    'POST api/relatorios/consulta' => [ReportController::class.'@search', true],
    'POST api/relatorios/resumo' => [ReportController::class.'@summary', true],
];
$actual = [];
foreach ($app->make('router')->getRoutes() as $route) {
    /** @var Route $route */
    $methods = $route->methods();
    sort($methods, SORT_STRING);
    $key = implode('|', $methods).' '.$route->uri();
    if (isset($actual[$key])) {
        fwrite(STDERR, "Rota duplicada no contrato HTTP: $key\n");
        exit(1);
    }
    $actual[$key] = [
        $route->getActionName(),
        in_array(AuthenticateReports::class, $app->make('router')->gatherRouteMiddleware($route), true),
    ];
}

ksort($actual, SORT_STRING);
if ($actual !== $expected) {
    fwrite(STDERR, "O contrato HTTP mudou. Atualize a lista apenas após revisar métodos, rotas, ações e autenticação.\n");
    fwrite(STDERR, json_encode($actual, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    exit(1);
}

echo "Contrato HTTP confirmado: saúde independente e dois relatórios autenticados.\n";
