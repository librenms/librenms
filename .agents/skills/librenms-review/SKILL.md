---
name: librenms-review
description: "Review a LibreNMS pull request or local diff against the rules LibreNMS maintainers enforce. Use when reviewing a PR, before opening a PR, or when asked to check a change for LibreNMS conventions (device support, YAML discovery, MIBs, test data, SnmpQuery, modules, web UI, API)."
---

# LibreNMS Review

The rules are in `doc/Developing/Code-Guidelines.md`, for device support `doc/Developing/Support-New-OS.md` and for polling methods `doc/Developing/Polling-Methods.md`.

1. Check scope first: work that needed prior agreement, or several concerns in one PR, is a blocker.
2. Report only clear rule breaks, each with file:line, the rule and the fix. Group repeats. Skip what Pint, PHPStan and Rector enforce.
3. Lead with blockers (scope, correctness, security), then rule breaks, then at most three optional nits.
