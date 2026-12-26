# Changelog

## 0.1.0 (2026-12-26)

First release, for PHP 8.2 or later apps without Laravel.

- Uncaught exceptions and fatal errors, cleaned of personal data on your server before anything is sent. No error is sent until your privacy rules have been fetched.
- One-line hooks for Symfony, Slim 4 and CodeIgniter 4, so that the errors those frameworks catch are reported too.
- `vendor/bin/runresq-sensor send` (one cron line) sends what waits, with one reading of the server's load, memory and disk, page timings by route pattern, and once a day the PHP version, the framework and the installed packages.
- `vendor/bin/runresq-sensor verify` checks the setup, one line for each check.
