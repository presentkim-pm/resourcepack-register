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
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\ResourcePackChunkDataPacket;
use pocketmine\network\mcpe\protocol\ResourcePackChunkRequestPacket;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ResourcePackDataInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePacksInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePackStackPacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\types\Experiments;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackInfoEntry;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackStackEntry;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackType;
use pocketmine\network\mcpe\protocol\types\ResourcePackClientResponseStatus;
use pocketmine\plugin\Plugin;
use pocketmine\resourcepacks\ResourcePack as IResourcePack;
use Ramsey\Uuid\Uuid;

use function array_values;
use function ceil;
use function count;
use function spl_object_id;
use function strpos;
use function strtolower;
use function substr;

/**
 * What one plugin added to the resource pack sequence: behavior packs, experiment flags and CDN urls.
 *
 * Each plugin gets its own instance and its own packet listeners, registered as that plugin. Every plugin bundles
 * its own (shaded) copy of this library, so nothing here is shared between plugins anyway; the listeners only ever
 * add to what is already in the packet, which keeps plugins that use different copies from undoing each other.
 *
 * @internal
 */
final class PluginPacks{

    /** Chunk size used when sending behavior packs. */
    public const BEHAVIOR_PACK_CHUNK_SIZE = 128 * 1024;

    /** @var array<int, self> by spl_object_id() of the plugin */
    private static array $instances = [];

    /** @var array<string, bool> experiment name => enabled */
    private array $experiments = [];

    /** @var array<string, IResourcePack> lowercase pack UUID => behavior pack */
    private array $behaviorPacks = [];

    /** @var array<string, bool> lowercase pack UUID => whether the pack has a script module */
    private array $behaviorPackScripts = [];

    /** @var array<string, string> key (see cdnKey()) => url */
    private array $cdnUrls = [];

    /**
     * Returns the state of the plugin, creating it (and registering its listeners) on first use.
     *
     * @throws \LogicException if the plugin is not enabled
     */
    public static function of(Plugin $plugin) : self{
        $id = spl_object_id($plugin);
        if(isset(self::$instances[$id])){
            return self::$instances[$id];
        }

        PacketHooks::assertEnabled($plugin);
        $state = new self();
        self::$instances[$id] = $state;
        $state->install($plugin);
        PacketHooks::onDisable($plugin, static function() use ($id) : void{
            unset(self::$instances[$id]);
        });
        return $state;
    }

    /** Returns the state of the plugin if it has one, without creating it. */
    public static function find(Plugin $plugin) : ?self{
        return self::$instances[spl_object_id($plugin)] ?? null;
    }

    private function install(Plugin $plugin) : void{
        //Entries are added early, so plugins listening later (like a CDN plugin) see them
        PacketHooks::onSend($plugin, ResourcePacksInfoPacket::class, $this->applyBehaviorPackInfo(...), EventPriority::LOW);
        PacketHooks::onSend($plugin, ResourcePackStackPacket::class, $this->applyStack(...), EventPriority::LOW);
        PacketHooks::onSend($plugin, StartGamePacket::class, function(StartGamePacket $packet) : void{
            $packet->levelSettings->experiments = $this->applyExperiments($packet->levelSettings->experiments);
        }, EventPriority::LOW);
        //CDN urls are filled in last, so they also reach the entries other plugins added
        PacketHooks::onSend($plugin, ResourcePacksInfoPacket::class, $this->applyCdnUrls(...), EventPriority::HIGHEST);

        PacketHooks::onReceive($plugin, ResourcePackClientResponsePacket::class, $this->handleClientResponse(...), EventPriority::LOWEST);
        PacketHooks::onReceive($plugin, ResourcePackChunkRequestPacket::class, $this->handleChunkRequest(...), EventPriority::LOWEST);
    }

    /** @internal Only public for tests, use {@link of()} */
    public function __construct(){}

    public function enableExperiment(string $name) : void{
        $this->experiments[$name] = true;
    }

    public function disableExperiment(string $name) : void{
        unset($this->experiments[$name]);
    }

    /** @return array<string, bool> */
    public function getExperiments() : array{
        return $this->experiments;
    }

    /** @throws \InvalidArgumentException if the pack has an invalid UUID or a pack with the same UUID is added already */
    public function addBehaviorPack(IResourcePack $pack, bool $hasScripts) : void{
        $id = strtolower($pack->getPackId());
        if(!Uuid::isValid($id)){
            throw new \InvalidArgumentException("Invalid behavior pack UUID ($id)");
        }
        if(isset($this->behaviorPacks[$id])){
            throw new \InvalidArgumentException("Cannot add two behavior packs with the same UUID ($id)");
        }
        $this->behaviorPacks[$id] = $pack;
        $this->behaviorPackScripts[$id] = $hasScripts;
    }

    public function removeBehaviorPack(string $packId) : bool{
        $id = strtolower($packId);
        if(!isset($this->behaviorPacks[$id])){
            return false;
        }
        unset($this->behaviorPacks[$id], $this->behaviorPackScripts[$id]);
        return true;
    }

    public function getBehaviorPack(string $packId) : ?IResourcePack{
        return $this->behaviorPacks[strtolower($packId)] ?? null;
    }

    /** @return list<IResourcePack> */
    public function getBehaviorPacks() : array{
        return array_values($this->behaviorPacks);
    }

    public function setCdnUrl(string $packId, string $packVersion, string $url) : void{
        $this->cdnUrls[self::cdnKey($packId, $packVersion)] = $url;
    }

