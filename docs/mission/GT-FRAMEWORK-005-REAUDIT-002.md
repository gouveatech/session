# GT-FRAMEWORK-005-REAUDIT-002 — Reauditoria independente das correções da Session

## Retomada

- Parecer: **APROVADO PARA RELEASE v0.1.0**. N1 a N9 corrigidos e confirmados por sondas independentes. N10 confirmado como limitação técnica do PHP.
- Nenhum defeito corrigível encontrado; nenhuma regressão introduzida pelas correções.
- Candidato funcional auditado: `f1d921391eec1ace152b498b9bae3d38a7db774b`. Commit documental: `a973e3e7ef8d1f23a5efce52c49bef18e326c6d0` (só adiciona `GT-FRAMEWORK-005-FIX.md`).
- Decisão do proprietário a registrar (não é defeito): `close()` chamado pelo handler não libera o bloqueio da sessão (ver "Decisões do proprietário").
- Próximo passo: missão de publicação v0.1.0. Esta missão não criou tag, release nem registro no Packagist.

## Escopo e método

Li o diff completo `260e57c..f1d9213` de `src/` (11 arquivos, incluindo os novos `LazySessionManager` e `SessionCsrfTokenStore`), README e CHANGELOG. `composer.json`, `composer.lock` e `examples/` não mudaram. Autoria dos 5 commits novos: só Angelo Gouvea, sem coautoria nem assinatura de IA (0 ocorrências).

As sondas rodaram fora do repositório, em diretórios temporários, com dados fictícios e sem banco. Usei a sessão nativa real e o `HttpKernel` do HTTP v0.1.0, em PHP 8.1.25 e 8.5, com resultados idênticos. Não alterei código funcional nem testes.

## Evidências preservadas

- CI do candidato `50346683990` (head `f1d9213`): `completed/success`.
- CI do commit documental `50348279840` (head `a973e3e`): `completed/success`.
- PHPUnit local, com `php.ini` limpo: 33 testes e 157 asserções OK em 8.1.25 e 8.5. Com o `php.ini` quebrado do XAMPP, um teste que cria subprocesso falha só porque o filho imprime avisos de extensões. Isso é do meu ambiente e a CI não tem o problema.
- Code Audit: `scan src tests` com 27 arquivos e 0 achados; `git-meta 8a3303b..a973e3e` com 0 achados.
- Tags e releases: nenhuma. Dependências `core`, `http` e `security` v0.1.0 seguem no Packagist e não mudaram.

## Matriz N1 a N10

| ID | Correção examinada | Evidência independente | Resultado | Regressões | Situação |
|---|---|---|---|---|---|
| N1 | `LazySessionManager` guarda o ID efetivo. `close()` do handler só marca o fechamento e o commit ocorre no fim da requisição. | Sonda `/close`: HTTP 200, cookie com o ID efetivo, dado persistido e ID igual na requisição seguinte. Uso após `close()` gera `SessionStateException`. | Confirmado | Nenhuma. O comportamento do lock é registrado em "Decisões do proprietário". | Corrigido |
| N2 | Novo `abort()` no gerenciador e no store. O middleware aborta em exceção. Rotação não recupera o ID anterior. Invalidação concluída não é revertida. | Handler que altera e lança: dado anterior intacto (`n=2`), estado global restaurado. `close()` seguido de exceção: `n=777` não persiste. Regeneração seguida de exceção: ID antigo e novo descartados, sem ressuscitar o ID antigo. Invalidação seguida de exceção: dado destruído e não restaurado. | Confirmado | Nenhuma. Ver observação O1. | Corrigido |
| N3 | Abertura preguiçosa e `SessionCsrfTokenStore`. | Rota sem sessão: 0 arquivos, sem `Set-Cookie` e sem cabeçalho de cache, inclusive com cookie de sessão na requisição. CSRF: emitir token, validar token correto (`valid`), token errado (`invalid`) e POST sem cookie (`invalid`, nova sessão). | Confirmado | Nenhuma. | Corrigido |
| N4 | Cache-Control `private, no-store` e `Vary: Cookie`, só quando a sessão foi usada. | Matriz de 10 valores de `Cache-Control` (`public, max-age=600`, `PUBLIC, Max-Age=60, s-maxage=30`, `max-age="60"`, `immutable`, `no-cache`, `no-store`, diretiva com vírgula entre aspas, `stale-while-revalidate`): diretivas permissivas removidas, restritivas preservadas, `private, no-store` garantido. `Vary`: `Accept-Encoding, Origin` preservado e `Cookie` acrescentado. `cookie` minúsculo não duplica. `*` preservado. Resposta com `Set-Cookie` de terceiros mantém os outros cookies e substitui só o da sessão. | Confirmado | Nenhuma. | Corrigido |
| N5 | Falha interna chama `abort()` em vez de `destroy()`. | Relógio que lança, `get`, `set` e `regenerate` com falha: exceção `SessionStorageException`, arquivo da sessão existente com **conteúdo idêntico** byte a byte. `destroy` com falha na invalidação: sessão preservada e estado global restaurado. | Confirmado | Nenhuma. | Corrigido |
| N6 | Warning específico de decodificação (`Failed to decode session object`) causa descarte do payload e nova sessão. Qualquer outro warning falha. | Arquivo corrompido: recuperado com novo ID, arquivo antigo removido, 0 dado antigo visível. Mais 4 payloads corrompidos (parcial, truncado, binário, objeto) recuperados sem dado antigo. Falhas reais não são mascaradas: diretório de sessão inexistente, handler que lança exceção e handler que retorna `false` falham fechados. `E_USER_WARNING` do handler não é engolido. | Confirmado | Nenhuma. | Corrigido |
| N7 | Captura e restauração de `$_SESSION` (existência e valor), nome, ID e ini. | `$_SESSION` indefinido, array e escalar (`"odd"`): restaurados exatamente após `close()`, `abort()` e `invalidate()`. Nome `CUSTOMNAME`, ID pré-definido, `use_strict_mode`, `gc_maxlifetime` e `cache_limiter` restaurados nos três caminhos. | Confirmado | Nenhuma. | Corrigido |
| N8 | Prefixos `__Host-` e `__Secure-` com requisitos validados. | 18 combinações: `__Host-` exige Secure, `Path=/` e sem Domain; `__Secure-` exige Secure; `__host-`, `__HOST-`, prefixo vazio, `__Host-1a` e prefixo duplicado rejeitados. Pipeline HTTP com `__Host-sid`: cookie `Path=/; Secure; HttpOnly`, sessão persiste entre requisições e logout expira com os mesmos atributos. | Confirmado | Nenhuma. | Corrigido |
| N9 | Tolerância de até 60 s, registrada em `clock_skew_seconds` e somada ao tempo efetivo. | Atrasos de 30 e 60 s mantêm a sessão. 61 s reinicia. Com o relógio adiantado, a expiração absoluta continua em 3600 s. Com o relógio atrasado, a expiração segue o relógio do nó (inerente a qualquer relógio atrasado, e idêntico ao comportamento sem tolerância). Relógio recuando em passos não faz o tempo efetivo recuar. O valor `clock_skew_seconds` adulterado (negativo, 61, string, float) reinicia a sessão. | Confirmado | Nenhuma. A tolerância só antecipa a expiração, nunca a estende. | Corrigido |
| N10 | Guarda `headers_sent()` mantida, com sondas e documentação. | Depois de saída: `ini_set` de `session.*` retorna `false`, até com o mesmo valor. `session_name()` e `session_id()` falham. `session_regenerate_id()` falha com a sessão já ativa ("cannot be regenerated after headers have already been sent"). Um controle (`ini_set('precision')`) funciona, o que confirma que o bloqueio é do PHP. | Limitação técnica confirmada | Nenhuma. | Limitação tecnológica comprovada, não defeito |

