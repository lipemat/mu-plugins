# Migrating an existing project

Every project built from `lipemat/starting-point` carries these files loose in `wp-content/mu-plugins`, so the same
steps apply to all of them. Work in order; each step names what "done" looks like.

Paths assume the core plugin at `wp-content/plugins/core`. Adjust every path if it lives elsewhere.

## 1. Record the current configuration

Two values are project-specific and are lost once the files are deleted. Copy them somewhere you can paste from:

- `wp-content/mu-plugins/force-plugin-activation.php` — the `FORCE_ACTIVE`, `FORCE_DEBUG`, and `FORCE_DEACTIVATE`
  constants.
- Any `OBJECT_CACHE_HANDLER` definition. Search the whole project: `local-config.php`, `wp-config-local.php`,
  `wp-tests-config-local.php`, and `.idea/runConfigurations/*.xml` all commonly hold one.

Done when all three plugin lists are written down, empty ones included, and every `OBJECT_CACHE_HANDLER` site is
listed.

## 2. Install the package

Run from `wp-content/plugins/core`:

```bash
composer require lipemat/mu-plugins
```

Done when `wp-content/plugins/core/vendor/lipemat/mu-plugins/load.php` exists.

## 3. Delete the extracted files

Remove from `wp-content/mu-plugins`:

`cache-groups.php`, `display-actions.php`, `escape.php`, `force-plugin-activation.php`, `memoize.php`,
`mu-loader.php`, `template-crumbs.php`, `use-the-force.php`, and the `wp-cache/` directory.

`mu-loader.php` goes too: its only remaining body was a `wp_installing()` bail which guarded nothing. Only
`force-plugin-activation.php` skipped installs itself; `load.php` now skips every module whose `installing` flag is
off, while the API modules keep loading.

Leave everything else. Project-local development tooling such as `jest-authentication.php`, `local-dev-host.php`, and
host-specific plugins stay where they are.

Done when those nine entries are gone and nothing else in the directory changed.

## 4. Add the project stub

Copy `vendor/lipemat/mu-plugins/stubs/mu-plugin-loader.php` to `wp-content/mu-plugins/lipe-mu-plugins.php`, then paste
the step 1 values into `LIPE_MU_FORCE_ACTIVE`, `LIPE_MU_FORCE_DEBUG`, and `LIPE_MU_FORCE_DEACTIVATE`. The stub requires
the core plugin's Composer autoloader, then `load.php`.

Done when the three constants match what step 1 recorded and both `require` paths resolve to existing files.

## 5. Load the core autoloader once

The stub now loads the core plugin's autoloader first. In `wp-content/plugins/core/core.php`, change the autoloader
`require` to `require_once`.

Done when `core.php` reaches `vendor/autoload.php` only through `require_once`.

## 6. Replace the object cache drop-in

Copy `vendor/lipemat/mu-plugins/stubs/object-cache.php` over `wp-content/object-cache.php`.

Done when that file's `require` resolves to an existing `object-cache/base.php`.

## 7. Repoint `OBJECT_CACHE_HANDLER`

The handlers are now names instead of files, so replace every path recorded in step 1:

| Old                                             | New             |
|-------------------------------------------------|-----------------|
| `mu-plugins/wp-cache/object-cache-memcache.php` | `memcached.php` |
| `mu-plugins/wp-cache/object-cache-opcache.php`  | `opcache.php`   |

Any other name uses Memcached without a warning.

Done when every `OBJECT_CACHE_HANDLER` occurrence is one of the new names.

## 8. Rename the force-plugin-activation filters

The two filters gained a prefix. A project which hooks either one keeps hooking the old name silently, so search for
both:

| Old                                            | New                                                    |
|------------------------------------------------|--------------------------------------------------------|
| `force-plugin-activation/get-force-active`     | `lipe/mu/force-plugin-activation/get-force-active`     |
| `force-plugin-activation/get-force-deactivate` | `lipe/mu/force-plugin-activation/get-force-deactivate` |

