# Changelog

## 2.2.0 (2026-12-02)

### ✨ Features
- `ResourcePackRegister::bind()` and `bindFromResource()` register a pack for as long as the plugin is enabled: it is
  unregistered when the plugin is disabled, so `onDisable()` no longer has to. `required: true` also makes players
  accept the server's packs.
- `ExperimentFlags::enable($plugin, ...$names)` adds experiment toggles (such as `experimental_creator_cameras`) to
  `StartGamePacket` and `ResourcePackStackPacket`, keeping the flags other plugins added.
- `BehaviorPackRegister::register($plugin, $pack, $hasScripts)` sends behavior packs: they are listed with the resource
  packs as add-on packs and the library answers their download requests.
- `CdnUrlRegister::set($plugin, $packId, $version, $url)` fills in the CDN url of a listed pack, for packs registered by
  any plugin.

### ℹ️ Notes
- Everything bound to a plugin is set up in `onEnable()` or later, and removed when the plugin is disabled. Each plugin
  gets its own packet listeners, which only add to the packets, so plugins bundling different copies of the library
  work together.

## 2.1.0 (2026-12-01)

### ✨ Features
- A pack built into `resource_packs/` (`$isTemp = false`) is no longer rebuilt on every server start. The source files
  (paths, modification times and contents) are hashed, and the existing zip is kept when its hash matches. The hash is
  stored in the zip comment, so no extra file is written. A reused zip that turns out to be damaged is rebuilt.
- `ResourcePackRegister::archiveDirectoryIfChanged(string $sourceDir, string $outputPath) : bool` does the same for
  any path and returns whether the archive was (re)built.
- `ResourcePackRegister::loadZippedPack(string $sourceDir, string $outputPath) : ZippedResourcePack` builds (or reuses)
  the zip at a path of your choice and loads it without registering it, for libraries that manage the file name
  themselves (such as [inner-addons](https://github.com/presentkim-pm/inner-addons)).

### ⚡ Performance
- Files other than `.json` are added with `ZipArchive::addFile()`, so their contents are read while the archive is
  written instead of all being held in memory at once.

### ℹ️ Notes
- Archives now carry the fingerprint as their zip comment, so a pack built by 2.1.0 has a different hash than the one
  built by 2.0.0 from the same folder: clients download it once more after the update.

## 2.0.0 (2026-11-27)

The Poggit virion version for the original [pmmp/PocketMine-MP](https://github.com/pmmp/PocketMine-MP) 5.x is kept on the
[`legacy/pmmp-5.44`](https://github.com/presentkim-pm/resourcepack-register/tree/legacy/pmmp-5.44) branch.

### ⚠️ Breaking changes
- Targets [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP) and **PHP 8.4+**.
- Distributed with Composer: the Poggit virion files (`.poggit.yml`, `virion.yml`) are removed. The libraries the code
  uses are now declared (`adhocore/json-comment`, `netresearch/jsonmapper`, `ramsey/uuid`, `ext-zip`);
  `symfony/filesystem` is no longer used.
- Registering uses the server's public `ResourcePackManager::setResourceStack()` instead of writing its private
  properties. As a result a pack whose UUID is already registered, or with an invalid UUID, now throws
  `InvalidArgumentException` (it used to be added to the stack twice, and the client was sent duplicates).
- `registerFromResource()` and `registerFromDirectory()` return the registered pack instead of `void`.
- Hidden files and folders at any depth (`.DS_Store`, `.git/`, ...) are left out of the pack. Only top-level ones were.
- `$outputName` of `registerFromDirectory()` is sanitized: characters other than letters, digits, `.`, `_` and `-`
  become `_`.

### ✨ Features
- `ResourcePackRegister::unregisterPack(string $packId) : bool` removes a registered pack (and its encryption key),
  for example when the plugin is disabled and enabled again.
- `registerPack()`, `registerFromResource()` and `registerFromDirectory()` accept an optional `ResourcePackManager`
  (default: the server's), which also makes them testable.
- `ResourcePackRegister::archiveDirectory()` is public.

### 🐛 Fixes
- `TempResourcePack::getPackSize()` returned the real size plus 1, so the client was told about a pack one byte
  larger than the data it could download. It is the real size now.
- `TempResourcePack::getPackChunk()` returned an empty string for an out-of-range request instead of throwing
  `InvalidArgumentException`, as `ResourcePack` and `ZippedResourcePack` do.
- `TempResourcePack` did not check the manifest UUID (`ZippedResourcePack` does) and left its `ZipArchive` open when
  the manifest was missing. It also dropped the exception code of a manifest parse error.
- The temporary zip file leaked whenever building or loading the pack failed; it is now always deleted. A failed
  build into `resource_packs/` no longer leaves a half-written zip there either.
- `ZipArchive::open()` / `addFromString()` / `close()` results were never checked, so failures (unwritable
  directory, full disk) produced a broken pack or a PHP warning, which the server turns into an exception. They now
  throw `ResourcePackException`. A missing source directory throws it too (it was an `UnexpectedValueException`).
- `ZipArchive::CM_DEFLATE64` was requested, which libzip cannot write (the call silently failed). Entries use plain
  deflate.
- The archive was not reproducible (directory order and "now" as modification time), so its hash changed on every
  server start and clients had to download the pack again. Entries are now sorted and keep the file's own
  modification time.
- Minified JSON files no longer have unicode and `/` escaped (`é`, `\/`) and keep `1.0` as `1.0`.
- The pack was copied from the temporary file into `resource_packs/` with an unchecked `copy()`; it is now written
  there directly.

### 🧪 Tests
- PHPUnit tests (archive content, JSON minification, reproducibility, chunk serving, failure cleanup, duplicate and
  unregistering handling, manifest validation) and GitHub Actions CI on PHP 8.4 / 8.5.
