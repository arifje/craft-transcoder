<?php

namespace nystudio107\transcoder\jobs;

use Craft;
use craft\elements\Asset;
use craft\queue\BaseJob;
use nystudio107\transcoder\Transcoder;
use RuntimeException;
use Throwable;

/** Explicit editor request to replace an existing encode without interrupting playback. */
final class ReencodeVideo extends BaseJob
{
    use CapacityWaitTrait;

    public int $assetId;
    public int $queueTtrSeconds = 1800;

    public function execute($queue): void
    {
        $this->startExecutionClock();
        $asset = Asset::find()->id($this->assetId)->siteId('*')->unique()->one();
        $plugin = Transcoder::$plugin;
        $service = $plugin->transcode;
        $settings = $plugin->getSettings();
        if (!$asset || !$service->isVideoAsset($asset) || $service->isTemporaryUploadAsset($asset)) {
            throw new RuntimeException('Video asset unavailable for re-encoding.');
        }
        if (!$settings->enableVideoEncoding || !$service->isRuntimeEncodingEnabled()) {
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Encoding disabled'));
            return;
        }
        $slot = $plugin->encodingConcurrency->acquire('video', (int)$settings->videoMaxConcurrentJobs, 'video re-encode', $asset->id);
        if ($slot === null) {
            $this->beginCapacityWait();
            $service->queueForcedVideoEncode($asset, new self([
                'assetId' => $this->assetId,
                'queueTtrSeconds' => $this->queueTtrSeconds,
                'capacityWaitStartedAt' => $this->capacityWaitStartedAt,
            ]), max(1, (int)$settings->encodingConcurrencyRetryDelaySeconds));
            return;
        }
        try {
            $this->setProgress($queue, 0.1, Craft::t('transcoder', 'Re-encoding video'));
            $service->withLocalVideoSource($asset, function(?Throwable $error) use ($service, $asset): void {
                if ($error) {
                    throw new RuntimeException('Could not read the original video.', 0, $error);
                }
                $service->replaceEncodedVideo($asset, $this->getExecutionDeadline($this->queueTtrSeconds));
            });
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Video replaced'));
        } finally {
            $slot->release();
        }
    }

    protected function onCapacityWaitExpired(string $message): void
    {
        // Keep playback status intact. The queue records the failure.
        Craft::warning($message, __METHOD__);
    }

    protected function defaultDescription(): string
    {
        return Craft::t('transcoder', 'Re-encoding video asset #{id}', ['id' => $this->assetId]);
    }
}
