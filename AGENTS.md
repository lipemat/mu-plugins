# AGENTS.md

Shared WordPress must-use plugins and a drop-in object cache, published as `lipemat/mu-plugins`.

Migrating a project which still carries these files loose in `wp-content/mu-plugins`: follow
[docs/migrating.md](docs/migrating.md).

## Load order

| Tier             | Entry                    | Loaded by                                                                 |
|------------------|--------------------------|---------------------------------------------------------------------------|
| Object cache     | `object-cache/base.php`  | `wp-content/object-cache.php`, from `wp_start_object_cache()`             |
| Autoloader       | `vendor/autoload.php`    | `wp-content/mu-plugins/lipe-mu-plugins.php`, the core plugin's autoloader |
| Must-use plugins | `load.php`               | `wp-content/mu-plugins/lipe-mu-plugins.php`, right after the autoloader   |
| Classes          | `src/`, PSR-4 `Lipe\Mu\` | `require_once` from `object-cache/base.php`                               |

The object cache runs before the autoloader exists, so `src/` is PSR-4 for static analysis and IDEs only. Every
runtime load is an explicit `require_once`, so adding a class to `src/` means adding its `require_once` too.

The stub loads the autoloader first so the core plugin's classes exist wherever WordPress loads the theme without
plugins, such as `wp-activate.php` during `wp_installing()`. `load.php` stays out of Composer's `files` autoload: that
would run it outside WordPress, from this package's own phpunit and phpstan bootstraps.

## Layout

- `plugins/` — one procedural module per file, loaded by `load.php` in a closure so module variables stay out of the
  global scope. Add a module by creating the file and adding it to the map in `get_modules_to_load()`, keyed by file
  name:
    - `declares` — the global function names it declares.
    - `installing` — optional, default `false`. `true` loads the module during `wp_installing()`, for API modules a
      theme calls (`escape`, `memoize`, `template-crumbs`) and for hooks which must also apply during an install (`disable-core-features`). `LIPE_MU_DISABLED_MODULES` still applies.
- `object-cache/base.php` — declares the `wp_cache_*` functions and the global `WP_Object_Cache`, which can be constructed
  without arguments because `wp-unit` builds a new one for every test. `OBJECT_CACHE_HANDLER` picks its store. The names
  `memcached.php`, `opcache.php`, and `in-memory.php` are not files. `in-memory.php` is for test suites and only used when
  `OBJECT_CACHE_HANDLER` names it. The suite skips tests by `get_cache_type()`, so changing what it returns skips them
  without failing.
- `stubs/` — the two files a consuming project copies and owns.
- `dev/stubs/stubs.php` — symbols phpstan cannot discover on its own, reached through `scanFiles` and never loaded at
  runtime. `load.php` is analysed, but phpstan only picks up a `define()` whose value is a constant expression, so a
  computed constant used from another file is declared here.
- `src/Cache/` — the `ObjectCache` interface, `Object_Cache_Base` holding the keys, groups, runtime cache, and operations of
  every handler, `Groups` holding one
  prefix's `group_last_flushed` values, preloaded in one round trip, the `Store` interface with its `Memcached_Store`, `In_Memory_Store`, and `Opcache_Store`, `Memcached_Requirements` holding the
  server's limits, expirations, and counting, `MemcachedStandIn` applying those rules to every call of a store without a
  server, and `Stats` recording operation stats while `WP_DEBUG` is on. The cache keeps
  `cache_hits`, `cache_misses`, and `stats` as public properties because Query Monitor reads them with
  `get_object_vars()`.
- `css/` — Sass sources beside their committed `.css` and `.css.map` output. No build step runs on install, so a
  changed `.scss` means running `yarn dist-sass` and committing the result. The sources and the Node tooling are
  `export-ignore`d, so only the compiled files reach `vendor/`. `css/login.css` is enqueued by the `login-page`
  module as `content_url( LIPE_MU_PATH . '/css/login.css' )`. `LIPE_MU_PATH` holds a path, not a URL, because
  `content_url` is filtered by plugins which load after `load.php`.

## Rules

Cache logic (cloning, stats, runtime cache, return values) belongs in `Object_Cache_Base`, never in
a store. A non-persistent group returns what a persistent group would, from the runtime cache alone: no call on one may
contact the store. A store receives built keys and only moves values; `Memcached_Store` is the only class which calls
`\Memcached`, and `Memcached_Requirements` never may, because OPcache runs where the extension is missing. `In_Memory_Store`
and `Opcache_Store` only find, save, remove, and lock items: anything deciding a result belongs in `MemcachedStandIn` or
`Memcached_Requirements`. Stores implement an interface because the PHPStan rules only allow `Object_Cache_Base` to be extended.

Every global function a module declares is listed against that module in `load.php`, which checks the names with
`\function_exists()` before requiring the file and skips the whole module when one is taken. The check lives there
rather than inside the module because PHP hoists top level function declarations: a module compiled far enough to run
a check has already declared its own functions. Adding a function to a module means adding its name to that list —
this package installs onto sites it does not control.

Per-project values reach the package through the `LIPE_MU_*` constants defined in the mu-plugin stub, read with
`\defined()`. Keep new configuration on that path so the package stays project-agnostic.

`load.php` keeps its own helpers in the `Lipe\MU` namespace. Its one global is `LIPE_MU_PATH`, which describes the
package rather than the project and doubles as the second-load guard, so a stub leaves it to `load.php`.

`Opcache_Store` writes PHP into `WP_CACHE_DIR` and `include`s it back. Anything reaching that file is executed, so it may
only hold literals, `(object)` casts, and calls to `rebuild()`: `var_export()` any other class and the next read calls a
method of it. `REBUILT_CLASSES` lists the classes `rebuild()` restores, which must keep all of their state in properties.
A value holding another class, one object twice, or a shared reference is written as a serialized string.

`Opcache_Store` keeps each blog's copy of a group in a `*.group` directory, and every `last_flushed` file beside those
directories, where a group flush cannot delete it and one read finds them all. A group flush lists the files before it
changes the keys, because another request may store values under the new keys right away. It is the one store which looks
into keys: it asks the cache for a group's `last_flushed` key to name the directory, and recognizes such a key by
`Groups::FLUSH_KEY`.

Only `Opcache_Store` knows about locks, never `MemcachedStandIn`. It imports each write of the trait under a private name
and wraps it in `with_lock()`, so a write added to the trait must be wrapped there too. Reads in the trait change nothing:
an expired item is a miss, which `Opcache_Store` deletes afterward under a lock. A write made while a value is
serialized never waits for a second lock, so it may fail.

A lock file is only deleted while every lock is taken, and only by the request holding it. `acquire()` then sees that the
file it waited for has no links left, and starts over on the new one. A group's directory is only deleted under every lock
too, because a write creates the directory before it moves a file into it.

File names hold too few characters of a hash to be unique, so `find()` compares the full hash stored in the file.

---

## Verification

- `phpcs` and `phpstan` from the package root.
- `phpunit` from `dev/wp-unit/`, once per handler with `OBJECT_CACHE_HANDLER` set to `memcached.php`, `opcache.php`, and
  `in-memory.php`. The runs share a database, so never run two at once. The pre-commit hook does all three.
- `Store_Parity_Test` compares each store with a real Memcached server during the `memcached.php` run. Add a case when a
  store call or rule changes. The server is shared with local sites: never flush it, and send only keys a handler can
  produce, because malformed keys corrupt the connection. Try anything else on a private instance on another port.
- `yarn lint` and `yarn dist-sass` from the package root when anything under `css/` changed, with the recompiled
  output committed.
