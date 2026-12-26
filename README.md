# runresq/sensor-php

The RunRESQ sensor for PHP apps without Laravel: plain PHP, Symfony, Slim 4 and CodeIgniter 4. It catches errors, cleans them of personal data **on your server**, keeps them on disk and sends them to RunRESQ, for your support team. For a Laravel app use `runresq/sensor` instead.

Needs PHP 8.2 or later with the `ctype`, `curl`, `filter` and `mbstring` extensions. If the sensor has no settings, or anything of its own fails, your app runs as before.

## Install

1. In the app's main folder:

   ```bash
   composer require runresq/sensor-php
   ```

2. At the top of the app's first file (usually `public/index.php`), after the autoloader and after the app has set its own error handlers:

   ```php
   require __DIR__.'/../vendor/autoload.php';
   RunResq\Php\Sensor::start();
   ```

3. In the app's `.env` file (with Symfony, `.env.local`), or in the server's environment (your support team gives you the address and the key):

   ```dotenv
   RUNRESQ_ENDPOINT=https://your-agency.runresq.example
   RUNRESQ_API_KEY=...
   RUNRESQ_ENVIRONMENT=production
   ```

4. One cron line, for the user your web server runs as:

   ```cron
   * * * * * php /path/to/app/vendor/bin/runresq-sensor send
   ```

5. Check it:

   ```bash
   php vendor/bin/runresq-sensor verify
   ```

## Frameworks

These report the errors the framework catches and name each page by its route pattern.

- **Symfony** (6.4 or 7), last in `config/bundles.php`:

  ```php
  RunResq\Php\Framework\Symfony\RunResqBundle::class => ['all' => true],
  ```

  Clear the cache after adding it (`php bin/console cache:clear`): the route patterns are written then. A route added since the cache was built is counted as `/unmatched`.

- **Slim 4**, after `addErrorMiddleware()` and after `setDefaultErrorHandler()` if you set one:

  ```php
  $errors = $app->addErrorMiddleware(false, true, true);
  \RunResq\Php\Framework\Slim::register($app, $errors);
  ```

- **CodeIgniter 4**, first in `handler()` of `app/Config/Exceptions.php`:

  ```php
  \RunResq\Php\Framework\CodeIgniter::capture($exception, $statusCode);
  ```

  and, for page timings, at the end of `app/Config/Events.php`:

  ```php
  \RunResq\Php\Framework\CodeIgniter::register();
  ```

## What is sent

- For an error: its class, its message with personal data removed, the files and lines it passed through, the route pattern (or the script's name), the environment and release. **No request headers, no form fields, no query string and no address.**
- With each cron run: the server's load, memory and disk, how long requests took under each route pattern, the running commit and, unless `RUNRESQ_INSTANCE` is set, the server's host name.
- Once a day: the PHP version, the framework and the names and versions of the installed packages.

## When errors are sent

Under PHP-FPM and LiteSpeed, right after the visitor has the page. Elsewhere by cron. With no cron they are sent before the request ends, waiting at most one second.

## Where they are kept

In `var/runresq-sensor` when the app's web folder is `public` or `web` (add `var/` to `.gitignore`), else in a private folder in the system's temporary folder. The folder is closed to other users. Without cron, timings stop after two hours and take at most about 52 MB.

If the web server's user may not write there (an app whose files belong to a deploy user), no error is kept: make a folder outside the web root for that user and set `RUNRESQ_BUFFER_PATH` to it.

Root never creates the folder. If cron runs as root, set `RUNRESQ_BUFFER_PATH` to a folder you made for the web server's user; the command then works as that user.

## Settings

From the server's environment, else `.env.local`, else `.env`; an empty value counts as not set.

| Variable | Meaning |
|---|---|
| `RUNRESQ_ENDPOINT` | RunRESQ's address (`https`) |
| `RUNRESQ_API_KEY` | This app's key |
| `RUNRESQ_ENVIRONMENT` | The environment's name (else `APP_ENV`, else `production`) |
| `RUNRESQ_REPORT_ENVIRONMENTS` | Only these environments send errors, comma separated |
| `RUNRESQ_RELEASE` | The release the app runs |
| `RUNRESQ_RELEASE_COMMIT` | Its 40-character commit (else read from `.git`) |
| `RUNRESQ_INSTANCE` | A name for this server |
| `RUNRESQ_BUFFER_PATH` | The folder to keep events in |
| `RUNRESQ_FINGERPRINT_KEY` | A secret of yours, so that one bug groups the same way whatever a privacy rule removes |
| `RUNRESQ_SENSOR_ENABLED` | `false` switches the sensor off |
| `RUNRESQ_CONTRACT` | The contract version (default 4) |
