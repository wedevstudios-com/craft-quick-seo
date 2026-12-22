# Developing Quick SEO

## Checks

Copy `tests/.env.example` to `tests/.env` and fill in the test databases (their names must contain “test”:
every run drops everything in them). Then:

- `composer check` runs everything at once: the suite on Craft 5 and 6 with PostgreSQL and MariaDB, the coding
  standard, PHPStan for both Craft versions, and the JavaScript tests.
- `composer test:pgsql`, `composer test:mysql`, `composer test:craft6` run one of them. Add
  `-- --filter=…` for some of the tests. `QS_TEST_FRESH=0` reuses the last install, which is quicker while
  working on one test.

- `node tests/a11y/cp-axe.mjs <siteUrl> <username>` opens the control panel screens of a running site and checks
  them with axe-core, at a desktop and a phone width. The file's first lines say what it needs.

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
- The control panel's scripts are ES modules without a build step. `text.js` fills in placeholders like
  `services/Placeholders` does; `tests/fixtures/placeholders.json` holds both to the same cases.
- The plugin registers no element types and never evaluates Twig from stored data.

## Things to know

- Since Craft 5.12 a new asset volume keeps an asset only on the sites it was given to, so a chosen image may
  not exist on the site being shown.
- Craft remembers whether there is one site or several. Code that adds a site and carries on in the same
  process has to call `Craft::$app->getIsMultiSite(true)`.
