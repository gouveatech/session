# GT-FRAMEWORK-029 — Session v0.1.1 release

**Retomada:** Session v0.1.1 is tagged, published on GitHub and indexed by Packagist.
Public dist/source consumers and the final Session + Security integration passed.
No runtime code changed after the independently approved functional commit.
No remaining release blocker.

## Release identity

- Independently approved functional SHA: `12b3f964befa51eaf31ab8ce37993c92666e236f`.
- Annotated `v0.1.1` tag object: `8adb3df7ef89972c61e56eebdb9c1abeb24d8978`.
- Tag target and release commit: `63b3af8af427dbd612276bb4ed139e3fcb2445dd`.
- GitHub Release: [gouveatech/session v0.1.1](https://github.com/gouveatech/session/releases/tag/v0.1.1).
- The existing `v0.1.0` tag and release were preserved.
- Changes after the approved functional SHA are release documentation/workflow changes; `src/` and `tests/` are unchanged.

## CI and publication

- Release-preparation CI: [51160771179](https://github.com/gouveatech/session/actions/runs/51160771179), 20/20 jobs passed.
- Tag CI: [51161529070](https://github.com/gouveatech/session/actions/runs/51161529070), 20/20 jobs passed.
- Release workflow: [51161976068](https://github.com/gouveatech/session/actions/runs/51161976068), success; the repository `GITHUB_TOKEN` created the release and distribution assets.
- Packagist indexes stable `v0.1.1`: [package page](https://packagist.org/packages/gouveatech/session). Both `source.reference` and `dist.reference` equal `63b3af8af427dbd612276bb4ed139e3fcb2445dd`; dist type is ZIP.

## Distribution and consumer evidence

- Public ZIP: 72,804 bytes; SHA-256 `62465336a8d44c1079627dbbfcf57b123a43762f13e2485f7d4d36ba3dd9a6c7`; 78 archive entries, 55 nonempty files. The release checksum asset matched.
- A clean consumer installed the stable package from Packagist as dist with no alternate repositories or aliases. All 55 installed files matched the release tag archive by path and SHA-256.
- `composer validate --strict` and `composer audit --locked` passed without advisories. Default and classmap-authoritative autoloading passed, as did the distributed HTTP example.
- A separate Packagist consumer installed from source; its checkout and lock references matched the same release target, and strict validation, audit, autoload and the distributed example passed.

## Final public integration

The Security release workflow [51168455845](https://github.com/gouveatech/security/actions/runs/51168455845) installed Session and Security `v0.1.1` from Packagist with stable published Authentication, Form Builder, Core, HTTP, MVC, Authorization, Multitenant, DataLayer, Persistence, Cache and Encryption packages. The Linux/Windows × PHP 8.1/8.5 matrix passed 4/4 jobs. It exercised the combined session, authentication, authorization, CSRF, CORS, signed URL, tenant isolation, encryption and expiry fixture, both autoload modes, and the distributed Form Builder example. A minimal Security consumer also passed.

**Veredito: Session v0.1.1 APROVADO, PUBLICADO E HOMOLOGADO.**
