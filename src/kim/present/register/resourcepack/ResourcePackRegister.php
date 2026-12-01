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

use Ahc\Json\Comment as CommentedJsonDecoder;
use kim\present\register\resourcepack\internal\PacketHooks;
use pocketmine\plugin\Plugin;
use pocketmine\plugin\PluginBase;
use pocketmine\resourcepacks\ResourcePack as IResourcePack;
use pocketmine\resourcepacks\ResourcePackException;
use pocketmine\resourcepacks\ResourcePackManager;
use pocketmine\resourcepacks\ZippedResourcePack;
use pocketmine\Server;

use function array_filter;
use function array_values;
use function dirname;
use function count;
use function explode;
use function file_get_contents;
use function hash_final;
use function hash_init;
use function hash_update;
use function hash_update_file;
use function is_dir;
use function is_file;
use function is_writable;
use function json_encode;
use function ksort;
use function md5;
use function preg_replace;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class ResourcePackRegister{

    /**
     * Version of the archive layout (entry order, JSON minification, ...), part of the fingerprint.
     * Bump it whenever a change makes the same source produce a different archive, so old archives are rebuilt.
     */
    private const ARCHIVE_FORMAT = "resourcepack-register/1";

    private function __construct(){}

    /**
     * Register the resource pack to the end of the resource stack.
     *
     * @param ResourcePackManager|null $manager The manager to register to, null (default) for the server's one
     *
     * @throws \InvalidArgumentException if the pack has an invalid UUID or a pack with the same UUID is registered already
     */
    public static function registerPack(IResourcePack $resourcePack, ?ResourcePackManager $manager = null) : void{
        $manager ??= Server::getInstance()->getResourcePackManager();
        $manager->setResourceStack([...$manager->getResourceStack(), $resourcePack]);
    }

    /**
     * Remove the resource pack with the given UUID (case-insensitive) from the resource stack.
     * Does nothing but return false if there is no such pack.
     *
     * @param ResourcePackManager|null $manager The manager to remove from, null (default) for the server's one
     *
     * @return bool whether a pack was removed
     */
    public static function unregisterPack(string $packId, ?ResourcePackManager $manager = null) : bool{
        $manager ??= Server::getInstance()->getResourcePackManager();
        $packId = strtolower($packId);
        $stack = $manager->getResourceStack();
        $remaining = array_values(array_filter($stack, static fn(IResourcePack $pack) => strtolower($pack->getPackId()) !== $packId));
        if(count($remaining) === count($stack)){
            return false;
        }
        $manager->setResourceStack($remaining);
        $manager->setPackEncryptionKey($packId, null);
        return true;
    }

    /**
     * Register the resource pack for as long as the plugin is enabled: it is removed when the plugin is disabled.
     *
     * Use it in onEnable(), so the pack is registered again when the plugin is enabled again.
     *
     * @param bool                     $required Whether players must accept the server's resource packs to join.
     *                                           Turning it on is not undone when the plugin is disabled, because
     *                                           another plugin may rely on it too.
     * @param ResourcePackManager|null $manager  The manager to register to, null (default) for the server's one
     *
     * @return IResourcePack the given pack
     * @throws \InvalidArgumentException if the pack has an invalid UUID or a pack with the same UUID is registered already
     * @throws \LogicException if the plugin is not enabled
     */
    public static function bind(
        Plugin $plugin,
        IResourcePack $resourcePack,
        bool $required = false,
        ?ResourcePackManager $manager = null
    ) : IResourcePack{
        PacketHooks::assertEnabled($plugin);
        $manager ??= Server::getInstance()->getResourcePackManager();
        self::registerPack($resourcePack, $manager);
        if($required){
            $manager->setResourcePacksRequired(true);
        }
        $packId = $resourcePack->getPackId();
        PacketHooks::onDisable($plugin, static function() use ($packId, $manager) : void{
            self::unregisterPack($packId, $manager);
        });
        return $resourcePack;
    }

    /**
     * {@link registerFromResource()} and {@link bind()} at once: builds the pack from the plugin resources and registers
     * it until the plugin is disabled.
     *
     * ```php
     * protected function onEnable() : void{
     *     ResourcePackRegister::bindFromResource($this, "pack", required: true);
     * }
     * ```
     *
     * @param bool $required Whether players must accept the server's resource packs to join, see bind()
     * @param bool $isTemp   Whether archive to temporary dir. if false, archive to resource_packs dir
     *
     * @return IResourcePack the registered pack
     * @throws ResourcePackException if the pack could not be built
     * @throws \InvalidArgumentException if the pack has an invalid UUID or a pack with the same UUID is registered already
     * @throws \LogicException if the plugin is not enabled
     */
    public static function bindFromResource(
        PluginBase $plugin,
        string $resourcePath,
        bool $required = false,
        bool $isTemp = true,
        ?ResourcePackManager $manager = null
    ) : IResourcePack{
        PacketHooks::assertEnabled($plugin);
        $manager ??= Server::getInstance()->getResourcePackManager();
        $pack = self::registerFromResource($plugin, $resourcePath, $isTemp, $manager);
        if($required){
            $manager->setResourcePacksRequired(true);
        }
        $packId = $pack->getPackId();
        PacketHooks::onDisable($plugin, static function() use ($packId, $manager) : void{
            self::unregisterPack($packId, $manager);
        });
        return $pack;
    }

    /**
     * Register resource pack from the specified directory of plugin resources
     *
     * @param bool $isTemp Whether archive to temporary dir. if false, archive to resource_packs dir
     *
     * @return IResourcePack the registered pack
     * @throws ResourcePackException if the pack could not be built
     */
    public static function registerFromResource(
        PluginBase $plugin,
        string $resourcePath,
        bool $isTemp = true,
        ?ResourcePackManager $manager = null
    ) : IResourcePack{
        return self::registerFromDirectory(
            $plugin->getResourcePath($resourcePath),
            $isTemp,
            $plugin->getName() . "." . str_replace("/", ".", $resourcePath),
            $manager
        );
    }

    /**
     * Register resource pack from the specified directory
     *
     * The directory must contain the manifest.json of the pack at its root.
     * Hidden files and folders (names starting with ".") are left out.
     *
     * @param bool   $isTemp     Whether archive to temporary dir. if false, archive to resource_packs dir
     * @param string $outputName Using when $isTemp is false, if empty, use md5 hash of $addonDir.
     *                           Characters other than letters, digits, ".", "_" and "-" are replaced with "_"
     *
     * @return IResourcePack the registered pack
     * @throws ResourcePackException if the pack could not be built
     */
    public static function registerFromDirectory(
        string $addonDir,
        bool $isTemp = true,
        string $outputName = "",
        ?ResourcePackManager $manager = null
    ) : IResourcePack{
        $manager ??= Server::getInstance()->getResourcePackManager();

        if($isTemp){
            $tmp = tempnam(sys_get_temp_dir(), "pm$");
            if($tmp === false){
                throw new ResourcePackException("Failed to create a temporary file");
            }
            try{
                self::archiveDirectory($addonDir, $tmp);
                $pack = new TempResourcePack($tmp);
            }finally{
                //TempResourcePack keeps the contents in memory, the file is never needed again
                self::removeFile($tmp);
            }
        }else{
            $name = preg_replace('/[^A-Za-z0-9._-]/', "_", $outputName !== "" ? $outputName : md5($addonDir));
            $output = $manager->getPath() . "_resourcepack-register." . $name . ".zip";
            try{
                $pack = self::loadZippedPack($addonDir, $output);
            }catch(\Throwable $e){
                self::removeFile($output);
                throw $e;
            }
        }

        self::registerPack($pack, $manager);
        return $pack;
    }

    /**
     * Build $sourceDir into the zip file $outputPath (reusing it when it is up to date, see archiveDirectoryIfChanged())
     * and load it as a {@link ZippedResourcePack}.
     *
     * This is what {@link registerFromDirectory()} does with `$isTemp = false`, for callers that choose the path of the
     * zip themselves. The pack is not registered. A zip left at $outputPath by a failed load is not removed.
     *
     * @throws ResourcePackException if the pack could not be built or loaded
     */
    public static function loadZippedPack(string $sourceDir, string $outputPath) : ZippedResourcePack{
        if(!self::archiveDirectoryIfChanged($sourceDir, $outputPath)){
            try{
                return new ZippedResourcePack($outputPath);
            }catch(ResourcePackException){
                //The reused zip is damaged, build it again
                self::archiveDirectory($sourceDir, $outputPath);
            }
        }
        return new ZippedResourcePack($outputPath);
    }

    /**
     * Archive the files of $sourceDir into the zip file $outputPath.
     *
     * Entries are sorted and carry the modification time of their source file, so the same directory always
     * produces the same archive. (The client re-downloads a pack when its hash changes)
     * The archive comment holds a fingerprint of the source files, see archiveDirectoryIfChanged().
     *
     * @throws ResourcePackException
     */
    public static function archiveDirectory(string $sourceDir, string $outputPath) : void{
        $files = self::collectFiles($sourceDir, $outputPath);
        self::writeArchive($files, $outputPath, self::fingerprint($files));
    }

    /**
     * Same as archiveDirectory(), but does nothing when $outputPath is already the archive of the same source files.
     *
     * The source files (paths, modification times and contents) are hashed and the hash is compared with the one in
     * the comment of the existing archive. Hashing reads the files but skips compressing and writing the archive,
     * so restarting a server with an unchanged pack is cheap and the pack file is not touched.
     *
     * @return bool true if the archive was (re)built, false if the existing one was kept
     * @throws ResourcePackException
     */
    public static function archiveDirectoryIfChanged(string $sourceDir, string $outputPath) : bool{
        $files = self::collectFiles($sourceDir, $outputPath);
        $fingerprint = self::fingerprint($files);
        if(is_file($outputPath)){
            $existing = new \ZipArchive();
            if($existing->open($outputPath, \ZipArchive::RDONLY) === true){
                $comment = $existing->getArchiveComment();
                $existing->close();
                if($comment === $fingerprint){
                    return false;
                }
            }
        }
        self::writeArchive($files, $outputPath, $fingerprint);
        return true;
    }

    /**
     * @return array<string, \SplFileInfo> path in the archive => source file, sorted by path
     * @throws ResourcePackException
     */
    private static function collectFiles(string $sourceDir, string $outputPath) : array{
        if(!is_dir($sourceDir)){
            throw new ResourcePackException("Resource pack directory $sourceDir not found");
        }
        $outputDir = dirname($outputPath);
        if(!is_dir($outputDir) || !is_writable($outputDir)){
            throw new ResourcePackException("Output directory $outputDir does not exist or is not writable");
        }

        $files = [];
        try{
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS)
            );
            /** @var \SplFileInfo $fileInfo */
            foreach($iterator as $fileInfo){
                if(!$fileInfo->isFile()){
                    continue;
                }
                $innerPath = str_replace("\\", "/", $iterator->getSubPathname());
                foreach(explode("/", $innerPath) as $segment){
                    if(str_starts_with($segment, ".")){
                        continue 2;
                    }
                }
                $files[$innerPath] = $fileInfo;
            }
        }catch(\UnexpectedValueException $e){
            throw new ResourcePackException("Failed to read $sourceDir: " . $e->getMessage(), 0, $e);
        }
        ksort($files);
        return $files;
    }

    /**
     * Hash of everything that ends up in the archive: the format version, and the path, modification time and
     * contents of each file.
     *
     * @param array<string, \SplFileInfo> $files
     *
     * @throws ResourcePackException
     */
    private static function fingerprint(array $files) : string{
        $context = hash_init("sha256");
        hash_update($context, self::ARCHIVE_FORMAT . "\0");
        foreach($files as $innerPath => $fileInfo){
            hash_update($context, $innerPath . "\0" . $fileInfo->getMTime() . "\0" . $fileInfo->getSize() . "\0");
            if(!@hash_update_file($context, $fileInfo->getPathname())){
                throw new ResourcePackException("Failed to open {$fileInfo->getPathname()} file");
            }
        }
        return self::ARCHIVE_FORMAT . ":" . hash_final($context);
    }

    /**
     * @param array<string, \SplFileInfo> $files
     *
     * @throws ResourcePackException
     */
    private static function writeArchive(array $files, string $outputPath, string $comment) : void{
        $archive = new \ZipArchive();
        $openResult = $archive->open($outputPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if($openResult !== true){
            throw new ResourcePackException("Encountered ZipArchive error code $openResult while trying to create $outputPath");
        }

        foreach($files as $innerPath => $fileInfo){
            $realPath = $fileInfo->getPathname();
            if(str_ends_with($innerPath, ".json")){
                $contents = file_get_contents($realPath);
                if($contents === false){
                    $archive->unchangeAll();
                    $archive->close();
                    throw new ResourcePackException("Failed to open $realPath file");
                }
                $added = $archive->addFromString($innerPath, self::minifyJson($contents));
            }else{
                //Read when the archive is written, so large textures and sounds are not held in memory together
                $added = $archive->addFile($realPath, $innerPath);
            }
            if(
                !$added ||
                !$archive->setCompressionName($innerPath, \ZipArchive::CM_DEFLATE) ||
                !$archive->setMtimeName($innerPath, $fileInfo->getMTime())
            ){
                $archive->unchangeAll();
                $archive->close();
                throw new ResourcePackException("Failed to add $innerPath to the archive");
            }
        }
        if(!$archive->setArchiveComment($comment)){
            $archive->unchangeAll();
            $archive->close();
            throw new ResourcePackException("Failed to set the comment of the archive $outputPath");
        }
        //ZipArchive::close() also raises a PHP warning on failure, which the server would turn into an exception
        if(!@$archive->close()){
            self::removeFile($outputPath);
            throw new ResourcePackException("Failed to write the archive $outputPath");
        }
    }

    /** Strips comments and whitespace from JSON (Minecraft allows comments in them). Invalid JSON is returned as it is. */
    private static function minifyJson(string $contents) : string{
        try{
            $encoded = json_encode(
                (new CommentedJsonDecoder())->decode($contents),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
        }catch(\RuntimeException){
            return $contents;
        }
        return $encoded === false ? $contents : $encoded;
    }

    private static function removeFile(string $path) : void{
        if(is_file($path)){
            unlink($path);
        }
    }
}
