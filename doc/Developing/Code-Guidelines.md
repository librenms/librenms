# Contribution Guidelines

These are the things reviewers ask for most often. Following them gets your
pull request merged in fewer rounds. Device support has its own rules in
[Support for a new OS](Support-New-OS.md).

## Ask first

Open an issue or ask on [Discord](https://discord.gg/librenms) before you
write code for:

- a new feature, module or [polling method](Polling-Methods.md)
- a new config setting
- a new API endpoint
- changes to permissions or authentication
- refactors that touch many areas, or anything over about 500 changed lines
  (not counting test data and MIBs)

Link the discussion in your pull request. Pull requests that change direction
without agreement may be closed.

## Usually not accepted

- Config settings that work around a bug or suit a single site.
- New API v0 endpoints. API v0 is frozen; see [API v1](API-v1.md).
- API-only features, and one-off features that help a single setup.
- Install guides for niche distributions or third-party packages.

## Pull requests

- One concern per pull request. No style-only changes to unrelated code.
- Describe the problem and why your change fixes it, in your own words.
- Include a screenshot for web UI changes.
- `./lnms dev:check` passes. See [Validating Code](Validating-Code.md).

## Code

- SNMP: use [SnmpQuery](Using-SnmpQuery.md), never the `snmp_*` helpers.
  Avoid `options()`, `hideMib()` and `allowUnordered()`. Write OIDs in place
  as `MIB::name`, one per line in multi-OID walks. Use `cache()` only when the
  same query runs again.
- Every extra SNMP request or per-row query runs for every device.
- Call `throwIfConnectionError()` before deleting rows the device did not
  return.
- OS-specific logic goes in the `LibreNMS/OS` class or a trait it uses;
  modules stay generic. Discovery interfaces return a Collection of unsaved
  models. Use `getDevice()`, not `getDeviceArray()`.
- Database: Eloquent or the query builder with portable SQL, never the `db*`
  helpers. No business logic in models. Migrations work on MySQL, MariaDB and
  SQLite, and keep existing attributes when modifying a column.
- Validate with Requests, never `$_POST` or `$_GET`.
- `match ($value)` for mappings, if/elseif for conditions, never `match (true)`.
- Reuse existing helpers (`LibreNMS\Util\IP`, `Html`, `Number`,
  `StringHelpers`, `UserFuncHelper`, Carbon) and UI components.
- The UI must look native: existing Blade components and Tailwind utilities,
  `__()` translations, escaped output.
- Never add entries to `phpstan-baseline*.neon`; fix the code instead.
- Keep comments few and short. Do not narrate the code or the change.
- Laravel Pint checks the code format. See
  [Code Formatting](Validating-Code.md#code-formatting).

## Tests

A test must fail when the behaviour it covers breaks. Do not add tests that:

- compute the expected value with the code under test or a copy of its logic
- assert what the test itself set up, such as a mock's return value
- only exercise PHP, Laravel or a library, not LibreNMS code
- check that a class, method, constant or setting exists, or that removed code
  stays removed
- cover cases that do not happen in practice; they record what the code does,
  not what it should do

## AI tools

You may use AI tools, but you are responsible for every line. Read, run and
understand the change before you open the pull request, and remove generated
noise such as narrating comments and unused code. Pull requests that look like
unreviewed LLM output may be closed without review.
