<?php
/**
 * Transcoder plugin for Craft CMS
 *
 * Transcode videos to various formats, and provide thumbnails of the video
 *
 * @link      https://nystudio107.com
 * @copyright Copyright (c) 2017 nystudio107
 */

namespace nystudio107\transcoder\jobs;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\queue\BaseJob;
use nystudio107\transcoder\Transcoder;
use RuntimeException;

/**
 * Queue job that inspects a newly uploaded media asset and queues missing work.
 */
class InspectMediaAsset extends BaseJob
{
    /**
     * @var int|null
     */
    public ?int $assetId = null;

    /** Explicit editor recovery is independent of automatic-upload settings. */
    public bool $recoverMissingVideoOutputs = false;

    /**
     * @var string|null Ignored compatibility field for jobs serialized by 4.4.41.
     */
    public ?string $sourceGeneration = null;

    /**
     * @var int Current attempt number, starting at 1.
     */
    public int $attempt = 1;

    /**
     * @var int Number of retries after the initial inspection.
     */
    public int $maxRetries = 5;

    /**
     * @var int Seconds to wait before retrying source inspection.
     */
    public int $retryDelaySeconds = 10;

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        if (!$this->assetId) {
            throw new RuntimeException(Craft::t('transcoder', 'Media inspection job is missing an asset ID'));
        }

        $asset = Asset::find()->id($this->assetId)->siteId('*')->unique()->one();
        if (!$asset instanceof Asset) {
            // Inspect the element row only on a miss: an in-flight upload and a
            // trashed asset both disappear from normal Craft element queries.
            $row = (new Query())->select(['type', 'dateDeleted', 'draftId', 'revisionId'])
                ->from(Table::ELEMENTS)->where(['id' => $this->assetId])->one();
            $reason = match (true) {
                !$row => 'no element row visible to the worker',
                $row['dateDeleted'] !== null => 'element is trashed',
                $row['draftId'] !== null => 'element is a draft',
                $row['revisionId'] !== null => 'element is a revision',
                default => null,
            };
            if (!$this->recoverMissingVideoOutputs && $reason !== null
                && ($row || $this->attempt > max(0, $this->maxRetries))) {
                $message = "Skipping automatic inspection for asset #{$this->assetId}: $reason.";
                Craft::warning($message, __METHOD__);
                $this->setProgress($queue, 1, $message);
                return;
            }
            $this->retryLater($queue, "Asset #{$this->assetId}: " . ($reason ?? "element exists ({$row['type']}) but no eligible asset was found on any site"));
            return;
        }

        $transcode = Transcoder::$plugin->transcode;
        if ($this->recoverMissingVideoOutputs) {
            $settings = Transcoder::$plugin->getSettings();
            if (!$transcode->isRuntimeEncodingEnabled() || (!$settings->enableVideoEncoding && !$settings->enableVideoPosters)) {
                $this->setProgress($queue, 1, Craft::t('transcoder', 'Video recovery disabled'));
                return;
            }
        }
        if ($this->recoverMissingVideoOutputs
            ? !$transcode->isVideoAsset($asset)
            : !$transcode->isQueueableMediaAsset($asset)) {
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Asset does not require automatic transcoding'));
            return;
        }

        $this->setProgress($queue, 0.1, Craft::t('transcoder', 'Inspecting uploaded media asset'));

        if (Transcoder::$plugin->transcode->isTemporaryUploadAsset($asset)) {
            $this->retryLater($queue, Craft::t('transcoder', 'Asset #{id} is still in temporary upload storage', [
                'id' => $asset->id,
            ]));
            return;
        }

        if (!Transcoder::$plugin->transcode->isAssetOriginalAvailable($asset)) {
            $this->retryLater($queue, Craft::t('transcoder', 'Original source for asset #{id} is not reachable yet', [
                'id' => $asset->id,
            ]));
            return;
        }

        $settings = Transcoder::$plugin->getSettings();
        $folderPath = trim(str_replace('\\', '/', (string)($asset->folderPath ?? '')), '/');
        if ($settings->createSubfolders && $folderPath === '') {
            if ($this->attempt <= max(0, $this->maxRetries)) {
                $this->retryLater($queue, Craft::t('transcoder', 'Asset #{id} has not reached its final upload folder yet', [
                    'id' => $asset->id,
                ]));
                return;
            }

            Craft::warning(
                Craft::t(
                    'transcoder',
                    'Asset #{id} still has no output subfolder after {attempts} attempts; using the media-specific base directory',
                    [
                        'id' => $asset->id,
                        'attempts' => max(0, $this->maxRetries) + 1,
                    ]
                ),
                __METHOD__
            );
        }

        $this->setProgress($queue, 0.5, Craft::t('transcoder', 'Checking existing Transcoder output'));
        $statuses = $this->recoverMissingVideoOutputs
            ? ['video' => $transcode->queueVideoEncode(
                $asset,
                $settings['autoEncodeVideoOptions'] ?? [],
                $settings['autoEncodeEncodingOptions'] ?? [],
                null,
                false,
                max(0, (int)$settings->videoQueueDelaySeconds),
                true
            )]
            : $transcode->queueMediaForAsset($asset);

        foreach ($statuses as $mediaType => $status) {
            Craft::info(
                Craft::t(
                    'transcoder',
                    'Inspected {mediaType} asset {id}: {status}',
                    [
                        'mediaType' => $mediaType,
                        'id' => $asset->id,
                        'status' => $status['status'] ?? 'unknown',
                    ]
                ),
                __METHOD__
            );
        }

        $this->setProgress($queue, 1, Craft::t('transcoder', 'Media inspection complete'));
    }

    /**
     * Queue another bounded inspection attempt, or fail visibly when exhausted.
     *
     * @param mixed $queue
     * @param string $reason
     * @return void
     */
    protected function retryLater(mixed $queue, string $reason): void
    {
        $maxRetries = max(0, $this->maxRetries);
        if ($this->attempt > $maxRetries) {
            throw new RuntimeException(Craft::t(
                'transcoder',
                'Media inspection for asset #{id} stopped after {attempts} attempts: {reason}',
                [
                    'id' => $this->assetId,
                    'attempts' => $maxRetries + 1,
                    'reason' => $reason,
                ]
            ));
        }

        $delay = max(0, $this->retryDelaySeconds);
        $nextAttempt = $this->attempt + 1;
        $totalAttempts = $maxRetries + 1;
        $message = Craft::t(
            'transcoder',
            'Retrying media inspection attempt {attempt} of {total} in {seconds}s: {reason}',
            [
                'attempt' => $nextAttempt,
                'total' => $totalAttempts,
                'seconds' => $delay,
                'reason' => $reason,
            ]
        );

        Craft::$app->getQueue()->delay($delay)->push(new self([
            'assetId' => $this->assetId,
            'attempt' => $nextAttempt,
            'maxRetries' => $maxRetries,
            'retryDelaySeconds' => $delay,
            'recoverMissingVideoOutputs' => $this->recoverMissingVideoOutputs,
        ]));

        Craft::warning($message, __METHOD__);
        $this->setProgress($queue, 1, $message);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        $description = Craft::t('transcoder', $this->recoverMissingVideoOutputs
            ? 'Checking missing video/posters for asset #{id}'
            : 'Inspecting media asset #{id}', [
            'id' => $this->assetId ?? 'unknown',
        ]);

        if ($this->attempt > 1) {
            $description .= ' (attempt ' . $this->attempt . ')';
        }

        return $description;
    }
}