Done when neither unprefixed name appears in the project.

## 9. Update the analysis configuration

`phpstan.neon.dist` needs both of these:

- Keep `wp-content/mu-plugins` in `paths`. The remaining mu-plugins and the new stub still need analysing.
- Add the package's modules to `scanDirectories`, or every call to `es()`, `sn()`, `memoize()`, `once()`,
  `lipe_template_contents()`, and `_lipe_template_crumbs_called_from()` reports as an unknown function:

```yaml
scanDirectories:
  - wp-content/plugins/core/vendor/lipemat/mu-plugins/plugins
```

Also repoint any IDE run configuration which names `mu-plugins/wp-cache`, such as
`.idea/runConfigurations/Unit_Tests__Opcache_.xml`.

Done when `phpcs` and `phpstan` both run clean from the project root.

## 10. Delete the migrated tests

The package owns these now. Remove from the project's `dev/wp-unit/tests`: the `cache/` directory,
`UseTheForceTest.php`, and `Memoize_Test.php`.

Done when `phpunit` passes from the project's `dev/wp-unit` with those files gone.

## 11. Point the project's own AGENTS.md at the package

A future agent looking for `use-the-force` or the object cache needs to know the code left the repository. Add a short
section naming the two stubs, the vendor path, and which mu-plugins stayed behind.

Done when the project's `AGENTS.md` names `vendor/lipemat/mu-plugins` as where that code now lives.

## 12. Verify against the running site

1. Load a page. It renders, and the class of the `wp_object_cache` global resolves to a file under
   `vendor/lipemat/mu-plugins/object-cache/`.
2. Open the plugins screen. Every plugin in `LIPE_MU_FORCE_ACTIVE` is active with no Deactivate link.
3. With `WP_DEBUG` on and a non-production environment, view source. Template crumb comments appear.
4. Request a file under `wp-content/cache` over HTTP. It returns empty, never the cached value.

Done when all four hold.

# Upgrading to 2.0.0

The Memcached handler returns values as stored, reports missing keys as missing, and treats a non-persistent group like
a persistent one which only lasts for the request. The OPcache handler returns the same results as the Memcached handler.
Search the project for code relying on a **Before** result.

## Custom handlers

`OBJECT_CACHE_HANDLER` only selects `memcached.php`, `opcache.php`, or `in-memory.php`, and no longer loads a file. A path
ending in one of these names still works. Any other file is ignored and Memcached is used, so a project with its own
handler must point `wp-content/object-cache.php` at it instead.

The files `object-cache/memcached.php` and `object-cache/opcache.php`, and the `GroupsBatchLastFlushed` interface, are
removed. Remove any code which requires or implements them.

## Every group

