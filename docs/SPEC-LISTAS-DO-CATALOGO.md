# Listas no catálogo JSON local

O relatório não deve apresentar um catálogo saudável ou vazio quando a estrutura JSON não representa uma lista.

- A raiz é um objeto; `itens` é um array JSON, inclusive quando vazio.
- Cada item é um objeto e `historico` é um array JSON de objetos.
- Um objeto com chaves numéricas não equivale a uma lista.
- Em erro, os comandos locais não emitem relatório parcial nem alteram o arquivo. O formato válido e o contrato de chamadas PHP em memória permanecem iguais.
