# Developing Quick SEO

## Checks

Copy `tests/.env.example` to `tests/.env` and fill in the test databases (their names must contain “test”:
every run drops everything in them). Then:

- `composer check` runs everything at once: the suite on Craft 5 and 6 with PostgreSQL and MariaDB, the coding
  standard, PHPStan for both Craft versions, and the JavaScript tests.
- `composer test:pgsql`, `composer test:mysql`, `composer test:craft6` run one of them. Add
  `-- --filter=…` for some of the tests. `QS_TEST_FRESH=0` reuses the last install, which is quicker while
  working on one test.
- `tests/quick` does what `composer check` does, with each suite in two halves (`QS_TEST_PART=1` and `2`) side by side.
  The second halves need databases of their own, named like the first with `_2` at the end.
- `node tests/a11y/cp-axe.mjs <siteUrl> <username>` opens the control panel screens of a running site and checks
  them with axe-core, at a desktop and a phone width. The file's first lines say what it needs.

- `tests/schemas` gets the sitemap schemas of sitemaps.org and Google, once. Without them, the test that checks
  every file against them is skipped.
- `php tests/benchmark-sitemaps craft5|craft6` makes the sitemaps of 100,000 pages and says how long it took.
  `php tests/benchmark-pages craft5|craft6` measures what a page costs, also with 50 sites and 10,000 redirects. The
  numbers in `docs/performance.md` come from these two.

No test may reach another server: `Compat::$httpHandler` refuses every request that has no recorded answer.

Craft 6 is a separate site, found at `../../craft6` or `QS_CRAFT6_ROOT`, with this plugin linked in as a
Composer path repository. The tests use its packages, with a config and storage folder of their own.

Every combination installs Craft and the plugin, then adds the seed project in `tests/Support/SeedProject.php`:
three sites in two languages, sections, nested entries with and without URLs, images, and products on Craft 5.

## How it is put together

- One code base for both Craft versions. What differs is behind `helpers/Compat`, with the classes in
  `compat/craft5` and `compat/craft6`; everything else uses APIs both have, Craft 6's through its Yii 2 adapter.
