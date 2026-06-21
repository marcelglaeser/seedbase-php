<p align="center">
  <img src="https://seedba.se/seedbase-logo-256.png" alt="SeedBase" width="120" />
</p>

# SeedBase PHP

Generate realistic, relationship-preserving, privacy-safe test data for your databases — and pull it straight into your local or CI database. This is the PHP SDK for [seedba.se](https://seedba.se), with first-class bridges for **Laravel** and **Symfony**.

You model (or import) a schema on the platform, generate datasets, and use this package to pull them into Postgres, MySQL, SQLite and more. Schema-aware, foreign-key-correct, reproducible by seed.

## Install

```bash
composer require seedbase/seedbase
```

Requires PHP 8.1+. Uses Guzzle under the hood, so it slots cleanly into Laravel and Symfony apps.

## Authentication

The client resolves a token in this order:

1. Constructor argument (`['token' => 'dr_sk_...']`)
2. `SEEDBASE_TOKEN` environment variable
3. `~/.seedbase/config.json` (`{"token": "..."}`)

Secret keys (`dr_sk_...`) are sent as `Authorization: Bearer ...`; legacy tokens as `Authorization: Token ...`. Only `https://` endpoints are accepted (except `localhost`/`127.0.0.1`/`::1`). Create a free account at https://seedba.se/register (no credit card) and grab a key under Settings → API keys.

## Command-line tool

The package ships a standalone CLI (`bin/seedbase`), mirroring the Python CLI. Install it globally and you get a `seedbase` command on your `PATH`:

```bash
composer global require seedbase/seedbase
# ensure ~/.composer/vendor/bin (or ~/.config/composer/vendor/bin) is on your PATH

seedbase login                       # browser device-flow, saves a token to ~/.seedbase/config.json (chmod 0600)
seedbase projects                    # list your projects (--json for machine-readable output)
seedbase generate <project-id> --seed 42 --rows 100 --wait
seedbase generations <project-id>    # list a project's generated datasets
seedbase pull <project-id> --to-file seed.sql   # download newest completed dataset (atomic .part + rename)
seedbase pull <project-id> --generation <id>    # without --to-file, the SQL is printed to stdout
seedbase config                      # show the active API URL and whether a token is set (token is masked)
```

`login` opens your browser, polls until you authorize, and stores the token. Every other command resolves auth like the SDK: `SEEDBASE_TOKEN` env → `~/.seedbase/config.json`. The API URL comes from `SEEDBASE_API_URL` → config → `https://seedba.se/api/v1`. Only `https://` is accepted (except localhost). Errors (including DRF field errors) go to stderr with a non-zero exit code.

## (a) Plain PHP

```php
use Seedbase\SeedbaseClient;

$client = new SeedbaseClient([
    'token' => 'dr_sk_...',          // optional — see resolution order above
    // 'api_url' => 'https://seedba.se/api/v1',
    // 'request_timeout' => 30,
]);

$projects = $client->listProjects();                 // paginated, fully followed

$generation = $client->generate($projectId, [
    'seed' => 42,
    'wait' => true,                                  // poll until terminal
]);

$sql = $client->download($generation['id'], 'sql');  // raw dump as string
file_put_contents('seed.sql', $sql);
```

### Available methods

| Method | Description |
| --- | --- |
| `listProjects()` | All projects (datasets), pagination followed |
| `getProject($id)` | Single project |
| `listGenerations($projectId)` | Generations for a project |
| `getGeneration($id)` | Single generation |
| `generate($projectId, $options)` | Trigger a generation; `['wait' => true]` polls to completion |
| `download($generationId, $format)` | Download a generated dataset (default `sql`) as a string |
| `exportConfig($projectId)` | Export the engine config |
| `importConfig($projectId, $config)` | Import an engine config |

All errors throw `Seedbase\SeedbaseException` with a readable message (including DRF field errors from the response body) and an optional HTTP status code via `getStatusCode()`.

## (b) Laravel

The `SeedbaseServiceProvider` is auto-discovered. Publish the config if you want to tweak it:

```bash
php artisan vendor:publish --tag=seedbase-config
```

Set your env:

```dotenv
SEEDBASE_TOKEN=dr_sk_...
SEEDBASE_PROJECT=your-project-id
SEEDBASE_SEED=42
```

Inject the client anywhere:

```php
use Seedbase\SeedbaseClient;

class ImportFixtures
{
    public function __construct(private SeedbaseClient $seedbase) {}

    public function handle(): void
    {
        $gen = $this->seedbase->generate(config('seedbase.project'), ['wait' => true]);
        // ...
    }
}
```

Pull a dataset into your database with the bundled seeder:

```bash
php artisan db:seed --class="Seedbase\Laravel\SeedbaseSeeder"
```

It triggers a generation, waits for it, downloads the SQL dump and imports it inside a transaction. Use it as a reference and adapt the import step to your schema if needed.

## (c) Symfony

Register the bundle in `config/bundles.php`:

```php
return [
    // ...
    Seedbase\Symfony\SeedbaseBundle::class => ['all' => true],
];
```

Configure it in `config/packages/seedbase.yaml`:

```yaml
seedbase:
    token: '%env(SEEDBASE_TOKEN)%'
    api_url: 'https://seedba.se/api/v1'
    request_timeout: 30
    project: '%env(SEEDBASE_PROJECT)%'
    seed: '%env(int:SEEDBASE_SEED)%'
```

`SeedbaseClient` is now an autowireable service:

```php
use Seedbase\SeedbaseClient;

class CatalogImporter
{
    public function __construct(private SeedbaseClient $seedbase) {}
}
```

Load data via a Doctrine fixture (`doctrine/doctrine-fixtures-bundle`). Wire `SeedbaseFixtures` with your project/seed and run:

```bash
php bin/console doctrine:fixtures:load
```

```yaml
# config/services.yaml
services:
    Seedbase\Symfony\SeedbaseFixtures:
        arguments:
            $projectId: '%seedbase.project%'
            $seed: '%seedbase.seed%'
        tags: ['doctrine.fixture.orm']
```

It triggers a generation, waits, downloads the SQL dump and executes it through the Doctrine connection — adapt the import step to your entities.

## Tests

```bash
composer install
composer test     # or: vendor/bin/phpunit
```

The test suite mocks Guzzle (no network) and covers token resolution, auth headers, HTTPS enforcement, pagination, error parsing and the generate/wait poll loop.

## Links

- Website: https://seedba.se
- Docs: https://seedba.se/docs
- API keys: https://seedba.se/settings?tab=api-keys

MIT licensed.
