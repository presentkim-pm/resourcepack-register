<?php

declare(strict_types=1);

namespace kim\present\register\resourcepack\tests;

use kim\present\register\resourcepack\ExperimentFlags;
use kim\present\register\resourcepack\internal\PacketHooks;
use kim\present\register\resourcepack\internal\PluginPacks;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ResourcePackChunkDataPacket;
use pocketmine\network\mcpe\protocol\ResourcePackChunkRequestPacket;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ResourcePackDataInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePacksInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePackStackPacket;
use pocketmine\network\mcpe\protocol\types\Experiments;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackInfoEntry;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackType;
use pocketmine\network\mcpe\protocol\types\ResourcePackClientResponseStatus;
use pocketmine\plugin\Plugin;
use pocketmine\resourcepacks\ResourcePack;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

use function str_repeat;
use function strtoupper;
use function strlen;
use function substr;

final class PluginPacksTest extends TestCase{

    private const PACK_ID = "0a1b2c3d-1111-4222-8333-444455556666";

    private static function pack(string $id = self::PACK_ID, string $contents = "zip contents") : ResourcePack{
        return new class($id, $contents) implements ResourcePack{
            public function __construct(private string $id, private string $contents){}

            public function getPackName() : string{ return "Behavior"; }

            public function getPackId() : string{ return $this->id; }

            public function getPackSize() : int{ return strlen($this->contents); }

            public function getPackVersion() : string{ return "1.2.3"; }

            public function getSha256() : string{ return str_repeat("\0", 32); }

            public function getPackChunk(int $start, int $length) : string{ return substr($this->contents, $start, $length); }
        };
    }

    public function testExperimentsAreAddedToExistingOnes() : void{
        $state = new PluginPacks();
        $original = new Experiments(["gametest" => true], true);
        self::assertSame($original, $state->applyExperiments($original), "nothing to add");

        $state->enableExperiment(ExperimentFlags::CREATOR_CAMERAS);
        $result = $state->applyExperiments($original);
        self::assertSame(["experimental_creator_cameras" => true, "gametest" => true], $result->getExperiments());
        self::assertTrue($result->hasPreviouslyUsedExperiments());

        $state->disableExperiment(ExperimentFlags::CREATOR_CAMERAS);
        self::assertSame($original, $state->applyExperiments($original));
    }

    public function testBehaviorPackIsListedAsAddon() : void{
        $state = new PluginPacks();
        $state->addBehaviorPack(self::pack(), true);

        $packet = new ResourcePacksInfoPacket();
        $state->applyBehaviorPackInfo($packet);
        self::assertCount(1, $packet->resourcePackEntries);
        $entry = $packet->resourcePackEntries[0];
        self::assertSame(self::PACK_ID, $entry->getPackId()->toString());
        self::assertSame("1.2.3", $entry->getVersion());
        self::assertTrue($entry->isAddonPack());
        self::assertTrue($entry->hasScripts());
        self::assertTrue($packet->hasAddons);
        self::assertTrue($packet->hasScripts);
    }

    public function testStackGetsBehaviorPackAndExperiments() : void{
        $state = new PluginPacks();
        $state->addBehaviorPack(self::pack(), false);
        $state->enableExperiment(ExperimentFlags::DATA_DRIVEN_ITEMS);

        $packet = ResourcePackStackPacket::create([], false, "1.26.60", new Experiments([], false), false);
        $state->applyStack($packet);
        self::assertCount(1, $packet->resourcePackStack);
        self::assertSame(self::PACK_ID, $packet->resourcePackStack[0]->getPackId());
        self::assertSame(["data_driven_items" => true], $packet->experiments->getExperiments());
    }

    public function testBehaviorPackIdIsCaseInsensitiveAndUnique() : void{
        $state = new PluginPacks();
        $state->addBehaviorPack(self::pack(strtoupper(self::PACK_ID)), false);
        self::assertNotNull($state->getBehaviorPack(self::PACK_ID));

        $this->expectException(\InvalidArgumentException::class);
        $state->addBehaviorPack(self::pack(), false);
    }

    public function testInvalidBehaviorPackIdIsRejected() : void{
        $this->expectException(\InvalidArgumentException::class);
        (new PluginPacks())->addBehaviorPack(self::pack("not-a-uuid"), false);
    }

    public function testRemoveBehaviorPack() : void{
        $state = new PluginPacks();
        $state->addBehaviorPack(self::pack(), false);
        self::assertTrue($state->removeBehaviorPack(strtoupper(self::PACK_ID)));
        self::assertFalse($state->removeBehaviorPack(self::PACK_ID));
        self::assertSame([], $state->getBehaviorPacks());
    }

