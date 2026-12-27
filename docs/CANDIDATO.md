# Candidato interno local 0.1.2

PHP 8.2+ CLI (sem dependências externas de execução para estes três comandos).
O ZIP contém fontes, documentação, scripts de construção e todos os testes da CLI; não inclui PHP, Laravel ou dependências
Composer. A API complementar permanece no clone e é validada separadamente.
Não há licença autoral declarada: o candidato não autoriza redistribuição comercial.

Com PHP e Python 3 previamente instalados, na raiz do clone:

```sh
python3 scripts/package_candidate.py /tmp/achados-candidato.zip
python3 scripts/test_candidate.py
python3 scripts/benchmark.py
```

O manifesto SHA-256 verifica os arquivos de uma lista explícita. O destino deve
ser novo; em POSIX o arquivo é aberto com modo 0600 ou mais restritivo.
Fontes com links simbólicos ou físicos são recusadas, inclusive pelo
descritor aberto. O teste verifica as permissões, criação exclusiva e
preservação de fixtures ligadas. Duas gerações idênticas são comparadas pelo teste, que extrai e executa
a CLI sem Composer ou rede, preservando os originais. O teste também reconstrói o mesmo ZIP a partir da extração e executa todas as suítes PHP incluídas. O benchmark mede leitura,
validação, cópia e publicação do backup com dados fictícios de 100, 1.000 e 3.000
itens, cinco amostras após aquecimento; não representa latência de produção.

## Relatórios com menos dados

`php reports.php lista arquivo.json --metadados=sim` e a variante CSV
retêm ID, categoria, estado e datas, omitindo descrições e histórico.
A projeção ocorre após a seleção e a paginação; não muda o catálogo.
Não é anonimização: IDs, categorias e datas ainda podem identificar registros.

## Recuperação

`php main.php backup arquivo.json copia.json` valida o conteúdo e copia bytes
exatos, sem sobrescrever o destino. O temporário é sincronizado antes da
publicação por hard link; requer suporte do sistema de arquivos. Para restaurar,
use a cópia como catálogo, ou copie-a para novo arquivo regular, mantendo a
cópia original intacta. Antes de reverter o código, preserve uma cópia validada.
O formato JSON permanece; catálogos antigos inconsistentes passam a ser
recusados nas gravações e precisam de revisão humana, nunca reparo automático.

Use diretórios locais privados, sem links simbólicos finais para catálogo ou
trava e sem alterações externas concorrentes. Gravações exigem catálogo com
um único link físico antes da leitura e novamente antes de substituir o nome.
A CLI compara os bytes lidos sob a trava (ou ausência) com nova leitura após
preparar e sincronizar o temporário. Mudanças detectadas abortam a publicação
sem sobrescrever edição, substituição, criação ou remoção externa. Essa
comparação não é atômica com a renomeação nem coordena editores externos.
Os testes reproduzem os quatro cenários com catálogo fictício e verificam
a preservação dos dados e a possibilidade de repetir a operação.
A trava deve ser vazia, regular, com um único link físico, identificada pelo
descritor após abertura e aquisição. O sufixo `.lock` é reservado a travas e
não pode ser usado em destinos de escrita ou backup. Consultas e cópias
independentes de catálogos com links físicos permanecem disponíveis; elas não
apagam aliases antigos. Esses controles não isolam pastas hostis. O limite de leitura é 2 MB no descritor;
PHP não garante abertura sem seguir links trocados por adversários no intervalo
entre inspeção e abertura. Arquivos novos criados por tempnam, travas e ZIPs são privados em
POSIX; controle ACL no Windows e permissões de cópias antigas. Não há
criptografia, garantia de persistência de diretório após perda de energia ou
verificação remota de titularidade. Não exponha a API à internet. A issue #2 foi encerrada pelo escopo restrito atual, não por aprovação de implantação externa.
