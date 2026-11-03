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
use craft\elements\Asset;
use craft\helpers\StringHelper;
use craft\queue\BaseJob;
use nystudio107\transcoder\Transcoder;
use Throwable;

/**
 * Queue job that starts a video encode and records queue-aware status metadata.
 */
class EncodeVideo extends BaseJob
{
    use CapacityWaitTrait;

    private const POLL_INTERVAL_SECONDS = 2;
    private const QUEUE_TIMEOUT_GRACE_SECONDS = 5;

    /**
     * @var int|null
     */
    public ?int $assetId = null;

    /**
     * @var string|null Ignored compatibility field for jobs serialized by 4.4.41.
     */
    public ?string $sourceGeneration = null;

    /**
     * @var string|null
     */
    public ?string $ownerTitle = null;

    /**
     * @var array
     */
    public array $videoOptions = [];

    /**
     * @var array
     */
    public array $encodingOptions = [];

    /**
     * @var int Seconds Craft should reserve for this queue job.
     */
    public int $queueTtrSeconds = 1800;

    /**
     * @var int Current attempt number, starting at 1.
     */
    public int $attempt = 1;

    /**
     * @var int Number of retries after the initial attempt fails.
     */
    public int $maxRetries = 2;

    /**
     * @var int Seconds to wait before queueing the next attempt.
     */
    public int $retryDelaySeconds = 120;

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        $asset = Asset::find()->id($this->assetId)->siteId('*')->unique()->one();

        if (!$asset instanceof Asset) {
            Craft::error('Transcoder queue job could not find asset ID: ' . $this->assetId, __METHOD__);
            return;
        }

        if (Transcoder::$plugin->transcode->isTemporaryUploadAsset($asset)) {
            Craft::info('Transcoder video queue job skipped temporary upload asset ID: ' . $this->assetId, __METHOD__);
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Temporary upload skipped'));
            return;
        }

        $slot = null;
        $settings = Transcoder::$plugin->getSettings();
        if (Transcoder::$plugin->transcode->isRuntimeEncodingEnabled() && $settings->enableVideoEncoding) {
            $slot = Transcoder::$plugin->encodingConcurrency->acquire(
                'video',
                (int)$settings->videoMaxConcurrentJobs,
                'video encode',
                $asset->id
            );
            if ($slot === null) {
                $this->deferForCapacity($queue, $asset);
                return;
            }
        }

