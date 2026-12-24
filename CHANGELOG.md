# Changelog

Crab Build follows [semantic versioning](https://semver.org). Before 1.0, a minor version may break what an application writes; the entry says what to change.

## 0.1.1 — 2026-12-25

- **Security: `auth.json` is no longer packed.** An `auth.json` in the application's folder, where Composer reads the tokens for private repositories, was put in the executable, where anyone who has the file can read it. Composer still uses it to install the packages. If you gave out an executable built from a folder with an `auth.json`, replace the tokens in it.

## 0.1.0 — 2026-12-24

- **`crab-build`:** builds an application into one executable with PHP inside, from the prebuilt PHP of static-php-cli 3, for Linux on x86-64 and ARM and for macOS on Apple silicon.
