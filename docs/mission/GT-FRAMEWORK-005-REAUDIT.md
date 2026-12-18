# GT-FRAMEWORK-005-REAUDIT — Auditoria independente de gouveatech/session

## Retomada

- Auditoria concluída. Parecer: **APROVADO PARA RELEASE v0.1.0**. Nenhum bloqueador.
- Candidato auditado: `260e57c3a8706690662c1eafa99e4d2233ce8a38` (funcional). O commit documental `b626580fc0c5f4cfd757e1d5d391e64010580c8b` só adiciona `docs/mission/GT-FRAMEWORK-005.md` (`git diff 260e57c b626580`: 1 arquivo).
- Dez observações não bloqueadoras (N1 a N10), nenhuma exige nova rodada.
- Próximo passo: missão de publicação v0.1.0. Esta auditoria não criou tag, release nem registro no Packagist.

## Escopo efetivamente examinado

Leitura integral de `src/` (17 arquivos, cerca de 980 linhas), README, CHANGELOG, `composer.json`/`composer.lock`, `examples/http/demo.php`, e dos testes e do relatório da missão. Foram lidos também os pontos de contato nas dependências instaladas: `HttpKernel`, `Container` (escopos), `DisposableInterface`, `CookieOptions` e `NativeSessionCsrfTokenStore`.

Não alterei código de produção, testes, `composer.json` nem bibliotecas irmãs. As sondas rodaram fora do repositório, em diretórios temporários de sessão, com dados fictícios e sem banco.

## Evidências preservadas (não repetidas)

- CI do candidato `50328812813` (head `260e57c`) e CI do relatório `50329543369` (head `b626580`): ambos `completed/success`, conferidos na API pública do GitHub.
- PHPStan, `composer audit`, Code Audit e a matriz PHP 8.1–8.5 em Ubuntu e Windows: aceitos conforme a missão.
- Reexecutei apenas o PHPUnit na PHP 8.1.25 como teste de sanidade do ambiente: 15 testes, 58 asserções, OK.
- Tags e releases do repositório: nenhuma. Packagist: `core`, `http` e `security` existem na v0.1.0; `session` ainda não.

## Testes adicionais (sondas contra a sessão nativa real)

Executados em PHP 8.1.25 e 8.5, com `NativePhpSessionStore` real e `HttpKernel` do HTTP v0.1.0. Os resultados foram idênticos nas duas versões.

| # | Cenário | Resultado |
|---|---|---|
| P1 | Cookie com ID desconhecido escolhido pelo atacante | ID descartado, novo ID gerado, sessão vazia |
| P2 | Login com `regenerate()` | ID rotaciona, dados preservados, ID antigo vira sessão vazia nova (não reaproveita) |
| P3 | Inatividade 1799 s / 1800 s; absoluta com atividade contínua | 1799 s mantém. 1800 s limpa dados e rotaciona. Absoluta reinicia aos 43.500 s com atividade a cada 1500 s |
| P4 | Logout com `invalidate()` | Arquivo removido, cookie expirado (`Max-Age=0`), reuso do ID antigo gera sessão nova sem dados |
| P5 | Exceção no handler | Estado global restaurado, requisição seguinte normal (ver N2) |
| P6 | Handler chama `close()` | HTTP 500 sem cookie (ver N1) |
| P7 | Resposta com `Set-Cookie` de terceiros e outro com o mesmo nome | Terceiro preservado, cookie da sessão substituído, sem duplicata |
| P8 | Cookies malformados (vazio, espaço, 257 caracteres, `../`, NUL, `%2e%2e`, `%2C`) | Todos tratados como ausentes, sem erro, sem acesso a caminho |
| P9 | Metadados malformados no armazenamento (9 variantes: string, negativo, futuro, float, ausente, invertido, null, objeto, array) | Sempre reset + rotação, dado antigo descartado, arquivo antigo removido |
| P9b | Arquivo de sessão corrompido | Falha fechada (`SessionStorageException`) e o arquivo é destruído (ver N6) |
| P10 | Segundo gerenciador em Fiber com a sessão do primeiro aberta | Falha fechada, primeiro gerenciador intacto |
| P11 | Sessão nativa da aplicação já ativa no processo | Falha fechada, sessão da aplicação intacta (id, dados e status) |
| P12 | Relógio lança exceção após abrir a sessão | Falha fechada, mas a sessão existente é destruída (ver N5) |
| P13 | Valores (objeto, recurso, NaN, closure, 70 kB, profundidade 17) e chaves (`__gouveatech_`, `1a`, `a\|b`, espaço, 129 caracteres) | Todos rejeitados. Chaves e valores aninhados com `\|`, `!`, quebra de linha e aspas fazem o round-trip corretamente |
| P14 | Reuso do gerenciador após `close()` ou `invalidate()` | Sempre `SessionStateException` |
| P15 | Estado global após cada requisição | `session_status`, nome, ID, `use_strict_mode`, `use_cookies`, `gc_maxlifetime` e `cache_limiter` voltam ao valor de antes |
| P16 | Dois processos PHP na mesma sessão | O processo B esperou 1,98 s e viu a escrita de A. Bloqueio nativo por ID efetivo |
| P17 | Consumidor limpo (`composer install` com VCS `dev-main`) | Resolve `core`, `http` e `security` v0.1.0 do Packagist e instala sem conflito |

## Parecer por área

