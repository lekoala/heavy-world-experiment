# Heavy World skill for agents on large PHP applications

Use this template to give a coding agent direct access to Heavy World's
measured findings and best practices when it designs, optimizes, validates or
reviews a large PHP application.

## Adapt the skill

1. Copy the skill folder into your agent's skills directory (for example
   `.claude/skills/heavy-world/` or the equivalent for your agent).
2. The skill references `docs/findings.md` in this repository as the canonical
   evidence source. Agents working offline can be given a copy of the findings
   index alongside the skill.
3. If useful, add a pointer like this to the project's `AGENTS.md`:

   ```markdown
   Use the `heavy-world` skill when designing, optimizing or validating this
   application: validation workflow economics, fixture lifecycles, transaction
   boundaries, SQL demand, representation, caching, coordination, guarantees
   and observation discipline. Check each conclusion's validity conditions
   before applying it.
   ```

## What the skill is not

The skill transmits directional, measured knowledge with explicit validity
perimeters. It is not a benchmark scoreboard, not a framework recommendation,
and not a substitute for measuring when the application's shapes differ
materially from the laboratory's.
