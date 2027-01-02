# Changelog

## 4.10.4

### Patch Changes

- c574cbc: PRC Firebase no longer ships to its public mirror. The audience verification helpers moved to PRC Shared, so Datasets, Email Builder, and Quiz Builder load them from there.
- b573d50: Quiz Cast host and player screens now render on the live site. Ending a session now saves the group results before it removes the session, and keeps the session if a result cannot be saved.
  Saved results now follow the same rules as a solo submission: the score comes from the quiz's points, a quiz with Allow submissions off saves nothing, and answers inside synced patterns count.
- 8f4d2e8: Quiz submissions now store a score the server computes from the quiz's own answers, and reject answers that are not on the quiz.

## 4.10.3

### Patch Changes

- be5eb0b: Quizzes with Allow submissions turned off now refuse submissions sent straight to the submit endpoint, so their results, submission counts, and group tallies stop changing. Creating a group on such a quiz no longer adds the owner's answers to the group tally.
- 4143261: Quiz and results pages stay at the edge for two hours instead of 30 minutes for visitors who are not logged in, so a shared results link sends far fewer slow requests to the server. A results link whose results are not saved yet is kept for one minute only. Community group results now read Firebase once per group at a time and fall back to a recent copy, and a failed group read shows a retry message instead of "group not found".
- fc4f4ee: PRC Shared now provides the helpers that parse block content without disabled block bits and that expand synced patterns, block patterns and template parts. Quiz Builder, Apple News, Email Builder and Block Library use them.
- Updated dependencies [7d551f2]
- Updated dependencies [5d61908]
    - @prc/block-bits@1.0.6

## 4.10.2

### Patch Changes

- 419745f: Dark-mode styles now follow the site's dark-mode toggle, not only the visitor's OS setting. Before, a visitor with a dark OS who chose light mode still saw dark quiz answers, dark-mode icons, carets, logos, menus, the help center panel, and print view buttons. The toggle now marks the page with `data-color-scheme`, applies the stored choice before first paint, and the editor's Dark Mode Preview does the same in the canvas. World maps and the network diagram also follow the toggle. The print view's dark backdrop no longer turns white once pagination finishes.

## 4.9.6

### Patch Changes

- c4ed0fa: Admin lists, data forms, and settings screens now run on DataViews 22.1, the version that ships with Gutenberg 24.5. Row and bulk actions in admin lists show text labels such as "Edit" and "Move to trash" instead of icons.
- 035be63: The Forms, Quizzes, and Datasets DataViews lists now declare their fields once in PHP through the shell's Entity Fields bridge. Labels, filter options, and sort settings come from PHP. Renders and value getters come from each plugin's field module. The duplicated filter options in the list boot data are gone.
- Updated dependencies [c4ed0fa]
    - @prc/components@1.3.5

## 4.9.1

### Patch Changes

- 867486e: The post publish pipeline now comes from `plugins/prc-shared/primitives/` instead of the `prc-post-publish-pipeline` plugin. These plugins no longer list that plugin in `Requires Plugins`. Publish, update, unpublish, and trash hooks fire the same way as before. The mu-plugin loader boots the pipeline once, so PRC Shared now runs it on the platform.
- f90ebc3: Removed the one-time `wp prc quiz counts migrate|verify|cleanup` commands now that quiz submission counts have been migrated to Firebase.
- 1d96db5: These plugins now require the renamed PRC Shared plugin, `prc-shared`, instead of `prc-scripts`.
- f8730c1: PRC Shared now loads the shared PRC primitives library for every PRC plugin when the plugins run outside PRC Platform. Plugins no longer bundle their own copy, so standalone installs need PRC Shared active.
- Updated dependencies [1d96db5]
    - @prc/block-bits@1.0.5

## [Unreleased]

### Removed

- Legacy community-groups MySQL layer (BerlinDB `Community_Groups_Table` / `Community_Groups_Query` and `includes/legacy-groups/`). Groups are Firebase-only; lazy migration from MySQL has been removed.
- Composer dependency `berlindb/core`. The legacy `prc_quiz_community_groups` table may remain in the database for manual DBA cleanup.

## [1.4.0] - 2025-01-28

### Added

- Comprehensive README documentation for all quiz blocks
- Block relationship diagram showing architecture and data flow
- Individual README files for each block type:
    - `controller/README.md`: Main quiz orchestrator documentation
    - `pages/README.md`: Page container documentation
    - `page/README.md`: Individual page documentation
    - `question/README.md`: Question block documentation
    - `answer/README.md`: Answer choice documentation
    - `results/README.md`: Results container documentation
    - `embeddable/README.md`: Quiz embedding documentation
    - Result block documentation for score, table, histogram, and follow-us blocks
- `BLOCK-RELATIONSHIPS.md`: Comprehensive architecture diagram and documentation

### Documented

- Complete block hierarchy and parent-child relationships
- Context flow between blocks and data sharing
- Interactivity API integration and state management
- API endpoints and data formats
- Watch directives and callback functionality
- Usage patterns and best practices for each block

## [1.3.1] - 2025-01-28

### Added

- Watch directives to controller block for automatic user submission tracking
- `storeSelectedAnswers` callback to sync selections to context for other blocks
- `updateUserSubmission` callback to format selections for quiz API submission
- User submission model that matches quiz API format: `{ answers: ['uuid1', 'uuid2', ...] }`

### Changed

- Enhanced controller block with automatic data flow from user selections to API-ready format
- Improved integration between answer blocks and submission handling

## [1.3.0] - 2025-01-28

### Added

- Enhanced controller block with user submission tracking
- Watch directives for automatic data synchronization
- Context-based data sharing between blocks

### Changed

- Improved answer selection handling and state management
- Enhanced API integration for quiz submission

## [1.2.0] - 2025-01-27

### Added

- Quiz controller block with interactivity features
- Answer selection and validation
- API integration for quiz submission
- Local storage for state persistence

### Changed

- Improved quiz navigation and user experience
- Enhanced error handling and validation

## [1.1.0] - 2025-01-26

### Added

- Basic quiz structure with pages and questions
- Answer blocks with selection functionality
- Results display blocks
- Embeddable quiz functionality

### Changed

- Improved block editor experience
- Enhanced styling and responsive design

## [1.0.0] - 2025-01-25

### Added

- Initial quiz builder plugin structure
- Core quiz blocks (controller, pages, questions, answers)
- Basic API integration
- Results display functionality
