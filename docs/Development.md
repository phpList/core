# Development

For code style, tests and the pull request workflow, see the
[contribution guide](../.github/CONTRIBUTING.md).

## Running the web server

The phpList application is configured so that the built-in PHP web server can
run in development and testing mode, while Apache can run in production mode.

Please first set the database credentials in `.env` (created from `.env.dist`
on `composer install`/`composer update`).

### Development

```bash
APP_ENV=dev php -S 127.0.0.1:8000 -t public/
```

The server will then listen on `http://127.0.0.1:8000`. You can stop it with
CTRL + C. Without `APP_ENV`, `public/index.php` runs in production mode.

### Testing

By default the tests use a MySQL database named `phplist`. To use an in-memory
SQLite database instead (no MySQL server needed), set this in `.env.test.local`:

```
PHPLIST_DATABASE_DRIVER=pdo_sqlite
PHPLIST_DATABASE_PATH=:memory:
```

To run the web server in the test environment, use `APP_ENV=test`. For console
commands, use `--env=test`.

### Production

For documentation on running the application in production mode using Apache,
please see the
[phpList base distribution README](https://github.com/phpList/base-distribution).

## Changing the database schema

Schema changes are made in the Doctrine models and shipped as migrations:

1. Change the entity mapping under `src/Domain/`.
2. Add a migration in `src/Migrations/`, for both MySQL and PostgreSQL. Do not
   edit existing migrations.
3. Keep the schema compatible with phpList 3, so that existing installations can
   still be migrated.

CI runs the migrations on an empty database and validates the result against
the Doctrine mapping (see `.github/workflows/migrations.yml`).

## Translations

To extract translation strings from the source into an XLIFF catalog:

```bash
php bin/console translation:extract --force en --format=xlf
```

The catalogs live in `resources/translations/`.

## Generating class documentation

See [PHPDOC.md](../PHPDOC.md).
