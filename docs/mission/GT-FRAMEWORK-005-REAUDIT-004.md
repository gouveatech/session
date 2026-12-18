# GT-FRAMEWORK-005-REAUDIT-004 — Homologação independente da correção O5

## Retomada

- Parecer: **APROVADO PARA RELEASE v0.1.0**. O cenário O5 foi reproduzido e a guarda impede o `close()` inseguro. Nenhum defeito novo corrigível.
- Candidato funcional: `056a165425891bb70d45744626b5f765865988e1`. Commit documental: `50ebed56b923c3954d56415d58b68b3d162ba7a3` (só adiciona `GT-FRAMEWORK-005-FIX-003.md`).
- Próximo passo: missão de publicação v0.1.0. Esta missão não criou tag, release nem registro no Packagist.

## Escopo

Diff funcional `8fdbdab..056a165` em `src/`: o novo `SessionStoreLifecycleGuard` (+133 linhas), `SessionServiceProvider` (o store do escopo agora é envolvido pela guarda) e a documentação do contrato em `SessionStoreInterface`. `composer.json`, `composer.lock`, README e CHANGELOG não mudaram. Li também `SessionManager`, `SessionMiddleware` e a `ScopeCleanupException` do Core, que são as interações diretas.

A guarda é um decorador do store registrado no escopo. Depois de `abort()` ou `destroy()` ela fica em modo "só descartar": qualquer `close()` vindo do Core é convertido em nova tentativa de `abort()`, e as operações de leitura e escrita passam a falhar. Se o `abort()` falha, o estado de descarte permanece e a limpeza falha de forma visível.

## Evidências preservadas

- CI funcional `50361720184` (head `056a165`) e CI documental `50362254047` (head `50ebed5`): ambas `completed/success`.
- PHPUnit local com `php.ini` limpo: 36 testes e 189 asserções OK em PHP 8.1.25 e 8.5.
- Code Audit (`scan src tests`) e `git-meta 8fdbdab..50ebed5`: 0 achados. Os 2 commits novos têm só a identidade Angelo Gouvea, sem coautoria nem assinatura de IA.

## Teste independente obrigatório (cenário O5)

Montei um store customizado sem PHP nativo, em que o estado só chega ao disco pelo `close()`. O `close()` dele confirma tudo que estiver pendente, e o `abort()` falha para sempre sem liberar o lock. Rodei a pilha real: `HttpKernel`, `SessionMiddleware`, `SessionManager`, a guarda e a limpeza de escopo do Core. O handler altera `n=999` e `leak=PARTIAL` e lança uma exceção com segredo. Resultados idênticos em PHP 8.1.25 e 8.5.

| Item | Evidência | Resultado |
|---|---|---|
| A. Nenhum `close()` inseguro | `close()` do store chamado 0 vezes. O `abort()` foi tentado 3 vezes: middleware, nova tentativa do gerenciador e limpeza do Core | Confirmado |
| B. Nenhuma alteração parcial confirmada | Nenhum arquivo contém `999` nem `PARTIAL` | Confirmado |
| C. Estado persistido intacto | O arquivo da sessão original ficou idêntico, byte a byte, ao de antes da requisição | Confirmado |
| D. Causas preservadas | O reporter do HTTP recebe uma `SessionStorageException` com `getAdditionalCause()` igual à exceção do handler e `getPrevious()` igual à falha do aborto. A `ScopeCleanupException` guarda as duas falhas de limpeza em `cleanupFailures[0]` e `[1]`, e a segunda traz a causa bruta do store | Confirmado |
| E. Resposta HTTP sem segredos | Com abort falhando uma vez e `debug=true`, o corpo é `Session changes could not be discarded safely.`. Nenhum segredo do handler nem do store aparece. Com `debug=false`, `Internal Server Error` | Confirmado (ver O6) |
| F. Recursos liberados com store conforme | Store cujo `abort()` funciona: locks e unlocks 1/1, 0 commits, estado original intacto | Confirmado |
| G. Falhas de limpeza não ocultadas | Com `abort()` persistente a requisição termina em `ScopeCleanupException` e o lock continua sem liberação (1/0), o que fica visível ao chamador | Confirmado |

Controle: na missão anterior (candidato `b2b0af0`, sem guarda), um cenário equivalente com `abort()` persistentemente falho terminou com `999` gravado no arquivo da sessão, porque o Core chamava o `close()` do store.

## Regressões relacionadas

| Caminho | Resultado |
|---|---|
| Commit normal | 1 `close()`, dado `n=2` persistido, sem `abort()`, locks 1/1 |
| Aborto bem-sucedido | 0 commits, arquivo intacto, recurso liberado, resposta 500 |
| Aborto falhando uma vez | A nova tentativa funciona, 0 commits, arquivo intacto, resposta 500 genérica, requisição seguinte normal |
| Aborto persistentemente falho | Cenário O5 acima, inclusive após `close()` do handler, regeneração e invalidação |
| Invalidação | Dado destruído, 0 commits. Invalidação seguida de exceção não restaura o dado |
| Regeneração | Commit normal com ID novo. Regeneração seguida de exceção descarta tudo e não ressuscita o ID antigo |
| Fechamento automático pelo Core | Após commit, a guarda ignora o segundo `close()`. Após descarte, a limpeza vira `abort()` |
| Armazenamento PHP nativo | Normal e com exceção: estado global restaurado e arquivo íntegro. Nativo envolvido por store customizado com `abort()` funcionando: 0 commits |
| Armazenamento personalizado | Coberto pelos itens acima |

## Defeitos

Nenhum defeito do framework identificado.

## Observações e limitações

- **O6.** A guarda encadeia a causa bruta do store na exceção de limpeza (`getPrevious()`), o que é o comportamento pedido para preservar a causa. Se o store colocar um segredo (DSN) na mensagem da própria exceção, ele aparece em `(string)$exception` e em `cleanupFailures`. Isso não chega à resposta HTTP, mas aparece em uma exceção não tratada se a aplicação exibir erros na tela. Logs e `display_errors` devem seguir a regra já registrada: tratar a cadeia como sensível. Não é defeito da guarda.
- **O7. Limitação comprovada.** Se o store customizado delegar ao PHP nativo e o seu `abort()` falhar *sem* chamar `session_abort()`, a sessão nativa continua ativa. O PHP grava `$_SESSION` no fim do processo, e as alterações parciais acabam persistidas (observei isso no meu primeiro teste, antes de usar um store sem PHP nativo). A guarda não chama `close()`, mas não controla o encerramento do PHP. É violação do contrato por implementação externa (`abort()` deve descartar e liberar). O `NativePhpSessionStore` marca `discardOnClose` e não tem esse problema. Falha real do `session_abort()` nativo não consegui provocar.
- **O8.** O contrato reforçado (liberar recursos, `abort()` repetível) está no docblock de `SessionStoreInterface`. O README ainda descreve só "descartar alterações parciais". É complemento opcional, não impede a publicação.

## Não testado

- Falha real e persistente do `session_abort()` nativo.
- PHP-FPM com carga, handlers diferentes de `files` e PHP 8.2 a 8.4 (a CI cobre).

## Parecer final

**APROVADO PARA RELEASE v0.1.0.**

O candidato funcional `056a165425891bb70d45744626b5f765865988e1` está liberado para a missão de publicação v0.1.0. Não há defeito tecnicamente corrigível pendente (política 6A). Para a publicação: se o `CHANGELOG.md` for editado antes da tag, o commit deve mudar só documentação, preservando a árvore `src/` auditada.
