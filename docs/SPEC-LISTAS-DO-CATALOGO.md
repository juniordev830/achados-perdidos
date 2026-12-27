# Listas no catálogo JSON local

O relatório não deve apresentar um catálogo saudável ou vazio quando a estrutura JSON não representa uma lista.

- A raiz é um objeto; `itens` é um array JSON, inclusive quando vazio.
- Cada item é um objeto e `historico` é um array JSON de objetos.
- Um objeto com chaves numéricas não equivale a uma lista.
- Em erro, os comandos locais não emitem relatório parcial nem alteram o arquivo. O formato válido e o contrato de chamadas PHP em memória permanecem iguais.

## Resumo restrito a contagens (CLI)

- `resumo --somente-contagens=sim` mantém a validação completa, filtros e corte histórico inclusivo.
- A saída JSON contém exclusivamente `total`, `pendentes`, `devolvidos` e `encontrados_no_futuro`; os futuros ficam fora do total.
- Outros comandos, valores diferentes de `sim` e opções repetidas são recusados sem saída parcial. Nenhuma consulta modifica o catálogo.
- A projeção é feita na CLI, sem mudar a API ou o formato padrão.

A CLI também recusa campos JSON duplicados no mesmo objeto, inclusive nomes equivalentes após decodificação de escapes. A validação acontece antes de ler resultados, gerar backup ou substituir o arquivo; o erro não inclui o nome ou valor duplicado. Objetos independentes podem usar os mesmos nomes.
