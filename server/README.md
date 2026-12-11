# PharmicaPro server

Laravel API, stage-2 posting and the Filament back office. The design is frozen in `../docs/`.

## Local setup

Needs PHP 8.5 and PostgreSQL 18 (CI uses `postgres:18.7`).

```bash
cp .env.example .env && php artisan key:generate
PHARMICA_OWNER_PASSWORD=... PHARMICA_APP_PASSWORD=... database/bootstrap/setup.sh pharmica
php artisan migrate --database=pgsql_owner
```

`setup.sh` creates two roles: `pharmica_owner` owns the schema and runs migrations, and
`pharmica_app` is what the application connects as, with row-level security always on (TEN-1).

## Checks

```bash
composer test                                   # tests, against a fresh pharmica_test database
vendor/bin/pint --test                          # lint
php artisan rules:check --env=testing           # every required rule has a test (ENG-1)
php artisan migrations:checksums --check --env=testing   # migrations unchanged since release (ENG-5)
```
