---
description: After implementation, re-examine the milestone's tests with Bruno - what they protect, what is missing
---

Rethink the tests for the current milestone. This is a teaching conversation with Bruno, who is studying the tests. Go slowly and do not change any test until he agrees.

1. List every test added or changed on this branch (`git diff main --stat -- tests/`).
2. For each test, explain in plain words:
   - **What it protects**: the rule or behaviour, and which acceptance criterion or `CLAUDE.md` rule it maps to.
   - **How it works**: walk through the code line by line where it helps (setup, action, assertion). Name the Pest/Laravel features it uses and why.
   - **How it could fail**: what change in the app would turn it red. If it could never realistically fail, say so.
   - **Weaknesses**: too weak (passes even when the feature is broken), too brittle (breaks on harmless changes like copy or markup), slow, or testing implementation instead of behaviour.
3. Then look for gaps:
   - acceptance criteria covered only by a manual check,
   - failure paths and edge cases (empty, invalid, unauthorised, boundary dates),
   - `CLAUDE.md` rules the milestone touches (privacy, under-13s, UTC, one answer per profile),
   - tests that are redundant and could go,
   - **tests that will break when their dates pass.** A test with fixed dates that the code compares with `now()` (`upcoming()`, the date filters, the sync) must set the clock with `$this->travelTo(...)`. `freezeTime()` is not enough, because it stops at the real date and the test breaks once that date has passed (the identical-twins tests, 14 Dec),
   - **code the branch added that no test runs.** Run the suite with coverage into the scratchpad, because in agent mode Pest prints JSON instead of the coverage table: `herd coverage -d memory_limit=2G vendor/bin/pest --coverage-clover=<scratchpad>/clover.xml`. For each PHP file in `git diff main --name-only -- app/`, list the lines with `count="0"` that the branch added or changed (`git diff main -U0 -- <file>`). Show Bruno the file, the lines and what they do. For each one, say whether a test is worth adding (behaviour, a failure path, a privacy rule such as a mail's text) or not (framework wiring, production-only setup). The goal is no untested new behaviour, not a percentage. Mention the overall line coverage once, for the record.
4. Propose a short list: tests to add, change or remove, each with a one-line reason. Mark your recommendation.
5. Wait for Bruno's decision. Apply only what he agrees to, one change at a time: explain each new or changed test the same way before running it, then suggest `git add <paths>` and a commit message, and wait until he has committed. Run `/verify` after the last one.
6. Note the outcome (what was added, changed, rejected and why) so `/wrap-up` can put it in the session log.