## Regressões examinadas

| Interação | Resultado |
|---|---|
| Abertura preguiçosa × fechamento antecipado × exceção | Cobertos nas linhas N1 e N2. Estado consistente e requisição seguinte normal |
| Regeneração × exceção | Sessão descartada e ID antigo não restaurado, como no contrato de `abort()`. A requisição seguinte cria sessão nova. Ver O1 |
| Invalidação × exceção | Dado destruído, sem restauração. Invalidação cuja destruição falha: HTTP 500, sem cookie expirado, arquivo preservado |
| Armazenamento nativo × estado global | Restauração integral (N7) |
| CSRF × preguiçosa | Funciona (N3). `SessionCsrfTokenStore` usa o armazenamento nativo; com store customizado o Security falha fechado |
| Emissão de cookies | Cookie só quando a sessão foi usada. ID efetivo após regeneração. Expirado na invalidação. Cookies de terceiros preservados |
| Concorrência e isolamento | Fibers: segundo gerenciador falha fechado e o primeiro mantém dados e persiste. Sessão nativa da aplicação já ativa: falha fechada, id, dados e status intactos. Dois processos na mesma sessão: o segundo espera o bloqueio nativo e vê o dado do primeiro |
| Entradas hostis | Cookies malformados e metadados adulterados continuam tratados como ausentes ou reiniciando a sessão |

## Observações (não são defeitos)

- **O1.** O `session_abort()` nativo não apaga o arquivo vazio que o handler `files` do PHP cria ao abrir uma sessão nova. Depois de uma requisição abortada sobra um arquivo de 0 byte (observado com regeneração seguida de exceção: 4 para 5 arquivos). O coletor de lixo do PHP remove. É comportamento do handler nativo.
- **O2.** Se o próprio `abort()` falha dentro do middleware, a exceção original do handler não é encadeada na `SessionStorageException`. Só afeta o diagnóstico em um caso raro.
- **O3.** Sessão não usada não renova o prazo de inatividade. Decorre do N3.

## Decisões do proprietário

- **`close()` do handler não libera o bloqueio da sessão.** O README documenta que `close()` "adia o commit final até o fim da requisição". Sonda: o processo A chama `close()` e dorme 2 s. O processo B, na mesma sessão, esperou 1,5 s. Foi uma escolha deliberada, para que uma exceção depois de `close()` ainda possa descartar as alterações (N2). Não é falha, mas quem espera liberar o bloqueio para trabalho longo não terá esse efeito. Uma liberação antecipada de verdade seria uma funcionalidade nova, com semântica de commit definitiva ao `close()`. Cabe a você decidir se isso entra em uma v0.1.x.

## Não testado

- PHP-FPM com carga real e navegador. O teste de saída antes do uso da sessão dentro do pipeline não foi conclusivo, porque o buffer da minha sonda impedia o envio de cabeçalhos; a limitação de N10 foi confirmada diretamente na SAPI CLI.
- Handlers de sessão diferentes de `files`.
- PHP 8.2 a 8.4: coberto pela CI.

## Parecer final

**APROVADO PARA RELEASE v0.1.0.**

O candidato funcional `f1d921391eec1ace152b498b9bae3d38a7db774b` está liberado para a missão de publicação v0.1.0. Não há defeito tecnicamente corrigível pendente (política 6A). N10 é limitação do PHP, demonstrada por sondas independentes.

Para a publicação: o `CHANGELOG.md` ainda diz "The package is not published yet" e `0.1.0` aparece como "Unreleased". Se for editado antes da tag, o commit deve mudar só documentação, preservando a árvore `src/` auditada.
