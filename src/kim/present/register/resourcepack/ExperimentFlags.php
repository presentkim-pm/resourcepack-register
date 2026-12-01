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

use function array_keys;

/**
 * Turns on experiment toggles (the "Experiments" of the world settings) for the clients, such as
 * `experimental_creator_cameras` or `data_driven_items`, by adding them to StartGamePacket and ResourcePackStackPacket.
 *
 * The flags are added to the ones already in the packets, so several plugins can each enable their own.
 * They are removed when the plugin that enabled them is disabled.
 */
final class ExperimentFlags{

    public const CREATOR_CAMERAS = "experimental_creator_cameras";
    public const DATA_DRIVEN_ITEMS = "data_driven_items";
    public const MOLANG_FEATURES = "experimental_molang_features";
    public const SCRIPTING = "scripting";
    public const UPCOMING_CREATOR_FEATURES = "upcoming_creator_features";
    public const GAMETEST = "gametest";

    private function __construct(){}

    /**
     * Enables the experiments for players who join from now on.
     *
     * @throws \LogicException if the plugin is not enabled (call it in onEnable() or later)
     */
    public static function enable(Plugin $plugin, string ...$names) : void{
        $state = PluginPacks::of($plugin);
        foreach($names as $name){
            $state->enableExperiment($name);
        }
    }

    /** Stops adding the experiments enabled by the plugin. Players who already joined keep them until they rejoin. */
    public static function disable(Plugin $plugin, string ...$names) : void{
        $state = PluginPacks::find($plugin);
        foreach($names as $name){
            $state?->disableExperiment($name);
        }
    }

    /** @return list<string> names of the experiments enabled by the plugin */
    public static function getEnabled(Plugin $plugin) : array{
        return array_keys(PluginPacks::find($plugin)?->getExperiments() ?? []);
    }
}
