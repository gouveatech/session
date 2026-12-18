# GT-FRAMEWORK-005-FIX-003 — Garantia de integridade no encerramento

## Retomada

- O5 corrigido no candidato funcional `056a165425891bb70d45744626b5f765865988e1`.
- A guarda do armazenamento impede que a limpeza do escopo confirme alterações após falha de `abort()`.
- `composer check`: 36 testes e 189 assertions; PHPStan, Composer audit, demo HTTP e Code Audit aprovados.
- CI do candidato funcional concluída com sucesso em 11/11 jobs; nenhuma release ou publicação foi criada.

## Identificação

- Repositório: `gouveatech/session` — <https://github.com/gouveatech/session>
- Candidato de referência: `b2b0af0c580d5be629981ca31c18651bafb5d7f7`
- Reauditoria: `docs/mission/GT-FRAMEWORK-005-REAUDIT-003.md`
- Commit da reauditoria: `8fdbdabe66926ca5811bbb45c6e112fee709e7bc`
- Candidato funcional corrigido: `056a165425891bb70d45744626b5f765865988e1`

## O5 — fechamento do escopo após falha persistente de aborto

**Causa.** O Core registra como descartáveis tanto o gerenciador quanto o armazenamento. No encerramento do escopo, o gerenciador pode repetir `abort()` e, em seguida, o callback do armazenamento chama `close()` diretamente. Um armazenamento customizado cuja operação de aborto falha e cujo fechamento confirma alterações poderia persistir dados parciais.

**Correção funcional.** `SessionServiceProvider` agora entrega ao escopo um `SessionStoreLifecycleGuard` que envolve o armazenamento configurado. A guarda registra intenção de descarte antes de chamar `abort()`. Se o aborto falhar, mantém o armazenamento em modo exclusivo de descarte; o encerramento do Core tenta `abort()` novamente e nunca delega `close()` ao armazenamento subjacente nesse estado. O fechamento normal continua delegando `close()` para confirmar a sessão. Após `destroy()`, o encerramento também usa o caminho de descarte para liberar recursos sem confirmar alterações.

O contrato de `SessionStoreInterface` agora exige que `abort()` seja discard-only, seguro para repetição e libere recursos mesmo quando sinaliza falha. `close()` só pode confirmar quando não houver intenção de descarte; após falha de aborto deve descartar e liberar, sem confirmar alterações pendentes.

**Regressão O5.** `tests/Http/SessionMiddlewareTest.php::testCoreScopeCleanupCannotCommitAfterPersistentCustomStoreAbortFailure` executa o ciclo de vida real de um escopo Core com um armazenamento de teste que reproduz o comportamento antigo: `abort()` falha persistentemente e libera o recurso, enquanto seu `close()` inseguro confirmaria o buffer parcial. A regressão confirma:

- Três tentativas de aborto: middleware, descarte do gerenciador pelo Core e descarte da guarda pelo Core.
- Nenhuma chamada ao `close()` inseguro do armazenamento.
- O valor persistido antes da requisição permanece idêntico; a alteração parcial não é confirmada.
- Nenhum recurso de teste permanece aberto.
- `ScopeCleanupException` mantém a falha original do handler e a causa adicional do O2; também conserva as falhas do encerramento e a causa do aborto.

**Armazenamento nativo.** `tests/Storage/NativePhpSessionStoreTest.php::testLifecycleGuardPreservesNativeCommitAndAbortBehavior` confirma commit normal, descarte de mutações e leitura posterior do valor anteriormente persistido. `NativePhpSessionStore` e sua proteção `discardOnClose` não foram modificados.

## Contrato externo e limite

A guarda previne a confirmação indevida pelo framework mesmo diante de uma implementação antiga com `close()` inseguro. A liberação de locks e recursos pertencentes ao armazenamento continua sob responsabilidade de `abort()`. Uma implementação cujo aborto falha sem liberar o recurso viola o contrato reforçado; a guarda não chama o `close()` potencialmente commitável e propaga uma falha de limpeza com a causa preservada. O framework não pode liberar com segurança recursos arbitrários de uma implementação externa sem a cooperação dela.

## Validações

- `composer check`: aprovado em PHP 8.5.13; 36 testes, 189 assertions, validação Composer, requisitos da plataforma, lint, PHPStan sem erros, audit sem advisories e demo HTTP aprovada.
- `composer audit --locked`: nenhuma vulnerabilidade reportada.
- GouveaTech Code Audit `scan --changed`: zero achados.
- `git diff --check`: aprovado.
- Auditoria de metadados Git do candidato funcional: zero achados; autoria exclusiva de Angelo Gouvea, sem assinatura ou coautoria de IA.
- CI do candidato funcional: [execução #50361720184](https://github.com/gouveatech/session/actions/runs/50361720184), `completed / success`, **11/11 jobs** — PHP 8.1–8.5 em Ubuntu e Windows, mais Code Audit e Git metadata.

## Escopo e encerramento

Alterados somente `src/Contract/SessionStoreInterface.php`, `src/Provider/SessionServiceProvider.php`, a nova guarda em `src/Storage/SessionStoreLifecycleGuard.php`, testes e suporte de teste desta biblioteca. Nenhuma biblioteca irmã foi modificada. N1–N10 e O2 não foram reabertos. O candidato funcional está em `main`; nenhuma tag, GitHub Release ou publicação Packagist foi criada.

O relatório será publicado em commit documental separado. A CI desse commit será confirmada após o push.
