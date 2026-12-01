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

namespace kim\present\register\resourcepack\internal;

use pocketmine\event\EventPriority;
use pocketmine\event\plugin\PluginDisableEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\plugin\Plugin;
use pocketmine\Server;

/**
 * Event wiring shared by the plugin-bound APIs: packet listeners filtered by packet class, and a callback run when
 * the plugin is disabled. Every listener is registered as the given plugin, so the server removes it when the plugin
 * is disabled.
 *
 * @internal
 */
final class PacketHooks{

    private function __construct(){}

    /**
     * Calls $handler for every packet of $class sent to clients.
     *
     * @template T of ClientboundPacket
     * @param class-string<T>     $class
     * @param \Closure(T) : void $handler
     *
     * @throws \LogicException if the plugin is not enabled
     */
    public static function onSend(Plugin $plugin, string $class, \Closure $handler, int $priority) : void{
        self::assertEnabled($plugin);
        Server::getInstance()->getPluginManager()->registerEvent(
            DataPacketSendEvent::class,
            static function(DataPacketSendEvent $event) use ($class, $handler) : void{
                foreach($event->getPackets() as $packet){
                    if($packet instanceof $class){
                        $handler($packet);
                    }
                }
            },
            $priority,
            $plugin
        );
    }

    /**
     * Calls $handler for every packet of $class received from clients.
     *
     * @template T of ServerboundPacket
     * @param class-string<T>                             $class
     * @param \Closure(T, DataPacketReceiveEvent) : void $handler
     *
     * @throws \LogicException if the plugin is not enabled
     */
    public static function onReceive(Plugin $plugin, string $class, \Closure $handler, int $priority) : void{
        self::assertEnabled($plugin);
        Server::getInstance()->getPluginManager()->registerEvent(
            DataPacketReceiveEvent::class,
            static function(DataPacketReceiveEvent $event) use ($class, $handler) : void{
                $packet = $event->getPacket();
                if($packet instanceof $class){
                    $handler($packet, $event);
                }
            },
            $priority,
            $plugin
        );
    }

    /**
     * Calls $handler once when the plugin is disabled, before its own onDisable() runs.
     *
     * @param \Closure() : void $handler
     *
     * @throws \LogicException if the plugin is not enabled
     */
    public static function onDisable(Plugin $plugin, \Closure $handler) : void{
        self::assertEnabled($plugin);
        Server::getInstance()->getPluginManager()->registerEvent(
            PluginDisableEvent::class,
            static function(PluginDisableEvent $event) use ($plugin, $handler) : void{
                if($event->getPlugin() === $plugin){
                    $handler();
                }
            },
            EventPriority::MONITOR,
            $plugin
        );
    }

    /** @throws \LogicException */
    public static function assertEnabled(Plugin $plugin) : void{
        if(!$plugin->isEnabled()){
            throw new \LogicException(
                "Plugin {$plugin->getName()} is not enabled: bind resource packs in onEnable() or later, not in onLoad()"
            );
        }
    }
}
