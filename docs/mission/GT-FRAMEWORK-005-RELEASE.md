# GT-FRAMEWORK-005-RELEASE — Session v0.1.0

> **Retomada (2026-12-18):** tag anotada e GitHub Release estável/latest `v0.1.0` publicadas; Packagist passou a disponibilizar a versão após o cadastro do proprietário.
> **Homologação pública:** consumidor Composer isolado instalou Session/Core/Security/HTTP públicos; source e dist do Session apontam para o commit da tag.
> **Evidências:** Quick Start e integrações de ciclo de vida, CSRF, cookies/cache e abort passaram; `src/`, `tests/`, dependências e workflows permanecem idênticos ao candidato aprovado.
> **Fechamento:** CI dos commits documentais anteriores passou em 11/11; publicar este relatório final e aguardar sua CI antes de encerrar.

**Situação:** publicação e homologação pública concluídas; este commit final do relatório ainda aguarda CI.

## Identificação e integridade

- Candidato funcional aprovado: `056a165425891bb70d45744626b5f765865988e1`.
- Commit documental da preparação: `c2fd21ed317b77849e05bbe272de7785e6257d74`.
- Tag anotada: `v0.1.0`; objeto da tag `9c9d9771e47610746dc5523ea756ddaf0b032911`.
- Commit apontado pela tag: `c2fd21ed317b77849e05bbe272de7785e6257d74`.
- A árvore `src/`, `tests/`, `composer.json`, `composer.lock`, `.github/workflows` e `examples/` continua idêntica ao candidato aprovado.
- O commit preparatório altera somente `README.md` e `CHANGELOG.md`.

## GitHub e CI

- GitHub Release: [GouveaTech Session v0.1.0](https://github.com/gouveatech/session/releases/tag/v0.1.0).
- Estado confirmado pela API: publicada, estável, não draft e latest.
- Publicação: 2026-12-18.
- CI do commit documental: [run 50376266398](https://github.com/gouveatech/session/actions/runs/50376266398), concluída com sucesso em 11/11 jobs.
- CI do commit de checkpoint documental `4e71de4dc5739cb1bfc2ee4578ce77c71bd913f7`: [run 50378209697](https://github.com/gouveatech/session/actions/runs/50378209697), concluída com sucesso em 11/11 jobs.
- Os 10 jobs de matriz PHP 8.1–8.5 em Ubuntu e Windows e o job de Code Audit/metadados Git passaram.
- A CI do commit deste relatório final será confirmada antes do encerramento da missão.

## Homologação pré-release

- `composer check`: aprovado em PHP 8.5.13.
- `composer validate --strict`: aprovado.
- `composer audit --locked`: nenhuma vulnerabilidade reportada.
- Quick Start publicado (`composer run quickstart`): aprovado; a demo confirmou duas visitas e invalidação da sessão.
- PHPUnit: 36 testes e 189 assertions aprovados.
- PHPStan: sem erros.
- PHP lint e requisitos da plataforma: aprovados pelo `composer check`.
- GouveaTech Code Audit: 0 achados nos dois arquivos documentais alterados.
- Auditoria de autoria Git antes do push: 1 commit verificado, 0 achados.
- Working tree e `origin/main` estavam sincronizados após o push do commit `c2fd21e`.

## Packagist e instalação pública

Pacote público: [gouveatech/session no Packagist](https://packagist.org/packages/gouveatech/session). O proprietário confirmou o cadastro inicial e a atualização automática ativa. O Composer reconheceu `v0.1.0` após a publicação da tag.

A instalação ocorreu em consumidor Composer temporário, fora do repositório de desenvolvimento, com `COMPOSER_HOME` limpo e sem repositórios locais, `path`, symlinks ou cópias da biblioteca:

```sh
composer require gouveatech/session:0.1.0
```

O Composer instalou `gouveatech/session` v0.1.0, `gouveatech/core` v0.1.0 e `gouveatech/security` v0.1.0. O pacote Session reportou:

- Source: `https://github.com/gouveatech/session.git` no SHA `c2fd21ed317b77849e05bbe272de7785e6257d74`.
- Dist: arquivo ZIP do mesmo SHA `c2fd21ed317b77849e05bbe272de7785e6257d74`.
- Autoload PSR-4: `GouveaTech\Session\` → `src/`.
- Requisitos: PHP `>=8.1 <8.6`, `ext-session`, Core e Security `^0.1.0`, PSR HTTP Message `^2.0` e PSR HTTP Server Middleware `^1.0`.
- Licença MIT e metadados públicos corretos.

O Quick Start publicado no README foi extraído do pacote instalado e executado no consumidor; retornou `Session is active.`. A dependência HTTP pública `gouveatech/http` v0.1.0 também foi instalada para exercitar a integração documentada. `composer audit --locked` no consumidor não encontrou advisories.

## Integração pública

O exemplo distribuído `examples/http/demo.php` passou após adaptar somente o caminho do autoloader ao diretório raiz do consumidor. O teste confirmou duas requisições com contador persistente e a invalidação da sessão.

Um smoke adicional, carregando exclusivamente o autoloader do consumidor, confirmou:

- Inicialização preguiçosa: a requisição anônima não abriu sessão, não emitiu cookie e preservou a política de cache e `Vary` existentes.
- Escopo Core e pipeline HTTP: sessão iniciada sob demanda, atributos persistidos entre requisições e respostas com `Cache-Control: private, no-store` e `Vary: Cookie` sem remover `Accept-Encoding`.
- Cookies `Secure`, `HttpOnly` e `SameSite=Lax`; regeneração do identificador com preservação dos dados; invalidação e expiração do cookie.
- Integração CSRF: `CsrfProtector` da Security emitiu e validou token por meio de `SessionCsrfTokenStore`.
- Aborto após exceção do handler: retorno HTTP 500 genérico, sem detalhes da exceção e sem persistência da alteração parcial.
- Guard de ciclo de vida com store customizado: a limpeza automática do escopo Core repetiu o aborto, liberou recursos quando a repetição teve sucesso e nunca chamou o `close()` capaz de confirmar dados; diante de falha persistente, propagou a falha de limpeza sem confirmar alterações.

Esses testes públicos foram executados em Windows com PHP 8.5.13 e armazenamento de sessão em diretório temporário isolado. A matriz PHP 8.1–8.5 em Ubuntu e Windows foi coberta pelos 11 jobs da CI do checkpoint documental.

## Documentação e limitações

O README e o changelog agora identificam a v0.1.0 como primeira versão pública, documentam requisitos, instalação, funcionalidades, exemplos, contrato dos stores e as limitações O6 e O7. Nenhum código, teste, dependência ou configuração funcional foi alterado.

- O6: exceções customizadas podem incluir dados sensíveis nos diagnósticos; cadeias e traces precisam permanecer protegidos e sanitizados.
- O7: stores externos que delegam ao handler nativo do PHP não conseguem impedir a gravação no shutdown se o aborto falhar sem encerrar a sessão nativa; a implementação fornecida pelo pacote aplica sua própria proteção.

Estas limitações foram documentadas no candidato aprovado e não substituem defeitos corrigíveis. A publicação GitHub, a disponibilidade no Packagist e a homologação pública estão concluídas. A missão será encerrada após o commit documental final deste relatório passar integralmente pela CI e `main` permanecer sincronizada, com a working tree limpa.