        try {
            Transcoder::$plugin->transcode->withLocalVideoSource($asset, function(?Throwable $sourceError) use ($queue, $asset): void {
                $this->executeWithSource($queue, $asset, $sourceError);
            });
        } finally {
            $slot?->release();
        }
    }

    /**
     * Return this encode to the queue without consuming a failure attempt.
     */
    protected function deferForCapacity(mixed $queue, Asset $asset): void
    {
        $this->beginCapacityWait();
        $settings = Transcoder::$plugin->getSettings();
        $delay = max(1, (int)$settings->encodingConcurrencyRetryDelaySeconds);
        $queueTtrSeconds = max(1, $this->queueTtrSeconds);
        $status = Transcoder::$plugin->transcode->getVideoStatusData($asset, $this->videoOptions, $this->encodingOptions);
        $jobId = Craft::$app->getQueue()->ttr($queueTtrSeconds)->delay($delay)->push(new self([
            'assetId' => $asset->id,
            'ownerTitle' => $this->ownerTitle,
            'videoOptions' => $this->videoOptions,
            'encodingOptions' => $this->encodingOptions,
            'queueTtrSeconds' => $queueTtrSeconds,
            'attempt' => $this->attempt,
            'maxRetries' => $this->maxRetries,
            'retryDelaySeconds' => $this->retryDelaySeconds,
            'capacityWaitStartedAt' => $this->capacityWaitStartedAt,
        ]));
        $message = Craft::t('transcoder', 'Waiting for an available video encoding slot; retrying in {seconds}s', [
            'seconds' => $delay,
        ]);

        $this->recordCapacityDeferral($jobId, function() use ($queue, $asset, $status, $jobId, $queueTtrSeconds, $message, $delay): void {
            Transcoder::$plugin->transcode->writeVideoStatus(
                $asset,
                $this->videoOptions,
                array_merge($status, [
                    'status' => 'queued',
                    'url' => '',
                    'progress' => 0,
                    'jobId' => $jobId,
                    'queueTtrSeconds' => $queueTtrSeconds,
                    'info' => $message,
                    'capacityDelay' => $delay,
                    'capacityWaitStartedAt' => $this->capacityWaitStartedAt,
                ]),
                $this->encodingOptions
            );
            $this->setProgress($queue, 1, $message);
        });
        Craft::info('Transcoder deferred video encode for asset #' . $asset->id . ': ' . $message, __METHOD__);
    }

    /**
     * Execute with a directly reachable source or a temporary Craft-managed copy.
     */
    private function executeWithSource(mixed $queue, Asset $asset, ?Throwable $sourceError): void
    {
        if (!Transcoder::$plugin->transcode->isRuntimeEncodingEnabled()) {
            Transcoder::$plugin->transcode->writeVideoStatus(
                $asset,
                $this->videoOptions,
                [
                    'status' => 'disabled',
                    'url' => '',
                    'progress' => 0,
                ],
                $this->encodingOptions
            );
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Encoding disabled'));
            return;
        }

        try {
            if ($sourceError !== null) {
                throw new \RuntimeException(
                    Craft::t('transcoder', 'Original video source is not reachable yet'),
                    0,
                    $sourceError
                );
            }

            $settings = Transcoder::$plugin->getSettings();

            if ($settings->enableVideoEncoding) {
                if (!Transcoder::$plugin->transcode->isAssetOriginalAvailable($asset)) {
                    throw new \RuntimeException(Craft::t('transcoder', 'Original video source is not reachable yet'));
                }

                $this->setProgress($queue, 0, Craft::t('transcoder', 'Starting video encode'));
                Transcoder::$plugin->transcode->writeVideoStatus(
                    $asset,
                    $this->videoOptions,
                    [
                        'status' => 'encoding',
                        'url' => '',
                        'progress' => 0,
                        'queueTtrSeconds' => $this->queueTtrSeconds,
                        'info' => 'Encoding started',
                    ],
                    $this->encodingOptions
                );

                $response = Transcoder::$plugin->transcode->getVideoUrl($asset, $this->videoOptions, true, $this->encodingOptions);
                $status = json_decode($response, true);

                if (is_array($status) && Transcoder::$plugin->transcode->isOriginalVideoMissingStatus($status)) {
                    throw new \RuntimeException($this->formatErrorMessage($status));
                }

                if (is_array($status)) {
                    Transcoder::$plugin->transcode->writeVideoStatus(
                        $asset,
                        $this->videoOptions,
                        $status,
                        $this->encodingOptions
                    );
                }

                $this->waitForVideoEncode($queue, $asset, is_array($status) ? $status : []);
            }

            $this->setProgress($queue, 1, Craft::t('transcoder', 'Video encode complete'));
        } catch (Throwable $e) {
            Craft::error($e->getMessage(), __METHOD__);
            if (Transcoder::$plugin->getSettings()->enableVideoEncoding) {
                $status = [
                    'status' => 'error',
                    'url' => '',
                    'error' => $e->getMessage(),
                    'queueTtrSeconds' => $this->queueTtrSeconds,
                    'attempt' => $this->attempt,
                    'maxRetries' => $this->maxRetries,
                ];
                try {
                    $currentStatus = Transcoder::$plugin->transcode->getVideoStatusData($asset, $this->videoOptions, $this->encodingOptions);
                    if (($currentStatus['status'] ?? null) === 'error') {
                        $status = array_merge($currentStatus, $status);
                    }
                } catch (Throwable) {
                }

                if ($this->retryLater($queue, $asset, $status, $e)) {
                    return;
                }

                Transcoder::$plugin->transcode->writeVideoStatus(
                    $asset,
                    $this->videoOptions,
                    $status,
                    $this->encodingOptions
                );
            }

            throw $e;
        }
    }

    /**
     * Keep the queue job alive while the background ffmpeg process runs.
     *
     * @param mixed $queue
     * @param Asset $asset
     * @param array $initialStatus
     * @return void
     */
    protected function waitForVideoEncode(mixed $queue, Asset $asset, array $initialStatus): void
    {
        if (($initialStatus['status'] ?? null) === 'ok') {
            if (!Transcoder::$plugin->transcode->isVideoStatusCurrentForAsset($asset, $this->videoOptions, $initialStatus)) {
                throw new \RuntimeException(Craft::t('transcoder', 'Asset filename changed during encoding; retrying with the current source filename'));
            }
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Video encode complete'));
            return;
        }

        if (($initialStatus['status'] ?? null) === 'error') {
            throw new \RuntimeException($this->formatErrorMessage($initialStatus));
        }

        $timeoutSeconds = max(1, $this->queueTtrSeconds - self::QUEUE_TIMEOUT_GRACE_SECONDS);
        $deadline = time() + $timeoutSeconds;
        while (time() < $deadline) {
            $status = Transcoder::$plugin->transcode->getVideoStatusData($asset, $this->videoOptions, $this->encodingOptions);
            $state = $status['status'] ?? 'unknown';
            $rawProgress = $status['progress'] ?? 0;
            $progress = is_numeric($rawProgress) ? (int)$rawProgress : 0;

            if ($state === 'ok') {
                if (!Transcoder::$plugin->transcode->isVideoStatusCurrentForAsset($asset, $this->videoOptions, $status)) {
                    throw new \RuntimeException(Craft::t('transcoder', 'Asset filename changed during encoding; retrying with the current source filename'));
                }
                $this->setProgress($queue, 1, Craft::t('transcoder', 'Video encode complete'));
                return;
            }

            if ($state === 'error') {
                throw new \RuntimeException($this->formatErrorMessage($status));
            }

            Transcoder::$plugin->transcode->writeVideoStatus($asset, $this->videoOptions, $status, $this->encodingOptions);
            $this->setProgress(
                $queue,
                min(0.98, max(0, $progress / 100)),
                Craft::t('transcoder', 'Encoding video: {progress}%', ['progress' => $progress])
            );

            sleep(self::POLL_INTERVAL_SECONDS);
        }

        throw new \RuntimeException(Craft::t('transcoder', 'Video encoding timed out after {seconds} seconds', [
            'seconds' => $timeoutSeconds,
        ]));
    }

    /**
     * Queue the next encode attempt when the failure looks transient.
     *
     * @param mixed $queue
     * @param Asset $asset
     * @param array $status
     * @param Throwable $e
     * @return bool
     */
    protected function retryLater(mixed $queue, Asset $asset, array $status, Throwable $e): bool
    {
        $maxRetries = max(0, $this->maxRetries);
        if ($this->attempt > $maxRetries || !$this->shouldRetry($e, $status)) {
            return false;
        }

        $delay = max(0, $this->retryDelaySeconds);
        $nextAttempt = $this->attempt + 1;
        $totalAttempts = $maxRetries + 1;
        $message = Craft::t('transcoder', 'Retrying video encode attempt {attempt} of {total} in {seconds}s', [
            'attempt' => $nextAttempt,
            'total' => $totalAttempts,
            'seconds' => $delay,
        ]);

        $queueTtrSeconds = max(1, $this->queueTtrSeconds);
        $jobId = Craft::$app->getQueue()->ttr($queueTtrSeconds)->delay($delay)->push(new self([
            'assetId' => $asset->id,
            'ownerTitle' => $this->ownerTitle,
            'videoOptions' => $this->videoOptions,
            'encodingOptions' => $this->encodingOptions,
            'queueTtrSeconds' => $queueTtrSeconds,
            'attempt' => $nextAttempt,
            'maxRetries' => $maxRetries,
            'retryDelaySeconds' => $delay,
        ]));

        Craft::warning($message . ': ' . $e->getMessage(), __METHOD__);
        Transcoder::$plugin->transcode->writeVideoStatus(
            $asset,
            $this->videoOptions,
            array_merge($status, [
                'status' => 'queued',
                'url' => '',
                'progress' => 0,
                'jobId' => $jobId,
                'info' => $message,
                'error' => '',
                'retryLastError' => $status['error'] ?? $e->getMessage(),
                'retryAttempt' => $nextAttempt,
                'retryTotalAttempts' => $totalAttempts,
                'retryDelaySeconds' => $delay,
                'queueTtrSeconds' => $queueTtrSeconds,
            ]),
            $this->encodingOptions
        );
        $this->setProgress($queue, 1, $message);

        return true;
    }

    /**
     * Only retry likely transient ffmpeg/process failures.
     *
     * @param Throwable $e
     * @param array $status
     * @return bool
     */
    protected function shouldRetry(Throwable $e, array $status): bool
    {
        $message = strtolower($e->getMessage() . ' ' . $this->formatErrorMessage($status));
        $retryableNeedles = [
            'process crashed',
            'ffmpeg error',
            'timed out',
            'timeout',
            'invalid output file',
            'suspicious output file',
            'no encoded output file',
            'ffmpeg log contains errors',
            'original video source is not reachable yet',
            'original video not found',
            'asset filename changed during encoding',
        ];

        foreach ($retryableNeedles as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Format a queue-visible error message with ffmpeg debug details.
     *
     * @param array $status
     * @return string
     */
    protected function formatErrorMessage(array $status): string
    {
        $message = $status['error'] ?? Craft::t('transcoder', 'Video encoding failed');

        if (!empty($status['source'])) {
            $message .= "\n\nSource:\n" . $status['source'];
        }

        if (isset($status['fileSize'])) {
            $message .= "\n\nOutput file size:\n" . $status['fileSize'] . ' bytes';
        }

        if (!empty($status['ffmpegCommand'])) {
            $message .= "\n\nFFmpeg command:\n" . $status['ffmpegCommand'];
        }

        if (!empty($status['ffmpegLog'])) {
            $message .= "\n\nFFmpeg log:\n" . $status['ffmpegLog'];
        }

        return $message;
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        $description = 'Encoding video asset #' . ($this->assetId ?? 'unknown');
        $ownerTitle = trim((string)$this->ownerTitle);

        if ($ownerTitle !== '') {
            $description .= ' - ' . StringHelper::truncate($ownerTitle, 25);
        }

        if ($this->attempt > 1) {
            $description .= ' (attempt ' . $this->attempt . ')';
        }

        return $description;
    }
}