    public function testCdnUrlIsFilledInOnlyForMatchingEntriesWithoutUrl() : void{
        $state = new PluginPacks();
        $state->setCdnUrl(strtoupper(self::PACK_ID), "1.2.3", "https://cdn.example.com/a.zip");

        $packet = new ResourcePacksInfoPacket();
        $id = Uuid::fromString(self::PACK_ID);
        $packet->resourcePackEntries = [
            new ResourcePackInfoEntry($id, "1.2.3", 10, "", "", self::PACK_ID, false, true),
            new ResourcePackInfoEntry($id, "1.0.0", 10),
            new ResourcePackInfoEntry($id, "1.2.3", 10, cdnUrl: "https://other.example.com/a.zip"),
        ];
        $state->applyCdnUrls($packet);

        [$matched, $otherVersion, $hasUrl] = $packet->resourcePackEntries;
        self::assertSame("https://cdn.example.com/a.zip", $matched->getCdnUrl());
        self::assertTrue($matched->isAddonPack(), "other fields are kept");
        self::assertSame(self::PACK_ID, $matched->getContentId());
        self::assertSame("", $otherVersion->getCdnUrl());
        self::assertSame("https://other.example.com/a.zip", $hasUrl->getCdnUrl());

        self::assertTrue($state->removeCdnUrl(self::PACK_ID, "1.2.3"));
        self::assertNull($state->getCdnUrl(self::PACK_ID, "1.2.3"));
    }

    public function testDownloadRequestForBehaviorPackIsAnsweredAndRemoved() : void{
        $state = new PluginPacks();
        $state->addBehaviorPack(self::pack(), false);

        /** @var list<ClientboundPacket> $sent */
        $sent = [];
        $session = self::createStub(NetworkSession::class);
        $session->method("sendDataPacket")->willReturnCallback(static function(ClientboundPacket $packet) use (&$sent) : bool{
            $sent[] = $packet;
            return true;
        });

        $packet = ResourcePackClientResponsePacket::create(
            ResourcePackClientResponseStatus::SEND_PACKS,
            [self::PACK_ID . "_1.2.3", "ffffffff-1111-4222-8333-444455556666_1.0.0"]
        );
        $state->handleClientResponse($packet, new DataPacketReceiveEvent($session, $packet));

        self::assertSame(["ffffffff-1111-4222-8333-444455556666_1.0.0"], $packet->packIds, "the server's own pack is left");
        self::assertCount(1, $sent);
        self::assertInstanceOf(ResourcePackDataInfoPacket::class, $sent[0]);
        self::assertSame(self::PACK_ID, $sent[0]->packId);
        self::assertSame(ResourcePackType::BEHAVIORS, $sent[0]->packType);
    }

    public function testChunkRequestForBehaviorPackIsAnsweredAndCancelled() : void{
        $contents = str_repeat("a", PluginPacks::BEHAVIOR_PACK_CHUNK_SIZE + 5);
        $state = new PluginPacks();
        $state->addBehaviorPack(self::pack(self::PACK_ID, $contents), false);

        /** @var list<ClientboundPacket> $sent */
        $sent = [];
        $session = self::createStub(NetworkSession::class);
        $session->method("sendDataPacket")->willReturnCallback(static function(ClientboundPacket $packet) use (&$sent) : bool{
            $sent[] = $packet;
            return true;
        });

        $packet = ResourcePackChunkRequestPacket::create(self::PACK_ID, 1);
        $event = new DataPacketReceiveEvent($session, $packet);
        $state->handleChunkRequest($packet, $event);

        self::assertTrue($event->isCancelled());
        self::assertCount(1, $sent);
        self::assertInstanceOf(ResourcePackChunkDataPacket::class, $sent[0]);
        self::assertSame(PluginPacks::BEHAVIOR_PACK_CHUNK_SIZE, $sent[0]->offset);
        self::assertSame("aaaaa", $sent[0]->data);

        $other = ResourcePackChunkRequestPacket::create("ffffffff-1111-4222-8333-444455556666", 0);
        $otherEvent = new DataPacketReceiveEvent($session, $other);
        $state->handleChunkRequest($other, $otherEvent);
        self::assertFalse($otherEvent->isCancelled(), "requests for other packs are left to the server");
    }

    public function testDisabledPluginIsRejected() : void{
        $plugin = self::createStub(Plugin::class);
        $plugin->method("isEnabled")->willReturn(false);
        $plugin->method("getName")->willReturn("Test");

        $this->expectException(\LogicException::class);
        PacketHooks::assertEnabled($plugin);
    }
}
