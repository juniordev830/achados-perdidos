# Achados e Perdidos

**Navegação** · [Funcionalidades](#funcionalidades) · [Cadastro e devolução](#cadastro-e-devolução) · [Relatórios locais](#relatórios-locais) · [Código e estudo](docs/ENGENHARIA_REVERSA.md)

MVP em PHP 8.2+ para registrar objetos encontrados em ambientes comunitários sem incluir dados pessoais de proprietários.

## Funcionalidades

- Cadastro de objetos com identificador, descrição genérica, categoria e data.
- Lista de pendentes, registro de devoluções e histórico preservado.
- Validação de IDs, datas e devoluções; persistência JSON por substituição atômica e bloqueio de escrita entre processos CLI. O destino é conferido sob a trava antes da leitura e imediatamente antes da substituição, evitando observações instáveis de aliases entre escritores cooperativos. Uma alteração recusada pode deixar o arquivo de trava vazio.
- Relatórios somente leitura com filtros por status, categoria, período e texto, além de ordenação e paginação.
- Indicadores históricos por data de referência: pendências, devoluções, taxa de devolução, idade das pendências e distribuições por categoria/mês.
- Histórico cronológico de encontros e devoluções.
- CSV com neutralização de células que podem ser interpretadas como fórmulas em planilhas.

## Mapa de arquitetura

<!-- mapa-arquitetura: referencia-2026-12-17 -->
```mermaid
flowchart TD
  subgraph painel["ACHADOS E PERDIDOS · ESCRITA E CONSULTA LOCAL"]
    direction TB
    cadastro("Cadastro, devolução e backup<br/>Trava, comparação de bytes e recusa aliases · main.php")
    leitura("Consulta, CSV e resumo de contagens<br/>Opções validadas · reports.php")
    operacao("Relatórios de operação · erros discretos<br/>operations.php")
    acesso("Loopback, autenticação e privacidade<br/>Middleware Laravel")
    http("Relatórios via Laravel<br/>ReportController.php")
    regras("Validação e consultas<br/>Resumo por data de referência<br/>src/CatalogReports.php")
    json("Catálogo local<br/>JSON sem campos repetidos")
    backup("Cópia exata validada<br/>arquivo novo")
    cadastro -->|lê e grava com trava| json
    cadastro -->|valida antes de gravar| regras
    cadastro -->|backup exclusivo| backup
    leitura -->|lê sem alterar| json
    leitura -->|aplica filtros| regras
    operacao -->|lê sem alterar| json
    acesso -->|autoriza consulta local| http
    http -->|valida JSON sem chaves repetidas e catálogo recebido| regras
  end
  style painel fill:#e4e8fb,stroke:#9b8cba,color:#232642
  classDef card fill:#f1f3ff,stroke:#8b80ad,color:#222440,stroke-width:1.4px
  class cadastro,leitura,operacao,acesso,http,regras,json,backup card
  linkStyle default stroke:#796394,stroke-width:1.5px
```

A [CLI de cadastro](main.php) grava o JSON local; as [consultas](reports.php) e os [relatórios operacionais](operations.php) são somente leitura. O [controlador Laravel](laravel/app/Http/Controllers/ReportController.php) consulta os dados enviados no pedido usando [regras compartilhadas](src/CatalogReports.php), sem escrever no arquivo da CLI.

A [API Laravel](laravel/README.md) exige conexão direta de loopback e token configurado. O campo opcional `filtros` deve ser um objeto JSON quando informado; `catalogo.itens` e cada `historico` devem ser listas JSON de objetos, como na CLI. Chaves JSON repetidas em qualquer objeto do corpo HTTP (incluindo filtros, históricos e campos extras) são recusadas por meio do mesmo parser da CLI, mesmo com grafias equivalentes por escapes Unicode. Formatos inválidos retornam HTTP 422, sem gravar o catálogo. Todas as respostas dos relatórios, inclusive erros de autorização e de limite, trazem `Cache-Control: no-store, private`. A API não oferece operações administrativas de escrita e não está preparada para exposição pública.

## Cadastro e devolução

O comando main.php continua responsável pela escrita e é compatível com o arquivo JSON anterior. Uma alteração que faria o JSON gravado ultrapassar 2.000.000 bytes é recusada, sem substituir o catálogo anterior.

    php main.php adicionar dados.json chaves-1 "Chaveiro simples" objetos 2026-11-08
    php main.php adicionar dados.json roupas-1 "Blusa azul" roupas 2026-11-08
    php main.php pendentes dados.json
    php main.php devolver dados.json chaves-1 2026-11-08
    php main.php todos dados.json

## Relatórios locais

O comando reports.php lê o mesmo arquivo JSON sem modificar o catálogo:

    php reports.php lista dados.json --status=pendente --categoria=roupas
    php reports.php lista dados.json --desde=2026-11-01 --ate=2026-11-30 --pagina=1 --limite=20
    php reports.php lista dados.json --busca=chave --ordem=id
    php reports.php resumo dados.json --referencia=2026-11-08
    php reports.php resumo dados.json --referencia=2026-11-08 --somente-contagens=sim
    php reports.php historico dados.json --desde=2026-11-01 --id=chaves-1
    php reports.php csv dados.json --status=devolvido > devolvidos.csv
    php reports.php lista dados.json --status=pendente --metadados=sim
    php reports.php csv dados.json --metadados=sim > metadados.csv
    php reports.php --help

Opções de consulta malformadas, desconhecidas ou repetidas são recusadas com código 2; o diagnóstico não repete o argumento fornecido, evitando exposição de texto privado ou sequências de controle no terminal. Use `--help` para conferir os nomes aceitos.

A saída é JSON, exceto CSV. A exportação CSV inclui somente a página selecionada; use --limite=200 e paginação para conjuntos maiores. Os filtros de datas são inclusivos e se referem ao encontro. O relatório recusa arquivos acima de 2 MB, mais de 20.000 itens, IDs duplicados, datas inválidas e históricos inconsistentes.

Para compartilhar uma página com menos dados, use `--metadados=sim`, apenas
em `lista` e `csv`: a consulta mantém filtros, ordenação e paginação, mas
a saída contém somente ID, categoria, data de encontro, situação e data de
devolução (quando presente). Descrição, histórico e campos adicionais são
omitidos do JSON; no CSV a coluna de descrição desaparece. O termo de busca
ainda pode corresponder à descrição local. IDs, categorias e datas podem
permitir associação: revise a saída antes de compartilhar. A opção não
anonimiza dados. Sem a opção, os formatos anteriores permanecem.

Em `resumo`, `--referencia` define um corte histórico **inclusivo** (por padrão,
o dia atual da CLI). Objetos encontrados após essa data ficam fora de
`total`, das taxas, médias e agrupamentos, mas são contados separadamente
em `encontrados_no_futuro`. Se a devolução ocorreu depois da referência,
o objeto era pendente naquela data, inclusive na média de idade. Uma devolução
no próprio dia da referência já conta como devolvida e entra na média do tempo
de devolução. `por_mes` continua agrupando pelo mês do encontro, não da
devolução. A API de resumo usa o mesmo corte. Para consultar o estado
registrado no catálogo sem corte histórico, use `lista`. Nenhum desses comandos
muda os dados gravados.

Em `historico`, use `--categoria=objetos` para limitar os eventos a uma categoria,
inclusive em combinação com as datas ou com o ID. Sem o filtro, todas as
categorias são incluídas. A opção `--id` retorna somente eventos do objeto com o ID exato. Pode ser
combinado com as datas dos eventos, que são inclusivas. Um ID que não existe
retorna uma lista vazia; omita `--id` para consultar todos os objetos.

A leitura da CLI recusa nomes de campos JSON duplicados em qualquer objeto, inclusive nomes equivalentes após decodificar escapes. Consultas, recibos, backups e alterações recusam catálogos ambíguos sem expor os valores nem substituir o arquivo original. Nomes repetidos em objetos distintos continuam válidos.

No arquivo JSON, `itens` e cada `historico` precisam ser listas (arrays),
não objetos com chaves numéricas. Use `{"itens":[]}` para um catálogo vazio.

## Testes

    php -l main.php
    php -l reports.php
    php -l src/CatalogReports.php
    php -l tests/ReportsTest.php
    php main.php --self-test
    php tests/ConcurrentWritesTest.php
    php tests/ReportsTest.php

O GitHub Actions executa lint, autoteste e as suítes de relatórios, operações e recibos em PHP 8.2, 8.3 e 8.4.

## Privacidade e limites

Não registrar nomes, telefones, fotos pessoais, detalhes identificadores ou descrições que facilitem reivindicação falsa. Verificar propriedade presencialmente antes da devolução. Os exemplos são fictícios. Manter JSON e CSV locais e privados, fora do Git.

A CLI não possui autenticação, servidor público ou SQLite. A API Laravel complementar está em `laravel/` e se limita a relatórios locais. A escrita por `main.php` é serializada entre processos PHP que compartilhem a mesma pasta/arquivo (cria um `.lock` estável junto ao JSON e aplica renomeação atômica). Isso evita perda de registros quando dois comandos CLI escrevem ao mesmo tempo. Antes da substituição, uma nova leitura compara os bytes com a origem observada sob a trava (inclusive ausência do catálogo); mudanças detectadas por editores externos fazem a operação abortar, preservando a versão encontrada. A comparação não é atômica com a renomeação e não coordena outros programas ou armazenamento em rede com travas incompatíveis; o relatório continua local e somente leitura.

O arquivo `.lock` deve estar vazio, ser regular e ter um único link físico;
permanece no disco, então não o apague enquanto houver um comando em execução.
Travas novas usam permissões privadas em POSIX. O sufixo `.lock` é reservado
nas gravações e nos destinos de backup. Alterações também recusam catálogos
com múltiplos links físicos: substituir apenas um dos nomes deixaria
uma versão antiga acessível pelo outro. Consultas e backup independente
continuam disponíveis; use uma cópia validada em destino novo para editar.
A CLI de recibo (`php src/ReturnReceipt.php CATALOGO.json ID`) usa a mesma leitura limitada a 2 MB e validação do catálogo completo que os relatórios: recusa links simbólicos finais, IDs duplicados e objetos JSON onde se esperam listas. O recibo é somente leitura e não comprova a identidade de quem recebeu o objeto. A função de biblioteca `ReturnReceipt::build` conserva o contrato anterior de dados mínimos do recibo.

A inspeção não é atômica contra alterações de caminhos por terceiros. Mantenha o diretório do catálogo privado, com backups do JSON. Os testes executam 24 cadastros concorrentes e 6 tentativas de devolução do mesmo objeto; apenas uma devolução pode ser aceita.

## Diagnósticos operacionais

O comando operations.php é somente leitura e usa o mesmo arquivo JSON:

    php operations.php diagnostico dados.json --referencia=2026-11-08
    php operations.php pendencias dados.json --referencia=2026-11-08 --dias=30
    php operations.php faixas dados.json --referencia=2026-11-08
    php operations.php fluxo dados.json --referencia=2026-11-08
    php operations.php duplicidades dados.json --janela=7

- Diagnóstico: backlog em uma data, faixas de idade, fluxo mensal e potenciais duplicidades.
- Pendências: itens ainda não devolvidos na data escolhida, com idade em dias.
- Fluxo: encontros e devoluções por mês, sem antecipar devoluções futuras.
- Duplicidades: mesma categoria e descrição normalizada, dentro da janela de dias. São apenas sugestões para revisão humana, não exclusões automáticas.
- Limites: até 500 pares sugeridos por consulta; nenhum dado é alterado.

Testes adicionais: php tests/OperationsTest.php e php tests/OperationsCliTest.php.

### Recibo interno anônimo

A classe `src/ReturnReceipt.php` gera um resumo determinístico de uma **devolução concluída** sem solicitar nome, telefone ou assinatura. Ela recusa itens pendentes, datas incoerentes e históricos sem evento de devolução. Trata-se de um registro interno, **não de um comprovante com validade jurídica ou assinatura**.

```bash
php src/ReturnReceipt.php catalogo.json ID-DO-OBJETO
php tests/return_receipt_test.php
```

O código usa somente PHP padrão e lê arquivos locais. O resumo não altera o catálogo. Use `resumo dados.json --categoria=roupas` para calcular apenas os totais, agrupamentos e médias dessa categoria, sem expor fichas individuais. Todo o catálogo ainda é validado. O modo opcional `--somente-contagens=sim` é exclusivo de `resumo` e retorna apenas quatro inteiros (`total`, `pendentes`, `devolvidos`, `encontrados_no_futuro`), sem datas, rótulos de categoria, identificadores, médias ou fichas. Preserva os filtros e o corte histórico; os itens futuros não entram no total. As contagens ainda podem revelar atividade agregada. Sem a opção, o formato anterior é mantido.

## Planejamento técnico

O [roteiro original do primeiro incremento](docs/PRIMEIRO_INCREMENTO.md) foi preservado para histórico e próximos ciclos. A CLI usa PHP e JSON local, sem Laravel ou SQLite. A API Laravel complementar é independente e não usa SQLite.

Os pares de possível duplicidade são gerados em ordem determinística de grupo e devolvidos ordenados por IDs, inclusive quando a análise atinge o limite de 500 pares. A ordem de entrada do catálogo não modifica o relatório para a mesma coleção de itens.

## Código e roteiro de estudo

Como identificar um possível duplicado sem apagar o registro original? O [guia de engenharia reversa](docs/ENGENHARIA_REVERSA.md) reúne o mapa dos módulos e uma pergunta técnica baseada no projeto.

Mantido por [João Junior](https://github.com/juniordev830).

## Integração Laravel 13

A API complementar em `laravel/` oferece somente consulta paginada e resumo, com autenticação por token de integração e saída restrita. Cadastros e devoluções continuam na CLI. Para uso local, siga [instalação, endpoints, autenticação e testes](laravel/README.md).

## Candidato interno e recuperação

Use `php main.php backup arquivo.json copia.json` para uma cópia exclusiva e validada. Gravações recusam catálogos inconsistentes e aliases físicos; a leitura limita bytes no descritor. O ZIP interno é criado exclusivamente com modo privado em POSIX e recusa fontes ligadas física ou simbolicamente. Consulte o [guia do candidato 0.1.2](docs/CANDIDATO.md) para instalação local, recuperação, benchmark e limitações de segurança e licença.
