# Mutation testing

The unit tests and the code have one author, so a green suite says little by itself. This check asks the other
question: **when the code is wrong, does a test fail?**

Pest changes one detail of the code at a time (a *mutant*: `>` becomes `>=`, a call is removed, a `return` comes too
early) and runs the tests that execute that line. A mutant no test notices *survived*: the suite would let that wrong
answer through. The **score** is the share of mutants that were noticed. Code that no test runs counts against it.

## Run it

```bash
composer mutate                                                      # everything, about two minutes on 8 cores
tests/mutation/run.sh --path=modules/edgeperf/src/Html.php --min=0   # one class, while you write its tests
tests/mutation/run.sh --id=01612b013a4aa10d                          # one mutant again, by the id printed with it
```

It needs PHP with a coverage driver (pcov). Where PHP has none, the script starts itself again in a PHP 8.4 container
(`Dockerfile`, built on first use on top of the lab's WordPress image). The container gets a copy of the repo, no
network and no privileges: a mutant is this plugin with a fault put in, and before the copy one of them wrote files into
the repo. CI installs pcov itself (job *Mutation tests*) and needs no container.

Mutated: `modules/edgeperf/src` (the core) and `modules/edgeperf-wordpress/src/Updates.php` (the update notice). The
adapters are tested in browsers (`tests/e2e/`), not here. A new path goes into `paths` in `settings` **and** into
`<source>` in `phpunit.xml`; without the second, every mutant in it counts as not covered.

## The number

`min` in `settings` (beside `run.sh`) is the lowest score a run may have; below it the command fails. It only moves up:
raise it when the score has risen by a whole percent.

| Run | Mutants | Noticed | Survived | Not covered | Score |
|---|---|---|---|---|---|
| 2026-12-30, first, core only | 2091 | 1538 | 437 | 116 | 73.55 % |
| 2026-12-31, core and update notice | 2289 | 2095 | 107 | 87 | 91.52 % |
| 2026-12-31, with the theme's labels and the links not yet drawn | 2310 | 2113 | 107 | 90 | 91.47 % |

"Noticed" includes the mutants that made a test run forever and were stopped (17, then 19 and 19).

## When the score falls

A change came in without a test that would notice it going wrong.

1. Read the list above the score: every survivor has its file and line, the change that was made, and an id.
2. For each one in the code you changed, write the test that fails with that change. Compare whole results (`toBe`):
   most survivors of the first run passed a `toContain`, which lets output through that is wrong beside the match.
3. A mutant that no input can tell from the code is *equivalent*. Add it to the groups below, with the reason.
4. Never lower `min` to get a push through. If the score fell because code was removed, say so in the commit.

## Survivors that stay

**Not covered, 87.** 86 are on lines PHP does not execute: constants, property defaults, parameter defaults. Pest
reports a mutant there as not covered whatever the tests do. The limits those constants hold are tested at their edges
(4096 and 4097 bytes, 30 days and one second more). The last, `LcpImages.php:114`, cannot be reached.

**Survived, 107.** Read one by one on 2026-12-31:

| Kind | Mutants |
|---|---|
| `limit` 1 → 2 where the pattern can match once (anchored with `^`, or the one `class` attribute of a tag) | 14 |
| `-1` → `0` in `preg_split`: both mean "no limit" | 2 |
| A default nobody can see: `?? ''` → `?? 'PEST Mutator was here!'`, then read as options or compared with one word | 13 |
| A cast, `array_values`, `trim` or `strtolower` that changes nothing for the values that can arrive | 28 |
| `=== false` → `=== true` after a PHP call that failed, where the next condition catches the failure too | 6 |
| `LcpImages`: offsets one off on both sides of the same cut, comparisons of positions that are never equal | 11 |
| `Stylesheets`: name of the temporary file (5), order of the checks around `mkdir` (3) | 8 |
| `Stylesheets.php:74`: "older than a day" reads the clock itself; a test would need a clock it can set | 3 |
| `Profile`: the fingerprint's inner format (3), keys kept for text keys (2), two ways to the same result (2) | 7 |
| The rest, in the transforms, `InlineScript`, `Html` and `Updates`: no input found that tells them apart | 15 |

Not settled, so not tested on purpose: `HoldSlideshow.php:52` (a slideshow tag that is itself the first section: `>` or
`>=`?) and `PreinitLayout.php:190` (a slideshow without a list of slides).

## Traps

- **Never pass `--processes`.** Pest hands it to the run of every mutant, PHPUnit refuses the unknown option, and a run
  that fails counts as a mutant noticed: 100 % of the covered code, meaning nothing. `--parallel` alone uses the CPUs
  the process may use.
- **Every test file must run alone.** `--parallel` gives each file its own process; a class or function defined in
  another test file is not there.
- **`composer mutate` has no time limit** (Composer stops other scripts after 300 seconds).
- Ids change with the path of the repo and with every edit of the file: they are good for one sitting.
