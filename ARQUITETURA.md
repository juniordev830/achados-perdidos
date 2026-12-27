# Arquitetura — achados-perdidos

## API Laravel complementar

Consulta paginada e resumo de devoluções sem exposição de campos privados. Consulte [a arquitetura e o contrato da API](laravel/README.md). O domínio e a interface original foram preservados. A API não altera o catálogo local: recebe JSON, verifica conexão direta de loopback e credencial, usa o mesmo parser sem membros JSON duplicados e valida a mesma estrutura da CLI, retornando somente campos aprovados, com `Cache-Control: no-store, private`, inclusive em recusas. O núcleo PHP da CLI mantém a gravação protegida por trava e substituição atômica. Não há serviço público ou autorização por titular remoto.

O resumo compartilhado (CLI e API) calcula totais, taxas, idades e agrupamentos do estado histórico na data de referência, sem modificar o estado registrado. Encontros futuros só entram no contador específico; devoluções futuras são pendências naquele corte.

Durante uma atualização pela CLI, os bytes originais (ou a ausência do catálogo) são capturados sob a trava. Depois de preparar e sincronizar o temporário, a CLI relê o catálogo e aborta se detectar mudança antes da substituição. A trava coordena apenas escritores cooperativos; a comparação não torna a leitura e a renomeação indivisíveis contra editores externos.
