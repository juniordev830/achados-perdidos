# achados-perdidos — API Laravel 13

Consulta paginada e resumo de devoluções sem exposição de campos privados.

## Instalar e executar

Requer PHP 8.3 ou 8.4, extensões do Laravel e Composer 2. A dependência é `laravel/framework:^13.0`; o `composer.lock` registra a resolução revisada. A aplicação PHP original continua independente.

```sh
cd laravel
composer install --no-interaction --prefer-dist
composer validate --no-check-publish
composer audit
php artisan route:list --json
composer test
php artisan serve --host=127.0.0.1 --port=8000
```

Copie `.env.example` para `.env` somente em instalação nova. Não versione esse arquivo nem segredos. `CACHE_STORE=file` é o padrão para manter o contador de requisições entre chamadas. O diretório `storage/framework/cache/data` precisa ser gravável. `CACHE_STORE=array` é reservado aos testes em processo único; ele não limita chamadas entre processos web.

Use dados fictícios para validar a integração. O token e o catálogo enviado nas
requisições devem ficar no ambiente local; não copie exemplos de produção para
commits ou logs. O token protege apenas os relatórios: não configura identidade
ou permissões de operadores e não torna a API pronta para exposição externa.

## Contrato HTTP

| Método | Rota | Uso |
|---|---|---|
| POST | `/api/relatorios/consulta` | `{"catalogo":{"itens":[]},"filtros":{"status":"pendente","pagina":1,"limite":25}}` |
| POST | `/api/relatorios/resumo` | `{"catalogo":{"itens":[]},"data_referencia":"2026-11-28"}` |

`ReportController` reutiliza `CatalogReports`. A consulta permite apenas `id`, `objeto`, `categoria`, `encontrado_em`, `status` e `devolvido_em` na saída. Protocolos, contatos, documentos e histórico interno não são serializados. O resumo retorna agregados. O campo `data_referencia` é um corte histórico inclusivo: encontros posteriores ficam fora dos totais, taxas, médias e agrupamentos (contados em `encontrados_no_futuro`); devoluções posteriores permanecem pendentes na data escolhida. O agrupamento `por_mes` considera o mês do encontro. Raiz, catálogo e filtros devem ser objetos JSON; itens e históricos devem ser arrays JSON de objetos, nunca objetos com chaves numéricas. A validação estrutural e a rejeição de membros JSON duplicados em qualquer nível do corpo são compartilhadas com a CLI; inclusive nomes equivalentes codificados com escapes Unicode. O limite é de 2 MB. A API não grava, cadastra nem devolve objetos: essas operações continuam no fluxo original.

## Autenticação dos relatórios

As duas rotas exigem `Authorization: Bearer <token>`, inclusive em ambiente local.
Gere um valor aleatório com `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`
e configure `REPORTS_API_TOKEN` no ambiente do servidor ou em um arquivo `.env`
privado. A variável de ambiente vazia ou inválida deixa os relatórios
indisponíveis (503); se o servidor estiver configurado, credenciais incorretas
ou ausentes recebem 401. A rota `/up` não usa essa credencial.

A integração deve manter a credencial em um cliente confiável, do lado do
servidor. Não a coloque em SPA pública, URLs, logs, arquivos versionados nem
dados de exemplo. Para rotacionar, substitua o valor no servidor e nos clientes
autorizados, regenere o cache de configuração se estiver em uso e reinicie os
processos que mantêm a configuração em memória. Não use o servidor de
desenvolvimento fora de loopback; qualquer exposição pela rede exige HTTPS e
revisão da implantação e da política de dados. O token identifica a integração,
não operadores individuais, e não autoriza operações de escrita.

Exemplo local (com a variável já configurada no ambiente do cliente):

```sh
curl -H "Authorization: Bearer ${REPORTS_API_TOKEN}" -H 'Content-Type: application/json' \
  --data '{"catalogo":{"itens":[]},"data_referencia":"2026-11-28"}' \
  http://127.0.0.1:8000/api/relatorios/resumo
```


## Arquitetura e limites

`bootstrap/app.php` registra rotas, respostas JSON de erro e limite de 60 chamadas por minuto por IP. Respostas 429 incluem `Retry-After`. `config/filesystems.php` desativa rotas de upload/download desnecessárias. As rotas desta API não usam Eloquent, sessões, filas, banco ou armazenamento de uploads, pois essas funções não são necessárias ao escopo. As classes do domínio são reutilizadas por autoload do Composer, sem copiar regras.

Entradas inválidas retornam 422, formato não suportado 415 e corpos acima do limite 413 nos endpoints JSON. Erros inesperados não devem expor stack traces: mantenha `APP_DEBUG=false`. Não há CORS personalizado para integrar uma SPA pública. Use o servidor em loopback; publicação exige uma decisão separada sobre identidade de usuários, autorização, TLS, proxy confiável e operação.

## Verificação

`composer test` executa smoke tests e regressões diretamente pelo kernel HTTP. O teste de contrato confirma os métodos, as ações e a autenticação associada aos dois relatórios, sem aplicar essa autenticação ao endpoint de saúde. As regressões cobrem casos válidos e inválidos (inclusive histórico em objeto numérico e membros JSON repetidos no catálogo, filtros e envelope), proteção de saída, limites, loopback IPv4/IPv6, credenciais ausentes/incorretas e cabeçalhos de autorização múltiplos quando expostos pelo transporte, configuração indisponível, 429, cabeçalhos de cache em erros e ausência das rotas de armazenamento. Exceções do executor encerram o processo com código 1. O workflow `Laravel API` instala dependências pelo lock, executa auditoria, lista rotas e roda os testes em PHP 8.3 e 8.4. Com Python 3, execute também `python3 tests/loopback.py`: inicia um servidor PHP em porta local efêmera e armazenamento temporário, valida credenciais, privacidade, validação de estrutura, 429 e persistência do contador de requisições após reiniciar o processo; não usa o catálogo real. A suíte original da raiz continua no workflow existente.

O bootstrap mínimo usa um executor HTTP independente; `composer test` é o comando de teste deste módulo. Não há PHPUnit nem comando `artisan test` instalado aqui.

O Composer resolve as dependências com `config.platform.php=8.3.0` para manter o lock instalável em PHP 8.3 e 8.4. Não use `--ignore-platform-reqs` para contornar incompatibilidades.

O campo `filtros` é opcional, mas quando informado deve ser objeto (não `null`). O campo `catalogo.itens` e o `historico` de cada item devem ser listas JSON de objetos; o catálogo pode estar vazio. Estruturas diferentes retornam HTTP 422.

### Limite da integração local

Os relatórios aceitam apenas conexões diretas de loopback com token. Requisições externas ou com indicadores de encaminhamento `Forwarded`, `Via`, `X-Real-IP` ou quaisquer cabeçalhos `X-Forwarded-*` recebem 403. Um middleware externo à autenticação aplica `Cache-Control: no-store, private` a todas as respostas de relatórios, inclusive recusas e 429. O endpoint de saúde permanece independente. A auditoria registra a decisão e o motivo em campos fixos, sem catálogo, protocolo de devolução ou credenciais. Restrinja o acesso aos logs e defina retenção local.

Mantenha o serviço em 127.0.0.1, sem proxy reverso, túnel ou portas públicas. Um proxy que descarte os cabeçalhos pode parecer um cliente local. Operações de cadastro e devolução são exclusivas da CLI. Um eventual serviço externo exige projeto separado de identidade por operador, autorização, HTTPS e tratamento dos dados pessoais.
