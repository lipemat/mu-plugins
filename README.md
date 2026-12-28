# MU Plugins

<p>
  <a href="https://github.com/lipemat/mu-plugins/releases/latest">
    <img alt="Version" src="https://img.shields.io/packagist/v/lipemat/mu-plugins.svg?label=version" />
  </a>
  <img alt="WordPress" src="https://img.shields.io/badge/wordpress->=6.4.0-green.svg">
  <img alt="PHP" src="https://img.shields.io/packagist/php-v/lipemat/mu-plugins.svg?color=brown" />
  <img alt="License" src="https://img.shields.io/packagist/l/lipemat/mu-plugins.svg">
</p>

Shared WordPress must-use plugins and a drop-in object cache, kept in one place instead of copied between projects.

## Installation

```bash
composer require lipemat/mu-plugins
```

Then copy the two stubs into the project. They stay with the project because WordPress requires both locations. The
object cache stub runs before the Composer autoloader exists; the mu-plugin stub requires the core plugin's autoloader,
then `load.php`.

| Stub                         | Copy to                                     |
|------------------------------|---------------------------------------------|
| `stubs/mu-plugin-loader.php` | `wp-content/mu-plugins/lipe-mu-plugins.php` |
| `stubs/object-cache.php`     | `wp-content/object-cache.php`               |

[docs/migrating.md](docs/migrating.md) walks through converting a project which already has these files loose in
`mu-plugins`.

## Configuration

The mu-plugin stub defines its constants before requiring `load.php`.

| Constant                   | Purpose                                                    |
|----------------------------|------------------------------------------------------------|
| `LIPE_MU_FORCE_ACTIVE`     | Plugins which are always active and cannot be deactivated. |
| `LIPE_MU_FORCE_DEBUG`      | Additional plugins forced active while `WP_DEBUG` is on.   |
| `LIPE_MU_FORCE_DEACTIVATE` | Plugins which cannot be activated.                         |
| `LIPE_MU_DISABLED_MODULES` | Module file names to skip, without the `.php` extension.   |

Runtime overrides remain available through the `lipe/mu/force-plugin-activation/get-force-active` and
`lipe/mu/force-plugin-activation/get-force-deactivate` filters.

## Modules

| Module                    | Provides                                                                                      |
|---------------------------|-----------------------------------------------------------------------------------------------|
| `cache-groups`            | Persistent caching for the `counts` group and for theme lookups.                              |
| `disable-core-features`   | Turns off WordPress core features which add overhead, such as the random content redirect.    |
| `display-actions`         | Prints every firing hook name. Requires `DEBUG_DISPLAY_ACTIONS` and a `local` environment.    |
| `escape`                  | The `es()` and `sn()` output helpers.                                                         |
| `force-plugin-activation` | Keeps required plugins active and blocked plugins inactive.                                   |
| `login-page`              | Brands the login screen: the stylesheet, the OnPoint header link, and the inlined logo.       |
| `memoize`                 | The `memoize()` and `once()` template tags.                                                   |
| `template-crumbs`         | HTML comments naming the template which produced the markup, plus `lipe_template_part()`.     |
| `use-the-force`           | Runs actions, filters, container calls, and closures declared in `$GLOBALS['use_the_force']`. |

Each module claims global function names. When a name is already taken the package leaves the existing declaration
alone and reports it through `_doing_it_wrong()` under `WP_DEBUG`. Add the module to `LIPE_MU_DISABLED_MODULES` to
silence the notice.

### `es()` does not escape

`es()` casts a value to a string. It exists to keep generated CSS module class names cheap, and it is **not** an
escaping function. Use `esc_attr()`, `esc_url()`, or `esc_html()` for anything else, and add `es` to the project's
`phpcs.xml` and PHPStan configuration so the sniffs know what it is.

### `$GLOBALS['use_the_force']` executes callables

The array holds callables which are invoked as given. Populate it from `wp-config.php` or `local-config.php` only,
never from a request, the database, or any other untrusted source.

## Object cache

`object-cache/base.php` declares the `wp_cache_*` functions and `WP_Object_Cache`, and picks a handler:

1. The one `OBJECT_CACHE_HANDLER` names, when defined: `memcached.php`, `opcache.php`, or `in-memory.php`.
2. `memcached.php`, when the `Memcached` class exists.
3. `opcache.php` otherwise.