**Before** is the Memcached handler. [OPcache handler](#opcache-handler) lists what else changes there.

| Call                                       | Before                                        | 2.0.0                                       |
|--------------------------------------------|-----------------------------------------------|---------------------------------------------|
| `get()` of a stored `-1`                   | `false`                                       | `-1`                                        |
| `get_multiple()` of a stored `null`        | `false`, and the key reads as missing after   | `null`                                      |
| Keys differing only by whitespace          | Share one value                               | Each has its own value                      |
| Keys containing a control character        | Return altered values or fail                 | Work like any other key                     |
| `delete_multiple()` with a missing key     | `16` for that key                             | `false` for that key                        |
| `get()` after `decr()` on a missing key    | `false`, `$found` is `true`                   | `false`, `$found` is `false`                |
| `incr()` which fails, as on a non-number   | Returns `0` and caches `0` for the request    | Returns `false` and leaves the cached value |
| `decr()` which fails, as on a non-number   | Returns `false` and caches it for the request | Returns `false` and leaves the cached value |
| Changing an object after its first read    | Changes the cached copy for the request       | Leaves the cached copy                      |

The whitespace row applies to the OPcache handler too. On both handlers, values stored under a key containing
whitespace, a control character, or `%` miss once after upgrading.

## OPcache handler

| Call                                               | Before                                           | 2.0.0                                                    |
|----------------------------------------------------|--------------------------------------------------|----------------------------------------------------------|
| Storing a value over 1MB                           | Stored                                           | Returns `false`. `set()` also removes the previous value |
| Using a key over 250 bytes, with group and salt    | Warns and returns `false`                        | Returns `false`                                          |
| Storing a class outside of the filtered list       | Kept for the request only                        | Stored                                                   |
| Keys differing only by symbols or letter case      | Overwrite each other                             | Each has its own value                                   |
| `add()` on an expired key                          | Returns `false` until something reads the key    | Stores the value                                         |
| `replace()` on an expired key                      | Stores the value                                 | Returns `false`                                          |
| `incr()` and `decr()`                              | Reset the expiration to the default              | Keep the expiration                                      |
| `decr()` on a missing key                          | Stores `0`, returns `0`                          | Stores nothing, returns `false`                          |
| `incr()` on a missing key                          | Counts from `0`, expiring after the default time | Counts from `0`, and never expires                       |
| `incr()` and `decr()` with a negative offset       | Count the other way                              | Warn and return `false`                                  |
| `delete()` or `delete_multiple()` on a missing key | `true`                                           | `false`                                                  |
| `set_multiple()` with a refused value              | A result for each key                            | The result of the last key, for every key                |
| `get_multiple()` on a non-persistent group         | `false` for every key                            | The runtime values                                       |
| `incr()` on a non-number                           | Replaces it with a number                        | Returns `false` and leaves the value                     |
| An expiration below `0`                            | Stored for the default time                      | Expires at once                                          |
| `get()` of a stored `null`                         | `false`, `$found` is `false`                     | `null`, `$found` is `true`                               |
| Changing an object after storing it                | Changes the cached copy for the request          | Leaves the cached copy                                   |

- The `lipe/mu/object-cache/set-state-map` filter is removed. Delete any callback, because every serializable class is now
  stored.
- `WP_Object_Cache::is_opcache_enabled()` is removed. Remove any call to it.
- Files moved into a directory per group and hold a new format, so every stored value misses once after upgrading. Run
  `wp cache flush` to remove the old files.
- `wp_cache_flush_group()` deletes the group's files, which used to stay on disk.

## Non-persistent groups

Core registers `counts`, `plugins`, `theme_json`, and `themes`. A project adds its own through
`wp_cache_add_non_persistent_groups()`. No call on these groups contacts Memcached. The `cache-groups` module makes
`counts` and `themes` persistent, so this table only applies to them when that module is disabled.

**Before** is the Memcached handler. The OPcache handler already returned some of the 2.0.0 results.

| Call                           | Before                                            | 2.0.0                             |
|--------------------------------|---------------------------------------------------|-----------------------------------|
| `add()` on an existing key     | Overwrites it, returns `true`                     | Leaves it, returns `false`        |
| `delete()` on a missing key    | `true`                                            | `false`                           |
| `get()` of a stored `null`     | `false`, `$found` is `false`                      | `null`, `$found` is `true`        |
| `incr()`                       | Ignores the runtime value and writes to Memcached | Increments the runtime value      |
| `decr()`                       | `false`                                           | The decremented runtime value     |
| `replace()` on an existing key | `false`                                           | Replaces it, returns `true`       |
| `set_multiple()`               | Stores the values, returns `false` for each key   | Returns `true` for each key       |
| `delete_multiple()`            | `false` for every key                             | `true` for each key which existed |
| `get_multiple()` with `$force` | Loses the value                                   | Returns the runtime value         |

Code calling `add()` to overwrite a value in a non-persistent group must call `set()` instead.

Done when no `wp_cache_add()` call overwrites a value in a non-persistent group, no caller compares a result with a
**Before** value, neither `set-state-map` nor `is_opcache_enabled` appears in the project, and the project's `phpunit` passes.