**A. Segurança de sessão.** Modo estrito, transporte somente por cookie, ID sempre validado (`[A-Za-z0-9,-]{1,256}`) e IDs desconhecidos nunca adotados: não há fixação por ID forjado. Fixação com ID real obtido pelo atacante depende de `regenerate()` no login, o que o README exige e a API oferece. A expiração por inatividade e a absoluta funcionam. O logout apaga o dado no servidor e expira o cookie com os mesmos atributos. Metadados malformados sempre resultam em reset. Padrões Secure, HttpOnly e SameSite=Lax; `SameSite=None` sem `Secure` é recusado pelo Security.

**B. Ciclo de vida.** O escopo vem do Core, o `close()` ocorre em `finally`, e o estado global do PHP é restaurado, inclusive após falha. O gerenciador não é reaproveitável depois de fechado ou invalidado. Não houve vazamento entre requisições.

**C. Armazenamento e concorrência.** O contrato de `SessionStoreInterface` está claro, e o armazenamento nativo serializa por ID (P16). Os limites de Fibers, workers persistentes e ambientes distribuídos estão documentados e a falha é fechada (P10, P11).

**D. Integração e contratos.** Dependências corretas e publicadas. A integração com CSRF reutiliza o Security sem duplicar lógica. O README e o demo coincidem; o demo foi aprovado na CI.

## Achados

### Bloqueadores

Nenhum.

### Não bloqueadores

| ID | Observação | Local | Recomendação |
|---|---|---|---|
| N1 | Se o handler chama `$session->close()` (método público da interface), o middleware chama `$manager->id()` depois e recebe `SessionStateException`: HTTP 500 e nenhum cookie é emitido, mesmo com os dados salvos. Falha fechada, sem impacto de segurança. É a forma comum de liberar o bloqueio cedo. | `src/Http/SessionMiddleware.php:35-37` | Guardar o ID logo após `start()` e usar esse valor, ou documentar que o handler não deve chamar `close()` |
| N2 | Se o handler lança exceção, `close()` grava as alterações parciais na sessão (P5: `n=999` persistiu). | `SessionMiddleware.php` (`finally`) | Documentar. No futuro, considerar descartar as alterações em caso de exceção |
| N3 | Toda requisição cria uma sessão nova no armazenamento, inclusive sem cookie ou com cookie malformado, e cada sessão grava um arquivo. Abre espaço para crescimento do armazenamento por tráfego anônimo. | `SessionManager::start` | Documentar limitação de taxa e GC. No futuro, criação preguiçosa |
| N4 | A resposta não recebe `Cache-Control` nem `Vary: Cookie` (o `cache_limiter` nativo é desligado). A aplicação deve impedir que caches compartilhados guardem respostas com `Set-Cookie`. | `NativePhpSessionStore::start` | Documentar a política recomendada |
| N5 | Falha após abrir a sessão (relógio ou store personalizado) destrói a sessão existente do usuário. Falha fechada, pode deslogar. O `SystemClock` não falha. | `SessionManager::cleanupAfterFailure` | Documentar |
| N6 | Arquivo de sessão corrompido gera 500 uma vez e é destruído. A requisição seguinte funciona. | `NativePhpSessionStore::start` | Aceitável |
| N7 | Após uso, `$_SESSION` fica definido como `[]` em vez de indefinido, como estava no início. Sem efeito prático. | `NativePhpSessionStore::resetGlobals` | Cosmético |
| N8 | O nome do cookie só aceita `[A-Za-z][A-Za-z0-9]{0,63}`, o que impede prefixos `__Host-` e `__Secure-`. | `SessionConfiguration.php:25` | Melhoria futura |
| N9 | `last_activity_at` maior que o relógio atual reinicia a sessão. Em armazenamentos distribuídos, a diferença entre relógios dos nós pode causar logout aleatório. | `SessionManager::start` | Documentar para stores distribuídos |
| N10 | `headers_sent()` bloqueia `start()` e `regenerate()` mesmo com `use_cookies=0`, onde o PHP não exigiria. Falha fechada e coerente com o middleware. | `NativePhpSessionStore.php` | Aceitável |

## Limitações aceitas

- `NativePhpSessionStore` usa estado global do PHP e não serve para Fibers nem workers concorrentes. Documentado e testado como falha fechada.
- Não é possível enumerar nem revogar todas as sessões de um usuário: não há identidade nesta biblioteca. Documentado.
- A suíte do pacote (15 testes) não cobre automaticamente N1 e N2. As sondas desta auditoria cobriram esses cenários, e nenhum deles compromete segurança ou integridade.

## Não testado

- PHP-FPM com carga real e navegador. O `handleGlobalsAndEmit` roda em SAPI, mas as sondas usaram `handle()` em CLI.
- Handlers de sessão diferentes de `files` (Redis, banco de dados): dependem do handler.
- Concorrência com mais de dois processos.
- Nova bateria completa em 8.2, 8.3 e 8.4: coberta pela CI e não repetida, conforme a missão.

## Parecer final

**APROVADO PARA RELEASE v0.1.0.**

`gouveatech/session` no commit funcional `260e57c3a8706690662c1eafa99e4d2233ce8a38` está liberado para a missão de publicação v0.1.0. As observações N1 a N10 não impedem a publicação e podem entrar no backlog de uma v0.1.x.

Observação para a publicação: o `CHANGELOG.md` ainda marca `0.1.0` como "Unreleased". Se for editado antes da tag, o commit deve mudar somente documentação, preservando a árvore `src/` auditada.
