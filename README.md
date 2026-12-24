# Crab Build

Builds a [Crab](https://github.com/crabphp/framework) application into one executable file, with PHP inside. Copy the file to a server and run it: the server needs no PHP, no Composer and no `vendor/`.

The PHP inside is a prebuilt one from [static-php-cli](https://static-php.dev) 3, so nothing is compiled. A file is about 14 MB of PHP and the size of your application and its packages: 17 MB for a new one.

## Installation

Requires PHP 8.4 or later with `phar`, `openssl` and `zlib`, Composer, and Crab framework 0.7.x. It is only for the machine that builds:

```sh
composer require --dev crabphp/build
```

There is no plugin to list in `app.php`.

## Building

In the application's folder:

```sh
vendor/bin/crab-build
```

It writes `dist/` and the name in `composer.json`, such as `dist/shop`. Your folder is not changed: the application is copied elsewhere, the versions in `composer.lock` are installed there without the development ones, and the result is started once to see that the application loads.

| Option | Default | |
| --- | --- | --- |
| `--target` | this machine's | What it is to run on: `linux-x86_64`, `linux-aarch64` or `macos-aarch64` |
| `--output` | `dist/` and the application's name | The file to write |
| `--php` | the version that runs the build | The PHP inside: `8.4` or `8.5` |
| `--runtime` | none | A `micro.sfx` you built, in place of a prebuilt one |

From a Mac, build for a Linux server with `--target=linux-x86_64`. Such a file cannot be started on the Mac, so try it on the server with `./shop list`.

## Deploying

```text
/srv/shop/
├── shop        the executable
├── .env        this server's settings
└── storage/    made when first needed: SQLite, logs, cache
```

`./shop` is what `php cua` is in development:

```sh
./shop key:generate      # once; with framework 0.7.13 or older, put what key:generate --show prints in .env
./shop migrate
./shop start --daemon
```

`.env` and `storage/` are found beside the file, wherever you run it from. `CRAB_STORAGE` moves the storage.

To update, put the new file in the place of the old one by moving it, since a file that is running cannot be written over, and reload. Requests being answered are finished:

```sh
scp dist/shop server:/srv/shop/shop.new
ssh server 'cd /srv/shop && mv shop.new shop && ./shop migrate && ./shop reload'
```

## What is packed

Everything in the application's folder, except:

- `vendor/`, `storage/`, `tests/`, `node_modules/`, `dist/`, `phpunit.xml` and `mago.toml`, at the top of the folder;
- whatever starts with a dot at the top of the folder, such as `.env` and `.git`;
- `auth.json`, whose tokens Composer uses to install the packages and no one who has the executable should read;
- what `composer.json` leaves out:

```json
{
    "extra": {
        "crab-build": {
            "exclude": ["docs", "database/samples"],
            "ini": { "memory_limit": "256M" }
        }
    }
}
```

Of each installed package, its guide, lock file and caches are left out.

`ini` is the settings PHP starts with, since there is no `php.ini`. An `.env` deeper in the folder stops the build: whoever has the file can read what is in it. That is true of your code too; an executable hides nothing.

## Making it smaller

The prebuilt PHP has 37 extensions, images and PostgreSQL among them. An API that needs only what Crab uses can have a PHP of its own, which is 7 MB in place of 14: a new application is then about 10 MB. Compile it once with [static-php-cli](https://github.com/crazywhalecc/static-php-cli/releases), which takes about seven minutes, in Alpine, so that it runs on any Linux. With the `spc` of its release in the folder:

```sh
docker run --rm -v "$PWD:/w" -w /w alpine:3.22 sh -c '
  apk add --no-cache curl bash
  ./spc doctor --auto-fix=always --no-interaction
  ./spc build "ctype,fileinfo,filter,mbstring,mysqlnd,openssl,pcntl,pdo,pdo_mysql,pdo_sqlite,phar,posix,sockets,tokenizer,zlib" \
    --build-micro --with-upx-pack --dl-with-php=8.4 --dl-prefer-binary --no-interaction'

vendor/bin/crab-build --runtime=buildroot/bin/micro.sfx
```

Add what else the application asks for, such as `simplexml` for `crabphp/s3`; the build names an extension that is missing. Leave out `opcache`: PHP crashes with it turned on in such a file.

## Limits

- **Static files:** `public/` is not served from inside the file. Serve it from a proxy or a CDN. The build tells you when there is one.
- **Speed:** there is no OPcache. A route that only makes JSON answered about 7% fewer requests a second than under an installed PHP; on the sample shop's product list, an installed PHP 8.4 answered about 9,700 requests a second and the executable about 6,700. A request that waits on a database or another API loses less.
- **Paths:** nothing can be written inside the file. Name what is written with `storage_path()`; the build points out code that does not.
- **Extensions:** the prebuilt PHP has the "common" set, which includes `pdo_mysql`, `pdo_sqlite`, `redis`, `curl`, `gd`, `zip` and `bcmath`, but not `intl`. The build stops when your application or a package asks for one that is missing. Build a `micro.sfx` that has it and give it with `--runtime`.
- **Platforms:** Linux and macOS. An Intel Mac needs a `micro.sfx` of your own.

## Downloads

The prebuilt PHP comes from `dl.static-php.dev` and is checked against the SHA-256 in its index at each build. It is kept in `~/.cache/crab-build`, from which later builds work offline.

## License

MIT
