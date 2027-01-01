# PRC Quiz Builder (`@prc/quiz-builder`)

This plugin adds the `quiz` post type and the blocks that editors use to build scored, typology, and freeform quizzes. Readers take the quizzes, and results and community groups are stored in Firebase.

## Code map

- Bootstrap: `prc-quiz-builder.php`, then `includes/class-plugin.php`. Block PHP loads from `src/` when the environment is `local`, and from the build folder (build output, not in git) elsewhere.
- PHP: `includes/`, and one class in each block folder. Blocks: `src/`. The shared editor components and the analytics panel are separate workspaces: `includes/shared-components/` and `includes/inspector-sidebar-panel/`.
- REST (`prc-api/v3/quiz/*`): `includes/class-rest-api.php`. Ability: `includes/class-ability.php`. WP-CLI: `includes/class-cli-report.php`, `includes/class-cli-build-audience.php`.
- Depends on: `prc-shared` and `prc-block-forms`. It also needs `prc-firebase`, which the plugin header does not list. `includes/class-audience-service.php` loads a trait file from `plugins/prc-shared/includes/` with `require_once`.
- Used by: `prc-quiz-cast` and `prc-user-accounts` (PHP classes and filters), the three typology and personality quiz plugins, and `prc-interactive-features` (the `prc-quiz/controller` store).

## Rules: do not break

- Each submission runs in `run_once()` in `includes/class-rest-api.php`. Errors and `persisted: false` must stay retryable. If you store one as final, a retry replays it and the submission is never saved. If you add a Firebase request, check that `SUBMISSION_LEASE_TTL` still covers the sum of the timeouts. Keep the archetype read before the group write, so that a failed read does not add the reader to the group.
- The archetype hash is the MD5 of the answer UUIDs, joined in order (`src/controller/scoring.js`). It is the Firebase key and part of the results URL. A change to the order or the format breaks saved results links.
- A route that stores a result uses `includes/class-scoring.php`: `Scoring::accepts_submissions()` for the Allow submissions setting, and `Scoring::score_submission()` for the answers, hash, and score. The quiz submit route and Quiz Cast `session-finalize` both do. Do not copy these rules, and do not store a score from the caller.
- Group reads are public. The `owner` field holds a Firebase uid. Pass group data through `Groups::without_owner()` in `includes/class-groups.php` before it goes to a response or a page.
- A submission must not write post meta. A post meta write changes the `last_changed` value of posts, which makes the cached post queries of the site stale. Counts go to Firebase through `includes/class-submission-counts.php`.
- Some logic exists in PHP and in JavaScript. Change both sides: `includes/class-group-capability.php` with `src/controller/group-capability.js` and `src/controller/score-buckets.js`, and `Pages::is_displayed()` in `src/pages/class-pages.php` with `src/controller/display-pages.js`.
- `src/controller/view.js` calls `actions.parseSubmissionRequest` when a quiz defines it. The typology and personality plugins use it to set the score. Keep the name and the request body shape. The submit route computes the score from the quiz's own answer points. It keeps the browser's score only on a `typology` quiz, or a `groupN` slug on a `freeform` quiz that has a results block listed in `Scoring::GROUP_SCORER_BLOCKS`. A new browser scorer on a `freeform` quiz must add its results block to that list, or the server replaces its score.
- `includes/class-edge-cache.php` keeps anonymous quiz and results pages at the VIP edge for two hours. The HTML of a quiz URL must be the same for every visitor who is not logged in. If you add output that depends on the visitor (a cookie, a group, a reader session), exclude that request in `Edge_Cache::is_cacheable()`, or render it in the browser. The header mechanics come from `PRC\Primitives\Edge_Cache\Edge_Cache` in prc-shared; reuse it for any other edge-cache header.
- Group reads go through `Object_Cache::get_group_data()` (lock, stale copy, 15s error sentinel). After a change that must not be served again, such as an anonymized owner, call `purge_group_data()` on the quiz's blog, not `invalidate_group_data()`.
- Add each new REST route that writes to Firebase to `ROUTES` in `plugins/prc-firebase/includes/class-write-freeze.php`. A route that is not in the list continues to write during a freeze.

## Test

- PHP: `npm run test:php -- prc-quiz-builder`
- Other PHP tests are standalone scripts. Run one at a time: `php tests/prc-quiz-builder/phpunit/test-submission-run-once.php`
- JS unit (Jest): `npx jest --config plugins/prc-quiz-builder/jest.config.js`
- JS unit (Node): `node --test <file>` for the files that import `node:test`, such as `tests/prc-quiz-builder/unit/live-feedback.test.js`
- E2E (dev-env must run): `npx playwright test tests/prc-quiz-builder/e2e`
- Formal model: `npm run verify:formal -- quiz-submissions`
- Build: `npx turbo build --filter=@prc/quiz-builder`
- Add a changeset (`npx changeset`) when you change source files.

## Docs

- Developer docs: `docs/plugins/prc-quiz-builder/`
- User guide: https://docs.pewresearch.org/plugins/prc-quiz-builder/user-guide/ (`docs/plugins/prc-quiz-builder/user-guide.md`)
