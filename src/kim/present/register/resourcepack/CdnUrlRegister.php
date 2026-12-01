<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\register\resourcepack;

use kim\present\register\resourcepack\internal\PluginPacks;
use pocketmine\plugin\Plugin;

/**
 * Lets clients download packs from a CDN instead of from the server.
 *
 * The url is filled in for the matching entry (same UUID and version) of every listed pack, including packs registered
 * by other plugins, unless the entry already has one. The urls are removed when the plugin that set them is disabled.
 */
final class CdnUrlRegister{

    private function __construct(){}

    /**
     * Sets the CDN url of the pack, replacing the previous one.
     *
     * @throws \LogicException if the plugin is not enabled (call it in onEnable() or later)
     */
    public static function set(Plugin $plugin, string $packId, string $packVersion, string $url) : void{
        PluginPacks::of($plugin)->setCdnUrl($packId, $packVersion, $url);
    }

    /** @return bool whether a url was removed */
    public static function remove(Plugin $plugin, string $packId, string $packVersion) : bool{
        return PluginPacks::find($plugin)?->removeCdnUrl($packId, $packVersion) ?? false;
    }

    public static function get(Plugin $plugin, string $packId, string $packVersion) : ?string{
        return PluginPacks::find($plugin)?->getCdnUrl($packId, $packVersion);
    }

    /** Removes every CDN url the plugin set. */
    public static function clear(Plugin $plugin) : void{
        PluginPacks::find($plugin)?->clearCdnUrls();
    }
}
