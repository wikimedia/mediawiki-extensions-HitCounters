# Agent Instructions

This repository is the **HitCounters** MediaWiki extension. When working here, follow MediaWiki best practices for extension development. The rules and checklist below summarise the applicable guidance; consult the canonical references on mediawiki.org when you need detail:

- [Best practices for extensions](https://www.mediawiki.org/wiki/Best_practices_for_extensions)
- [Manual:Developing extensions](https://www.mediawiki.org/wiki/Manual:Developing_extensions) and [Manual:Extension registration](https://www.mediawiki.org/wiki/Manual:Extension_registration)
- [Manual:Hooks](https://www.mediawiki.org/wiki/Manual:Hooks) and [Manual:Hooks/Hook handlers](https://www.mediawiki.org/wiki/Manual:Hooks/Hook_handlers)
- [Manual:Dependency injection](https://www.mediawiki.org/wiki/Manual:Dependency_injection) and [Manual:Service wiring](https://www.mediawiki.org/wiki/Manual:Service_wiring)
- [Manual:Database access](https://www.mediawiki.org/wiki/Manual:Database_access) and [Security checklist](https://www.mediawiki.org/wiki/Security_checklist)
- [Manual:Parser tests](https://www.mediawiki.org/wiki/Manual:Parser_tests) and [Manual:PHP unit testing](https://www.mediawiki.org/wiki/Manual:PHP_unit_testing)
- [Manual:Coding conventions](https://www.mediawiki.org/wiki/Manual:Coding_conventions)
- [Manual:Messages API](https://www.mediawiki.org/wiki/Manual:Messages_API) and [Manual:Localisation](https://www.mediawiki.org/wiki/Manual:Localisation)
- [Manual:Structured logging](https://www.mediawiki.org/wiki/Manual:Structured_logging)
- [Manual:ResourceLoader](https://www.mediawiki.org/wiki/Manual:ResourceLoader) and [Manual:Foreign resources](https://www.mediawiki.org/wiki/Manual:Foreign_resources)
- [Manual:Job queue](https://www.mediawiki.org/wiki/Manual:Job_queue), [Manual:Maintenance scripts](https://www.mediawiki.org/wiki/Manual:Maintenance_scripts) and [Parser cache](https://www.mediawiki.org/wiki/Parser_cache)

Where repository-local configuration (`extension.json`, `composer.json`, `.phpcs.xml`, `.phan/`, CI) is more specific, follow it as well. User instructions override this file.

## Core rules

1. **Behaviour first.** HTML, wikitext, API results, hook names and parameters, parser-function output, exception messages, log content, i18n keys and database state stay byte-for-byte identical during a refactor. Refactors reorganise code; they do not change features.
2. **Compatibility is an API.** Public classes and methods, constants, hooks (including case and by-reference arguments), magic words, special-page names, API modules, config globals, `mw.config` keys, message keys, DOM ids/classes and database schema are contracts even when undocumented.
3. **Smallest safe step.** Prefer extracting a pure helper or splitting one method over changing control flow. Run the verification command after every step.
4. **Thin hook handlers.** Hook methods adapt MediaWiki's calling convention to a reusable class; domain logic belongs in testable classes/services. Register handlers through `HookHandlers`/service injection where supported.
5. **One source of truth.** Shared algorithms get one implementation; callers delegate to it. Keep thin public wrappers when external callers or hooks depend on the old entry point.
6. **Preserve order and side effects.** Do not reorder mutations, hook calls, permission checks, early returns, parser state changes, DB reads/writes or output operations. Pass needed variables explicitly; avoid `extract()`/`compact()`.
7. **Preserve public types and signatures.** Adding a return type, parameter type, `readonly`, `final`, stricter visibility or typed property to an overridable/public symbol can fatally break third-party subclasses. Check external consumers first.
8. **Class identity is observable.** `get_class()`, `__METHOD__`, hook callback strings, `instanceof`, `class_exists()` probes and `class_alias()` consumers see class names. Namespace migrations are separate projects, not drive-by cleanups.
9. **Pin quirks deliberately.** If odd output, a legacy alias or a bug-like workaround is externally visible, preserve it and record why. Fix it only as an explicitly labelled behaviour/security change with a regression test.
10. **No drive-by cleanup.** Do not reformat unrelated files, mass-rename symbols, modernise syntax everywhere or delete "dead" code unless it belongs to the current work package.
11. **No commits or pushes without authority.** Report changed files, verification results and next steps at handoff.

## HitCounters contracts to preserve

Unless a task explicitly changes them, keep these existing integration points stable:

- PHP namespace `HitCounters\` and classes under `includes/` (`HitCounters`, `CounterStore`, `HookHandler`, `SchemaHookHandler`, `HCUpdater`, `SpecialPopularPages`, `ViewCountUpdate`).
- Hooks registered in `extension.json` and their handlers in `HitCounters\HookHandler` and `HitCounters\SchemaHookHandler`.
- Magic words `{{NUMBEROFVIEWS}}` and `{{NUMBEROFPAGEVIEWS}}` and their parser-function registrations.
- Special page `Special:PopularPages` (`PopularPages`), its aliases and output.
- Config settings `$wgHitcounterUpdateFreq`, `$wgDisableCounters`, `$wgEnableAddTextLength`, `$wgEnableAddPageId`.
- Right `hitcounter-exempt`, message keys in `i18n/`, and AbuseFilter hook integration.
- Database tables and fields managed by `HCUpdater` and `sql/` (`hit_counter`, `hit_counter_extension`, `page.page_counter`); update all supported DBMS patches under `sql/mysql`, `sql/postgres` and `sql/sqlite` together.
- Parser fixture `tests/parser/hitcounters.txt` and PHPUnit coverage under `tests/phpunit/`.

Before renaming, retyping or removing any public symbol, grep both extension roots and core for consumers:

```bash
rg -n '\bHitCounters|\bHCUpdater|\bHookHandler|\bSchemaHookHandler|wgHitcounterUpdateFreq|wgDisableCounters|wgEnableAddTextLength|wgEnableAddPageId|NUMBEROFVIEWS|NUMBEROFPAGEVIEWS|hitcounter-exempt|PopularPages' \
  ../.. -g '*.php' -g '*.json' -g '*.js' -g '*.txt' -g '*.sql'
```

Adjust the roots to the local MediaWiki checkout. Record any consumer in a compatibility note before changing the contract.

## Required workflow

1. **Read instructions and check state.** Read this file, repository configuration and `git status` / `git log -1`. Never overwrite unrelated user changes.
2. **Record a baseline.** Note commit, PHPUnit/parser test counts, skipped tests, PHPCS/Phan/Psalm status and coverage before editing. Fix a harness that discovers zero tests before adding tests.
3. **Characterise before refactoring.** Pin current behaviour with tests before moving production code:
   - `tests/phpunit/unit/` for pure logic and mocks (`MediaWikiUnitTestCase`);
   - `tests/phpunit/integration/` for titles, parser, services or DB (`MediaWikiIntegrationTestCase`, `@group Database` when needed);
   - `tests/parser/` for parser-function/wikitext output (fixtures are auto-discovered by core; do not add `ParserTestFiles` to `extension.json`);
   - golden HTML/API result/hook-contract tests where output is externally visible.
   - Use `@covers`/`@coversDefaultClass`, static data providers and `markTestSkipped()` for optional extensions (e.g. AbuseFilter). Never change a golden fixture just to make a test pass.
4. **Audit.** Write findings with stable IDs (`F1`, `F2`, …), severity, `file:line` evidence, contract risk and proposed work package. Cover: complexity/monoliths, duplication, global/static state, separation of concerns, MediaWiki API usage, security, i18n, frontend, database, tests/CI and docs.
5. **Plan work packages.** One concern per package, independently reviewable and revertible. Each package records its goal and linked findings, files, steps, preserved contracts, verification commands, risk and rollback story. Track work in the repository's issue tracker when one is present.
6. **Execute mechanically.** Extract helpers verbatim; keep early returns, exception types/messages, hook calls, output order and mutation order unchanged. Verify with the focused test, then the full gate, after each step.
7. **Verify before claiming completion.** Report exact commands and results.

## Commands

Use the repository scripts and `Makefile`; do not invent a different test harness. From this extension directory:

```bash
composer test                 # parallel-lint + PHPCS + minus-x
composer phpcs                # MediaWiki coding standard
composer phan                 # static analysis (respects .phan/config.php)
composer test-parser          # parser fixture; requires MW_INSTALL_PATH to point at core
npm test                      # ESLint + banana-checker
```

From a MediaWiki core checkout with the extension linked into `extensions/HitCounters`:

```bash
composer phpunit -- --testsuite=extensions:unit,extensions --filter=HitCounters
composer phpunit -- --testsuite parsertests --filter=HitCounters
php maintenance/run.php validateRegistrationFile extensions/HitCounters/extension.json
```

The `Makefile` also provides container targets (`startWiki`, `testWiki`, `stopWiki`, `updatePhp`, `runJobs`). If a command is unavailable in the environment, say so in the handoff rather than silently skipping it.

## MediaWiki best-practices checklist

Apply MediaWiki best practices in these areas:

- **Registration and layout:** correct `extension.json` metadata, PSR-4 `AutoloadNamespaces`/`TestAutoloadNamespaces`, standard directories, ResourceLoader paths not hardcoded, config entries documented (`description`/`descriptionmsg`). Migrate manifest versions or hook handlers only as explicit, verified work packages (manifest v1 → v2 changes config wrapping and hook wiring).
- **Hooks and dependency injection:** thin hook adapters; register `HookHandlers` with injected services where practical; constructor-inject `Config`, DB load balancer, logger, factories and link renderer; avoid new `MediaWikiServices::getInstance()` calls deep in methods and avoid new globals/static mutable state.
- **Configuration:** read settings via injected `Config`, not `global $wg…`, in new code; never mutate config at runtime to pass request state; keep existing global names and defaults stable.
- **Database:** use RDBMS abstractions/query builder, parameterised conditions and quoting helpers (`addQuotes()`, `addIdentifierQuotes()`, `buildLike()`); never concatenate request values into SQL; set `caller()`; use `READ_LATEST` only when required; avoid unbounded queries/N+1; keep schema updates and cross-DBMS SQL in sync.
- **HTML, output and escaping:** use `Html::element()`/`Html::rawElement()`, `OutputPage`, `LinkRenderer` and appropriate message parse modes (`text()`, `escaped()`, `parse()`, `plain()`). Never build HTML attributes with unescaped concatenation; avoid raw `echo`/`print`/`header()` and regex edits of sanitised HTML.
- **Requests, API and redirects:** use `WebRequest`/`IContextSource` with validated parameters, never `$_REQUEST`/`$_GET`/`$_POST`; use `OutputPage::redirect()`; API modules must declare parameters, write mode, CSRF requirements and return structured results/errors; validate local redirect targets and outbound URLs (`HttpRequestFactory`, no `file_get_contents()` for remote services).
- **Security:** enforce permissions server-side on every write path (rendering-time hiding is not authorisation); require POST + CSRF for state changes; re-check permissions in jobs/maintenance; do not leak read-restricted data through autocomplete, caches or `mw.config`; use `unserialize(..., [ 'allowed_classes' => false ])`; never weaken wiki-wide security settings as a side effect.
- **i18n:** all user-facing text via message files; complete `qqq.json` docs; keep message keys/meanings stable for external users; use standard alias/magic/namespace files; JS uses `mw.msg`/`mw.message` with module `messages`; run banana-checker.
- **Logging:** PSR-3 via an injected `LoggerInterface` (created with `LoggerFactory::getInstance( 'HitCounters' )` or service wiring); structured context, correct levels; no `wfDebug`/`wfDebugLog`, `error_log`, `@` suppression, or logging secrets/personal data.
- **Parser, cache and performance:** do not disable the parser cache; use `updateCacheExpiry()`, `setVolatile()` or `recordOption()` for dynamic/config/rights-dependent output; avoid writes or expensive work during parsing; key caches by every result-affecting input (wiki, user/rights, config, parser options, language) and bound their size.
- **Jobs and maintenance:** use the job/maintenance frameworks; re-check authority at execution time; make jobs idempotent/retry-safe; avoid `RequestContext::getMain()`; use maintenance output APIs and exit codes.
- **Frontend:** ResourceLoader modules, `packageFiles`, `mw.Api`, `mw.hook`, OOUI, module messages; vendor third-party libraries through `foreign-resources.yaml` with integrity hashes and licenses (no external CDNs unless explicitly approved); add QUnit tests; run ESLint/Stylelint/banana-checker in CI.
- **Tests, CI and static analysis:** keep unit/integration/parser/QUnit suites runnable through documented commands; PHPCS with MediaWiki standard and complexity gate; Phan/Psalm with security checks enabled (do not suppress `SecurityCheck-*`); `minus-x`, parallel-lint, `validateRegistrationFile`; no live network in tests; coverage at or above baseline, aiming for 70–80% line/branch coverage of refactored code and 100% of small pure helpers.
- **Docs and packaging:** accurate `README`/`INSTALL`, documented configuration and `docs/hooks.md` for provided/consumed hooks (names, by-ref arguments, call sites, external consumers); document BC shims and deferred work; keep secrets, caches, `vendor/`, `node_modules/` and personal tooling out of the extension root.

## Stop and ask before

- changing observable output, exception text, log messages, API results, hook/parser-function registration or names, special-page URLs, DOM ids/classes or message keys;
- adding or changing types/modifiers on public or protected symbols that third parties may subclass or override;
- moving classes to a namespace, renaming classes/files or changing hook callback strings;
- changing database schema, indexes, migrations, jobs or maintenance semantics;
- changing security behaviour, permissions, CSRF/POST requirements, escaping, sanitisation or privacy policy;
- deleting anything that looks unused but may be a hook, BC shim, alias, template, trait or content dependency;
- raising the minimum MediaWiki/PHP version, adding dependencies or replacing core APIs;
- running repository-wide formatters, mass renames or namespace migrations.

## Handoff report

Include:

```text
Summary: <what changed and why>
Work packages / issues: <WPn / issue ids>
Files changed: <git diff --stat>
Verification:
- <command> — <result>
- <command> — <result>
Contracts preserved: <hooks, output, API, config, messages, DB>
Open risks / follow-ups: <list or none>
Git status: <clean or uncommitted files; no commit/push unless authorised>
```