- Structure (what a section's pages get by default) is in project config. Content (site identity, redirects) is
  in the database.
- `services/Pages` works out what one page says, as an immutable `PageSeo`; the head, JSON, GraphQL and previews
  all read that. `services/PageIndex` keeps the main values of every page in a table, for lists and counts.
- `services/Sitemaps` divides the page index into files of up to 2,000 addresses, with one query a site. When a
  file is made, each row is checked against the entry, the SEO field and the defaults as they are then, so the
  index being behind can't make a hidden page appear. Files are kept in the cache with a tag for each section.
- robots.txt, sitemaps and the other files at the root of a host are routes, never files on disk. Sites that
  share a host share them.
- `services/Redirects` is only asked when Craft is about to say “not found”, so pages that exist cost nothing. Rules
  marked “even if there's a page” are the exception, and are read from the cache. `services/PageMoves` makes rules
  when pages move or go; `services/NotFound` counts missing addresses within fixed limits.
- AI crawlers and assistants are in `src/data/ai-crawlers.php`, by what they do: training, search, or opening pages for
  people. `services/RootFiles` puts the choice for each kind into robots.txt; rules somebody typed for a crawler by name
  count instead.
- `services/MarkdownViews` makes the Markdown of a page from the HTML that was just rendered for the same request, so it
  can't show anything the page doesn't. It's never cached, and Blitz is told to stay out of such requests.
- `services/AiTraffic` counts by day, page and name, with a limit on rows a day. It sees only what reaches Craft.
- `services/Google` holds the connection: tokens are encrypted, and every error from Google becomes a `GoogleException`
  with a reason that code can act on. `services/SearchConsole` fetches figures day by day in steps that can stop
  anywhere, `services/SearchReports` reads them, and `services/IndexMonitor` asks Google's index about pages within
  the daily limit. Tests use `tests/Support/FakeGoogle`; nothing in them reaches Google.
- Reports end on the last day Google has final figures for, never today, so its delay can't look like a drop.
- Google's reasons for leaving a page out are words, not codes. `src/data/index-states.php` has those known now;
  any other is shown as Google writes it.
- `services/Audits` opens every public page of a site as a visitor would, in steps of some seconds that can stop anywhere
  or run twice. `audit/Probe` opens addresses: for other websites only public ones, connected to the very IP address that
  was checked. `audit/PageChecks` judges one page, and what takes all pages (shared titles, pages nobody links to) is
  worked out at the end. `audit/Kinds` lists everything an audit can find; `services/AuditIssues` keeps the findings, so
  that one that's ignored stays ignored.
- `services/Links` knows which page links where, from the fields when a page is saved and from the page itself when an
  audit opens it. `services/LinkChecks` asks other websites, one at a time for each, whether their page is still there.
- `services/Alerts` sends one message when something goes wrong and one when it's over. A webhook's address is a secret:
  it's only ever the name of an environment variable, and no message or log has the address.
- `services/PageSpeed` asks Google about a few pages. The key goes in a header, never in the address.
- `services/Writer` has titles, descriptions and social texts written. `ai/Generator` is who writes: `ai/HttpGenerator` with
  the site's own key on Craft 5, `compat/craft6/TaskGenerator` through Craft's AI tasks on Craft 6. A page that's hidden from
  search or closed to visitors is never sent. What comes back is a suggestion, in a table of its own; only `accept()` puts
  one on its page. Tests use `tests/Support/FakeGenerator`.
- `mcp/Tools` are the tools for Craft's MCP server. Each has its permission in both versions' attribute and checks it once
  more itself. They call the same services as the screens, so the same rules hold.
- `helpers/Actor` knows who is making a change: somebody in the control panel, an assistant, an import, the system. The
  services write that to `services/Activity` with what changed. `services/Assistants` is the switch that pauses AI.
- `import/` has the importers. An `Importer` works in steps that can stop anywhere, changes nothing in a dry run, and
  counts what happens in a `Report`; `services/Imports` runs it in the queue and keeps the last report. It leaves alone
  what's set in Quick SEO already unless told to replace it, so running one twice changes nothing. SEOmatic's Twig is
  never run: `import/TwigTexts` turns what it knows into placeholders, and the report says what it couldn't.
- `import/Pages` is the same for a CSV file of SEO fields. A cell that a spreadsheet could take for a formula gets a
  mark that's taken off again when the file comes back.
- `tests/fixtures/seomatic.json` and `retour.json` were written by the real plugins. `tests/capture-importers` makes them
  again from a site that has both.
- `events/` are the few events for other developers. They're triggered in the services, so that every channel agrees.
- A file at the root of a host has one way out, `RootFiles::get()`, for visitors and for GraphQL.
- `integrations/Blitz` clears its pages when settings change, or when a redirect takes the place of a page that's cached.
- `tests/Integration/DocsTest.php` runs the examples in `docs/`, and checks that every event and command is in there.
- `tests/Integration/PermissionsTest.php` lists every action with its permission. A new action has to be added there.
- Everything with a schedule is a step in `services/Scheduler`: safe to repeat, and one failing step doesn't
  stop the others.
- Every template's name, or its folder's, starts with an underscore. Craft shows any other template of a plugin at its
  own address, without a controller that checks permissions.
- The control panel's scripts are ES modules without a build step. `text.js` fills in placeholders like
  `services/Placeholders` does; `tests/fixtures/placeholders.json` holds both to the same cases.
- `_chart.twig` puts the numbers in a table, and `chart.js` draws from that table, so there is one source for both.
- `analysis/` checks what a page says and how it's written. `Reader` takes the text from the element's fields,
  `TextChecks` and `SearchChecks` judge it, `Report` turns that into a score. PHP runs all checks, so every page has
  a stored score without anyone opening it. In the browser, `analysis.js` repeats only `SearchChecks`, which depend on
  what's being typed; the rest comes from `quick-seo/analysis/page` after each autosave.
  `tests/fixtures/analysis.json` holds both to the same results, and a test compares the stored scores of all seed
  pages with those the field shows.
- A check only runs when the entry's fields let someone pass it: no advice about links in an entry without rich text.
  What depends on a language is in `src/data/languages`. Other languages get the checks that need none of it.
- Search results cut titles off by width, so letters are measured with `src/data/letter-widths.json` (and the same table
  in `letter-widths.js`), not with the fonts a computer happens to have.
- The plugin registers no element types and never evaluates Twig from stored data.

## Translations

Texts are in English in the code, as `Craft::t('quick-seo', '…')` or `'…'|t('quick-seo')`, and scripts get theirs from the
template. `src/translations` has a file for each language. `tests/Integration/TranslationsTest.php` reads every text from
the source, with `tests/Support/Strings.php`, and fails when one is missing or no longer used, when a placeholder or plural
doesn't match, when a language's own quotation marks aren't used, or when a template or script has a text of its own.

- Address people formally: “Sie”, “vous”, “usted”, and “u” in Dutch.
- When an English text changes, change its key in all four files.
- What's cached or written down for everybody can't be in the language of whoever came first:
  `Compat::withLanguage()` makes it in the site's, and the activity log keeps the English name and translates it on
  display.
- A text that's put together from parts, or handed on in a variable, has to be known to `Strings::PASSED_ON`.

## Decided after the security review

Every action, route, GraphQL field, MCP tool, importer, upload and outgoing request was checked before 1.0. Two things were
left as they are, on purpose:

- With a proxy in `config/guzzle.php`, the proxy looks up addresses, so the connection isn't tied to the IP address that was
  checked. Whoever sets up a proxy decides what it may reach.
- The button that writes a title or description works on a page that isn't public yet, because its editor asks for it, there,
  and may see the page. Writing for many pages at once, in the background or through an assistant never sends such a page.

## Things to know

- Since Craft 5.12 a new asset volume keeps an asset only on the sites it was given to, so a chosen image may
  not exist on the site being shown.
- Craft remembers whether there is one site or several. Code that adds a site and carries on in the same
  process has to call `Craft::$app->getIsMultiSite(true)`.
- Craft doesn't change the addresses of nested entries when their owner's address changes. They keep the old one
  until they are saved again, and get a redirect then.
- The control panel adds `site` to its requests by itself, so a list's own filter needs another name. A form field
  called `redirect` is where Craft goes after saving.
- Craft 6 replaces the markup of the SEO field after each autosave that changes it, also while someone types.
  `field.js` hands the open tab, the focus and what's half typed over to the field that takes its place.
- Craft 6 sends headers later than Craft 5, and adds a script to what it takes for HTML until then. Answers that
  aren't HTML go through `Compat::answerAs()`.
- A new Laravel site has a `public/robots.txt`, which the web server serves instead of the plugin's.
- Craft 5 tells scripts about saved drafts with `Craft.ElementEditor`'s `afterSaveDraft`; Craft 6's entry page doesn't.
- On Craft 6 the control panel's content is always inside a form of Craft's. A form of the plugin's own in there works,
  because the page is put together by a script, but selectors like `form:has(…)` find Craft's too.
- `Plugins::savePluginSettings()` keeps only the settings it's given. Screens save through
  `helpers/StoredSettings`, which adds what the others have saved.
- The queue on Craft 6 runs one job for each request from the browser, so a long audit moves on without a worker only
  while somebody has its screen open.
- Craft 6 has Guzzle 8 and Craft 5 has Guzzle 7. What's in an exception differs, so `audit/Probe` notes answers and errors
  while they come in.
- Many sites print plain text fields as Markdown, so `Text::fromMarkdown()` reads such a text as visitors see it.
- Craft's `Query::scalar()` turns decimal numbers into whole ones.
- Craft 5 hides an MCP tool from a user without its permission, and tools that change something need the token's write
  scope. A tool without `readOnlyHint: true` counts as one that changes something.
- For an AI service of one's own, the key's variable has to start with `QUICK_SEO_AI_`. Otherwise somebody who may change
  the settings could have any secret of the server sent to an address they typed.
- On Craft 6 a field shows only one thing next to its label, so `_field/input.twig` puts the tag and the button into one.
