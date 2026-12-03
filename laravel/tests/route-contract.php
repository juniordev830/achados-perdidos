<?php
declare(strict_types=1);

use App\Http\Controllers\ReportController;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Routing\Route;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = [
    'GET|HEAD up' => HealthCheck::class,
    'POST api/relatorios/consulta' => ReportController::class.'@search',
    'POST api/relatorios/resumo' => ReportController::class.'@summary',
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
    $actual[$key] = $route->getActionName();
}

ksort($actual, SORT_STRING);
if ($actual !== $expected) {
    fwrite(STDERR, "O contrato HTTP mudou. Atualize a lista apenas após revisar métodos, rotas e ações.\n");
    fwrite(STDERR, json_encode($actual, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    exit(1);
}

echo "Contrato HTTP confirmado: saúde e dois relatórios.\n";