These are names, not files. A path in front of the name is ignored, and any other name uses Memcached.

The cache logic lives in `src/Cache/` and is shared by every handler, which only picks the `Store` values are kept in.
Only `Memcached_Store` talks to a server. The other stores follow the same limits, expirations, and counting rules, so
each handler returns the same results.

### OPcache handler

The `opcache.php` handler keeps each value in a PHP file under `WP_CACHE_DIR`, which OPcache serves from memory.

- Values over 1MB and keys over 250 bytes are refused, as on Memcached.
- Any class which can be serialized is persisted. Arrays, `stdClass`, `WP_Post`, `WP_Site`, and `WP_User` are stored as
  native PHP, which reads much faster. A value holding any other class is stored serialized.
- Each group has its own directory, one per blog unless the group is global. `wp_cache_flush_group()` deletes the files in
  it, so flushing a very large group takes longer than on Memcached. An empty directory is deleted too.
- `wp_cache_flush()` leaves nothing but the `.htaccess` and `index.php` described under [Security notes](#security-notes).
- File names end with a short hash. Two keys sharing one evict each other, and never get each other's value.
- Expired files stay on disk until they are read, or until their group or the whole cache is flushed.
- Every write locks its key through one of 16 `.lock` files in `WP_CACHE_DIR`, so `wp_cache_add()` and `wp_cache_incr()`
  are atomic between requests as they are on Memcached. Reads never wait for a lock.
- Keep `opcache.validate_timestamps` on. `opcache.revalidate_freq` is how many seconds a change may take to show, so use
  `0` for no delay.
- Keep `opcache.file_update_protection` at its default of `2`. At `0`, two writes of a key within one second may leave the
  first one's value in OPcache.
- On Windows, a read may miss while another request replaces its value, and PHP may log an `include` warning.

### In-memory handler for tests

The `in-memory.php` handler keeps values in the PHP process, so a test suite runs without a Memcached server and leaves
the caches of local sites alone. It is only used when selected in the test configuration:

```php
define( 'OBJECT_CACHE_HANDLER', 'in-memory.php' );
```

It returns what a real server would, including its value and key limits, expirations, and counting rules, so tests do not
pass on code which fails against Memcached. Values are gone when the process ends, and are shared by every
`WP_Object_Cache` instance until `wp_cache_flush()`. `\Lipe\Mu\Cache\In_Memory_Store::reset()` empties the store without
touching a handler's runtime cache.

It differs from a server in three ways:

- There is one bucket. Servers per cache group and `WP_OBJECT_CACHE_COMPRESS` are ignored.
- Nothing is evicted to free memory.
- A negative `wp_cache_incr()` or `wp_cache_decr()` offset only warns while `WP_DEBUG` is on.

### Security notes

**`WP_CACHE_KEY_SALT` defaults to `DB_NAME`.** Every key is salted with it so sites sharing a Memcached instance cannot
read or overwrite each other's entries. A database name is guessable, so define `WP_CACHE_KEY_SALT` as a secret random
string in `wp-config.php` on any shared cache server.

**The opcache handler writes and executes PHP.** Entries are stored as `*.cache.php` files in directories under
`WP_CACHE_DIR` and read back with `include`, so write access to that directory is code execution. The handler creates the
directory with an `.htaccess` deny rule, which covers the directories in it, and an `index.php`. The `.php` extension
keeps a direct request from returning the cached value as text. Only Apache honors the `.htaccess` — on any other server, point `WP_CACHE_DIR` at a path outside the
document root.

Files hold literal values, and the properties of `stdClass`, `WP_Post`, `WP_Site`, and `WP_User` objects, which are
rebuilt without running a constructor. A value containing any other class is written as a serialized string, which reading
the value unserializes, as Memcached does.

## Running the tests

Every handler shares one suite. Run `phpunit` from `dev/wp-unit/` once per handler, one after another because the runs
share a database:

```bash
OBJECT_CACHE_HANDLER=memcached.php phpunit
OBJECT_CACHE_HANDLER=opcache.php phpunit
OBJECT_CACHE_HANDLER=in-memory.php phpunit
```

The Memcached run includes `Store_Parity_Test`, which makes the same calls on a real server and on the in-memory and
OPcache stores, and fails when no server is reachable. The pre-commit hook does all three runs.

## Requirements

- PHP 8.5+
- WordPress 6.4+
- `lipemat/wordpress-libs`
