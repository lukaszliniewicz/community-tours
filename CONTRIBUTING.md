# Contributing

Thank you for looking into this. Bug reports, questions and pull requests are welcome. For
anything larger than a fix, please open an issue first, so that we can agree on it before you
spend an evening on it.

## Set up

You need Node.js 22.13 or later, PHP 8.2 or later with GD, EXIF and SQLite, and Composer.

```sh
npm --prefix frontend ci
composer --working-dir=wp/community-tour install
composer --working-dir=wp/community-tour/mcp install
npm --prefix frontend run build
```

Then link or copy `wp/community-tour` into the `wp-content/plugins` folder of a WordPress on
your computer. After a change in `frontend/`, build again and reload.

## Test

```sh
npm --prefix frontend run verify
composer --working-dir=wp/community-tour test
```

`verify` runs the linter, the type checks, the tests, a build, and the tests of that build.
In `wp/community-tour`, `composer lint` and `composer analyse` check the PHP without running it.
Tests are found by name, so a new one needs no registration:

- `frontend/tests/*.test.mjs` and `*.test.ts` run on the source,
  `frontend/tests/build/*.test.mjs` on a build.
- `wp/community-tour/tests/*.php` run one by one. To run some of them, add part of a name:
  `composer --working-dir=wp/community-tour test -- rate-limit`.

Some of the PHP tests need a real WordPress and a MariaDB or MySQL database, **whose tables
they delete**. They are skipped until you name both:

```sh
export COMMUNITY_TOUR_TEST_WP=/path/to/an/unpacked/wordpress
export COMMUNITY_TOUR_TEST_DB=127.0.0.1:3306/user/password/community_tour_test
```

The name of the database must contain "test". `mcp-sign-in.php` also needs a copy of the
plugin WordPress MCP Connect in `COMMUNITY_TOUR_TEST_CONNECT`, and is skipped without it.

`tests/platform-rest-routes.txt` lists every REST route and method, so that a new one is
always a decision. Sites with the IARF Network plugin refuse routes that the Network does not
know, so please mention new ones in the pull request.

## Send a change

- Work on a branch and open a pull request against `main`. The checks have to pass, and
  CodeRabbit writes a first review.
- Add a test that fails without your change.
- Keep a pull request to one subject, and describe what somebody using the tours will notice.
- Texts that people see are in British English, short, and without technical terms. They go
  through `__()` or `_n()`, in PHP as well as in the app (`frontend/src/i18n.js`), as whole
  sentences.
- Everything here is under the [GPL, version 3 or later](LICENSE), and so is what you
  contribute. A new dependency needs a licence that fits.

`scripts/package.sh` builds the plugin as a zip in `dist/`, the way a release does.
