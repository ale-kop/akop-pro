# Contributing

- **[`AGENTS.md`](AGENTS.md) holds the rules** — architecture, tenancy, language,
  migrations, tests — for people and coding agents alike. Read it first.
- **New work starts as a spec**, a Markdown file in
  [`docs-and-specs/`](docs-and-specs/), before any code: what is decided, why,
  and what "done" looks like.
- **Before a pull request, everything passes**: `composer test` (PHPUnit),
  `npm test` (Vitest), `cd direct-connection && npm test`, and
  `./vendor/bin/pint --test`. CI runs the same.
- Code and documentation are in English; everything the user reads is in
  Brazilian Portuguese.
- **No personal data, anywhere**: invent every name, number and message in code,
  tests, specs, commits and issues. The history is public too.
- Security problems are reported in private, never in an issue: see [`SECURITY.md`](SECURITY.md).
