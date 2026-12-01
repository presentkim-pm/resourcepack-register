<!-- PROJECT BADGES -->
<div align="center">

[![Packagist][packagist-badge]][packagist-url]
[![CI][ci-badge]][ci-url]
[![Stars][stars-badge]][stars-url]
[![License][license-badge]][license-url]

</div>


<!-- PROJECT LOGO -->
<br />
<div align="center">
  <img src="https://raw.githubusercontent.com/presentkim-pm/resourcepack-register/main/assets/icon.png" alt="Logo" width="80" height="80"/>
  <h3>resourcepack-register</h3>
  <p align="center">
    Register a resource pack from your plugin's resources, no zipping and no files for the server owner to copy.

[Packagist][packagist-url] · [Changelog](CHANGELOG.md) · [Report a bug][issues-url] · [Request a feature][issues-url]

  </p>
</div>

```php
protected function onEnable() : void{
    ResourcePackRegister::registerFromResource($this, "pack"); // resources/pack/manifest.json ...
}
```

-----

## 🌟 Why resourcepack-register?

- **Plain folders** : keep the pack as a folder in `resources/`, it is zipped when the plugin enables
- **Nothing left behind** : by default the zip is loaded into memory and the temporary file is deleted at once
- **Stable hash** : the archive is reproducible, so clients do not re-download an unchanged pack after every restart
- **No rebuild on restart** : a zip kept in `resource_packs/` is reused while the pack folder is unchanged
- **Minified** : `.json` files (comments and trailing commas allowed) are minified, hidden files are skipped
- **Tested** : on PHP 8.4 / 8.5 against the real `ResourcePackManager`

-----

## 📦 Installation

```sh
composer require presentkim/resourcepack-register
```

| Requirement | Version                                                           |
|-------------|-------------------------------------------------------------------|
| Server      | [axolotl-pm/PocketMine-MP][axolotl-url] (fork of PocketMine-MP 5) |
| PHP         | **8.4** or newer (with `ext-zip`)                                 |

> The Poggit virion for the original PocketMine-MP 5.44 and older is kept on the
> [`legacy/pmmp-5.44`][legacy-url] branch (no longer maintained).

-----

## 🚀 Quick start

Put the pack in your plugin's `resources/` folder, with the `manifest.json` at the root of the pack folder:

```
resources/
└─ pack/
   ├─ manifest.json
   └─ textures/...
```

```php
use kim\present\register\resourcepack\ResourcePackRegister;

final class Main extends PluginBase{

    protected function onEnable() : void{
        ResourcePackRegister::registerFromResource($this, "pack");
    }
}
```

Register in `onEnable()` / `onLoad()`, before players join: the pack is sent to players that join afterwards.

-----

## 📚 Examples

<details>
<summary><b>Keep the zip in resource_packs/ instead of the temp folder</b></summary>

```php
ResourcePackRegister::registerFromResource($this, "pack", false);
// writes resource_packs/_resourcepack-register.<PluginName>.pack.zip
```

Use this when the zip should survive in `resource_packs/`, for example to inspect it, or for a large pack: the
source files are hashed on every start, and the zip is only rebuilt when a file was added, removed or changed
(the hash is kept in the zip comment). By default the archive is built in the system temporary folder and loaded
into memory, so it is built again on every start.

</details>

<details>
<summary><b>Any directory, any ResourcePack</b></summary>

```php
$pack = ResourcePackRegister::registerFromDirectory("/path/to/pack");

ResourcePackRegister::registerPack(new ZippedResourcePack("/path/to/pack.zip"));
```

</details>

<details>
<summary><b>Unregister when the plugin is disabled</b></summary>

```php
private ?ResourcePack $pack = null;

protected function onEnable() : void{
    $this->pack = ResourcePackRegister::registerFromResource($this, "pack");
}

protected function onDisable() : void{
    if($this->pack !== null){
        ResourcePackRegister::unregisterPack($this->pack->getPackId());
    }
}
```

Registering a pack whose UUID is already registered throws `InvalidArgumentException`.

</details>

-----

## 📖 API reference

| Method                                                                                                   | Description                                                       |
|----------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------|
| `registerPack(ResourcePack $pack, ?ResourcePackManager $manager = null) : void`                          | Append a pack to the resource stack                               |
| `unregisterPack(string $packId, ?ResourcePackManager $manager = null) : bool`                            | Remove a pack (and its encryption key), `false` if not registered |
| `registerFromResource(PluginBase $plugin, string $path, bool $isTemp = true, ?ResourcePackManager $manager = null) : ResourcePack` | Build and register the pack in the plugin's resource folder |
| `registerFromDirectory(string $dir, bool $isTemp = true, string $outputName = "", ?ResourcePackManager $manager = null) : ResourcePack` | Build and register the pack in any directory |
| `archiveDirectory(string $sourceDir, string $outputPath) : void`                                         | Zip a pack directory (sorted, minified json, no hidden files)     |
| `archiveDirectoryIfChanged(string $sourceDir, string $outputPath) : bool`                                | Same, but keep `$outputPath` when it was built from the same files; `true` if it was (re)built |
| `loadZippedPack(string $sourceDir, string $outputPath) : ZippedResourcePack`                             | Build (or reuse) the zip at a path of your choice and load it, without registering |
| `TempResourcePack`                                                                                       | A `ResourcePack` read from a zip into memory                      |

Failures while building a pack throw `ResourcePackException`.

-----

## 🧪 Development

```sh
composer install --ignore-platform-req='ext-*'
composer test
```

-----

## 📄 License

Distributed under the **MIT** License. See [LICENSE][license-url] for more information.


[packagist-badge]: https://img.shields.io/packagist/v/presentkim/resourcepack-register.svg?style=for-the-badge

[packagist-url]: https://packagist.org/packages/presentkim/resourcepack-register

[ci-badge]: https://img.shields.io/github/actions/workflow/status/presentkim-pm/resourcepack-register/ci.yml?branch=main&style=for-the-badge

[ci-url]: https://github.com/presentkim-pm/resourcepack-register/actions/workflows/ci.yml

[stars-badge]: https://img.shields.io/github/stars/presentkim-pm/resourcepack-register.svg?style=for-the-badge

[license-badge]: https://img.shields.io/github/license/presentkim-pm/resourcepack-register.svg?style=for-the-badge

[stars-url]: https://github.com/presentkim-pm/resourcepack-register/stargazers

[issues-url]: https://github.com/presentkim-pm/resourcepack-register/issues

[license-url]: https://github.com/presentkim-pm/resourcepack-register/blob/main/LICENSE

[legacy-url]: https://github.com/presentkim-pm/resourcepack-register/tree/legacy/pmmp-5.44

[axolotl-url]: https://github.com/axolotl-pm/PocketMine-MP
