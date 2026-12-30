<?php

declare(strict_types=1);

namespace craft\base {
    class Component {}
}

namespace craft\elements {
    class Asset
    {
        public int $id = 12;
        public int $siteId = 1;
        public int $volumeId = 1;
        public ?string $dateModified = null;
        public static function find(): self { return new self(); }
        public function id(int $id): self { return $this; }
        public function siteId(int $id): self { return $this; }
        public function one(): self { return $this; }
        public function getPath(): string { return 'source.mp4'; }
    }
}

namespace nystudio107\transcoder {
    class Transcoder
    {
        public static self $plugin;
        public function getSettings(): object
        {
            return new \ArrayObject([
                'autoEncodeVideoOptions' => ['videoEncoder' => 'mp4'],
                'autoEncodeEncodingOptions' => [],
                'videoEncoders' => ['mp4' => ['videoCodec' => 'libx264', 'videoCodecOptions' => '-pix_fmt yuv420p', 'threads' => 1, 'fileFormat' => 'mp4']],
                'autoCropVideoBlackBars' => false,
                'ffmpegPath' => 'ffmpeg',
            ], \ArrayObject::ARRAY_AS_PROPS);
        }
    }
}

namespace {
    use craft\elements\Asset;
    use nystudio107\transcoder\Transcoder;
    use nystudio107\transcoder\services\Transcode;

    require dirname(__DIR__) . '/vendor/autoload.php';
    class Craft {
        public static function info(...$args): void {}
    }
    Transcoder::$plugin = new Transcoder();
    $dir = sys_get_temp_dir() . '/reencode-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $service = new class($dir) extends Transcode {
        public bool $missingLogo = false;
        public bool $active = false;
        public function __construct(private string $dir) {}
        public function isRuntimeEncodingEnabled(): bool { return true; }
        protected function getVideoOutputInfo(Asset|string $filePath, array $options, bool $check = true): array
        {
            return ['encodedFile' => $this->dir . '/out.mp4', 'source' => $this->dir . '/source.mp4'];
        }
        protected function getVideoOutputOwnerId(string $path): ?int { return 12; }
        protected function isSafeAutomaticRefreshPath(string $path, string $kind): bool { return true; }
        protected function coalesceOptions(string $name, array $options): array { return $options; }
        protected function getVideoWatermarkStatusDebug(array $options = []): array { return ['enabled' => true, 'requested' => true]; }
        protected function getVideoWatermarkConfig(array $options = []): ?array
        {
            return $this->missingLogo ? null : [
                'path' => $this->dir . '/logo.png', 'label' => 'fixture', 'width' => 38, 'height' => 38,
                'animation' => 'none', 'opacity' => 100, 'position' => 'top-left',
                'paddingTop' => 0, 'paddingBottom' => 0, 'paddingLeft' => 0, 'paddingRight' => 0,
            ];
        }
        protected function acquireVideoQueueLock(string $key): mixed { return tmpfile(); }
        protected function isAutomaticVideoAssetWorkActive(Asset $asset): bool { return $this->active; }
        protected function hasAutomaticVideoAssetStagingFiles(Asset $asset): bool { return false; }
        protected function claimVideoOutput(Asset $asset, string $file): void {}
        public function getFileInfo(Asset|string $filePath, bool $summary = false): ?array
        {
            return json_decode(shell_exec('ffprobe -v error -show_streams -of json ' . escapeshellarg($filePath)), true);
        }
    };
    try {
        exec("ffmpeg -v error -f lavfi -i color=black:s=320x180 -t 1 -c:v libx264 $dir/source.mp4", $output, $code);
        exec("ffmpeg -v error -f lavfi -i color=white:s=128x128 -frames:v 1 $dir/logo.png", $output, $code);
        copy("$dir/source.mp4", "$dir/out.mp4");
        file_put_contents("$dir/poster.jpg", 'unchanged');
        $original = hash_file('sha256', "$dir/source.mp4");
        $asset = new Asset();
        $service->replaceEncodedVideo($asset, time() + 15);
        $replacement = hash_file('sha256', "$dir/out.mp4");
        if ($replacement === $original || hash_file('sha256', "$dir/source.mp4") !== $original) {
            throw new LogicException('Expected only the encoded video to change.');
        }
        foreach (['active', 'missingLogo', 'invalidSource'] as $case) {
            $service->active = $case === 'active';
            $service->missingLogo = $case === 'missingLogo';
            if ($case === 'invalidSource') {
                file_put_contents("$dir/source.mp4", 'broken');
            }
            try {
                $service->replaceEncodedVideo($asset, time() + 15);
                throw new LogicException("Expected $case to prevent publication");
            } catch (RuntimeException $error) {
                echo $error->getMessage() . PHP_EOL;
            }
            if (hash_file('sha256', "$dir/out.mp4") !== $replacement || glob("$dir/*.part-*")
                || file_get_contents("$dir/poster.jpg") !== 'unchanged') {
                throw new LogicException("Unsafe replacement during $case");
            }
        }
        echo "Re-encode checks passed\n";
    } finally {
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}
