# LibreNMS Rules

- Follow `doc/Developing/Code-Guidelines.md`. For device, OS, sensor or MIB work, use the `add-os-support` skill (`.agents/skills/add-os-support/SKILL.md`).
- For polling method, secret type or data source work, use the `add-polling-method` skill (`.agents/skills/add-polling-method/SKILL.md`).
- Before opening a pull request, review the change with the `librenms-review` skill (`.agents/skills/librenms-review/SKILL.md`).
- Run `./lnms dev:check` and `composer test:types-new` before finishing.
