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
use pocketmine\resourcepacks\ResourcePack as IResourcePack;

/**
 * Sends behavior packs to the clients.
 *
 * The server only sends resource packs, so this lists the behavior packs together with them (flagged as add-on packs,
 * as Bedrock 1.21.100+ expects) and answers the download requests for them itself.
 * Behavior packs usually need experiments too, see {@link ExperimentFlags}.
 *
 * The packs are removed when the plugin that registered them is disabled.
 */
final class BehaviorPackRegister{

    private function __construct(){}

    /**
     * @param bool $hasScripts Whether the pack has a script module (clients that cannot run scripts are told so)
     *
     * @throws \InvalidArgumentException if the pack has an invalid UUID or the plugin registered a pack with the same UUID
     * @throws \LogicException if the plugin is not enabled (call it in onEnable() or later)
     */
    public static function register(Plugin $plugin, IResourcePack $pack, bool $hasScripts = false) : void{
        PluginPacks::of($plugin)->addBehaviorPack($pack, $hasScripts);
    }

    /**
     * Removes the behavior pack with the given UUID (case-insensitive) registered by the plugin.
     *
     * @return bool whether a pack was removed
     */
    public static function unregister(Plugin $plugin, string $packId) : bool{
        return PluginPacks::find($plugin)?->removeBehaviorPack($packId) ?? false;
    }

    /** Returns the behavior pack with the given UUID (case-insensitive) registered by the plugin. */
    public static function get(Plugin $plugin, string $packId) : ?IResourcePack{
        return PluginPacks::find($plugin)?->getBehaviorPack($packId);
    }

    /** @return list<IResourcePack> the behavior packs registered by the plugin */
    public static function getAll(Plugin $plugin) : array{
        return PluginPacks::find($plugin)?->getBehaviorPacks() ?? [];
    }
}