    public function removeCdnUrl(string $packId, string $packVersion) : bool{
        $key = self::cdnKey($packId, $packVersion);
        if(!isset($this->cdnUrls[$key])){
            return false;
        }
        unset($this->cdnUrls[$key]);
        return true;
    }

    public function getCdnUrl(string $packId, string $packVersion) : ?string{
        return $this->cdnUrls[self::cdnKey($packId, $packVersion)] ?? null;
    }

    public function clearCdnUrls() : void{
        $this->cdnUrls = [];
    }

    private static function cdnKey(string $packId, string $packVersion) : string{
        return strtolower($packId) . "_" . $packVersion;
    }

    /**
     * Returns experiments with the enabled flags of this plugin added (or itself if there is nothing to add).
     * Flags already in the packet are kept, so experiments enabled by other plugins stay on.
     */
    public function applyExperiments(Experiments $experiments) : Experiments{
        if(count($this->experiments) === 0){
            return $experiments;
        }
        return new Experiments(
            $this->experiments + $experiments->getExperiments(),
            $experiments->hasPreviouslyUsedExperiments()
        );
    }

    /** Lists the behavior packs (since Bedrock 1.21.100 they share the list of the resource packs, flagged as add-ons). */
    public function applyBehaviorPackInfo(ResourcePacksInfoPacket $packet) : void{
        foreach($this->behaviorPacks as $id => $pack){
            $hasScripts = $this->behaviorPackScripts[$id] ?? false;
            $packet->resourcePackEntries[] = new ResourcePackInfoEntry(
                Uuid::fromString($id),
                $pack->getPackVersion(),
                $pack->getPackSize(),
                "",
                "",
                $id,
                $hasScripts,
                true
            );
            $packet->hasAddons = true;
            $packet->hasScripts = $packet->hasScripts || $hasScripts;
        }
    }

    /** Adds the behavior packs to the pack stack and the experiment flags to it. */
    public function applyStack(ResourcePackStackPacket $packet) : void{
        foreach($this->behaviorPacks as $id => $pack){
            $packet->resourcePackStack[] = new ResourcePackStackEntry($id, $pack->getPackVersion(), "");
        }
        $packet->experiments = $this->applyExperiments($packet->experiments);
    }

    /** Fills in the CDN urls of the listed packs, leaving alone entries that already have one. */
    public function applyCdnUrls(ResourcePacksInfoPacket $packet) : void{
        if(count($this->cdnUrls) === 0){
            return;
        }
        $entries = [];
        foreach($packet->resourcePackEntries as $entry){
            $url = $this->cdnUrls[self::cdnKey($entry->getPackId()->toString(), $entry->getVersion())] ?? null;
            if($url === null || $entry->getCdnUrl() !== ""){
                $entries[] = $entry;
                continue;
            }
            //The entries are immutable, so the matching one is rebuilt
            $entries[] = new ResourcePackInfoEntry(
                $entry->getPackId(),
                $entry->getVersion(),
                $entry->getSizeBytes(),
                $entry->getEncryptionKey(),
                $entry->getSubPackName(),
                $entry->getContentId(),
                $entry->hasScripts(),
                $entry->isAddonPack(),
                $entry->isRtxCapable(),
                $url
            );
        }
        $packet->resourcePackEntries = $entries;
    }

    /**
     * Answers the download requests for behavior packs and removes them from the packet, so the server only answers
     * the ones for its own resource packs.
     */
    public function handleClientResponse(ResourcePackClientResponsePacket $packet, DataPacketReceiveEvent $event) : void{
        if($packet->status !== ResourcePackClientResponseStatus::SEND_PACKS || count($this->behaviorPacks) === 0){
            return;
        }
        $session = $event->getOrigin();
        $remaining = [];
        foreach($packet->packIds as $requested){
            //The client may append "_<version>" to the UUID
            $splitPos = strpos($requested, "_");
            $pack = $this->getBehaviorPack($splitPos !== false ? substr($requested, 0, $splitPos) : $requested);
            if($pack === null){
                $remaining[] = $requested;
                continue;
            }
            $session->sendDataPacket(ResourcePackDataInfoPacket::create(
                strtolower($pack->getPackId()),
                self::BEHAVIOR_PACK_CHUNK_SIZE,
                (int) ceil($pack->getPackSize() / self::BEHAVIOR_PACK_CHUNK_SIZE),
                $pack->getPackSize(),
                $pack->getSha256(),
                false,
                ResourcePackType::BEHAVIORS
            ));
        }
        $packet->packIds = $remaining;
    }

    /** Sends the requested chunk of a behavior pack and cancels the event, so the server does not reject the request. */
    public function handleChunkRequest(ResourcePackChunkRequestPacket $packet, DataPacketReceiveEvent $event) : void{
        $pack = $this->getBehaviorPack($packet->packId);
        if($pack === null){
            return;
        }
        $event->cancel();

        $offset = $packet->chunkIndex * self::BEHAVIOR_PACK_CHUNK_SIZE;
        if($offset < 0 || $offset >= $pack->getPackSize()){
            $event->getOrigin()->disconnectWithError("Invalid out-of-bounds request for chunk $packet->chunkIndex of behavior pack $packet->packId");
            return;
        }
        $event->getOrigin()->sendDataPacket(ResourcePackChunkDataPacket::create(
            strtolower($pack->getPackId()),
            $packet->chunkIndex,
            $offset,
            $pack->getPackChunk($offset, self::BEHAVIOR_PACK_CHUNK_SIZE)
        ));
    }
}
