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
use craft\queue\BaseJob;
use nystudio107\transcoder\errors\RetryableEncodingException;
use nystudio107\transcoder\Transcoder;
use Throwable;

/**
 * Queue job that starts GIF encoding and records queue-aware status metadata.
 */
class EncodeGif extends BaseJob
{
    use CapacityWaitTrait;

    private const POLL_INTERVAL_SECONDS = 2;

    /**
     * @var int|null
     */
    public ?int $assetId = null;

    /**
     * @var array
     */
    public array $gifOptions = [];

    /**
     * @var int Seconds Craft should reserve for this queue job; ffmpeg is stopped before it expires.
     */
    public int $queueTtrSeconds = 3600;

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
        $this->startExecutionClock();
        $asset = Asset::find()->id($this->assetId)->siteId('*')->unique()->one();

        if (!$asset instanceof Asset) {
            Craft::error('Transcoder queue job could not find GIF asset ID: ' . $this->assetId, __METHOD__);
            return;
        }

        if (Transcoder::$plugin->transcode->isTemporaryUploadAsset($asset)) {
            Craft::info('Transcoder GIF queue job skipped temporary upload asset ID: ' . $this->assetId, __METHOD__);
            $this->setProgress($queue, 1, Craft::t('transcoder', 'Temporary upload skipped'));
            return;
        }

        $settings = Transcoder::$plugin->getSettings();
        if (!Transcoder::$plugin->transcode->isRuntimeEncodingEnabled() || !$settings->enableGifEncoding) {
            $this->markDisabled($queue, $asset);
            return;
        }

        $slot = Transcoder::$plugin->encodingConcurrency->acquire(
            'gif',
            (int)$settings->gifMaxConcurrentJobs,
            'GIF encode',
            $asset->id
        );
        if ($slot === null) {
            $this->deferForCapacity($queue, $asset);
            return;
        }

        try {
            if (!Transcoder::$plugin->transcode->isAssetOriginalAvailable($asset)) {
                throw new RetryableEncodingException(Craft::t('transcoder', 'Original GIF source is not reachable yet'));
            }

            $this->setProgress($queue, 0, Craft::t('transcoder', 'Starting GIF encode'));
            Transcoder::$plugin->transcode->writeGifStatus(
                $asset,
                $this->gifOptions,
                [
                    'status' => 'encoding',
                    'url' => '',
                    'progress' => 0,
                    'info' => 'GIF encoding started',
                ]
            );

            $response = Transcoder::$plugin->transcode->startQueuedGifEncode($asset, $this->gifOptions);
            $status = json_decode($response, true);

            if (is_array($status) && Transcoder::$plugin->transcode->isOriginalGifMissingStatus($status)) {
                throw new \RuntimeException($this->formatErrorMessage($status));
            }

            if (is_array($status)) {
                Transcoder::$plugin->transcode->writeGifStatus($asset, $this->gifOptions, $status);
            }

            if ($this->waitForGifEncode($queue, $asset, is_array($status) ? $status : [])) {
                $this->setProgress($queue, 1, Craft::t('transcoder', 'GIF encode complete'));
            }
        } catch (Throwable $e) {
            Craft::error($e->getMessage(), __METHOD__);
            // Never leave ffmpeg running once this job gives up its slot.
            try {
                Transcoder::$plugin->transcode->terminateGifEncode($asset, $this->gifOptions);
            } catch (Throwable $terminateError) {
                Craft::warning('Transcoder could not stop ffmpeg for GIF asset #' . $asset->id . ': ' . $terminateError->getMessage(), __METHOD__);
            }
            $status = [
                'status' => 'error',
                'url' => '',
                'error' => $e->getMessage(),
            ];
            try {
                $currentStatus = Transcoder::$plugin->transcode->getGifStatusData($asset, $this->gifOptions);
                if (($currentStatus['status'] ?? null) === 'error') {
                    $status = array_merge($currentStatus, $status);
                }
            } catch (Throwable) {
            }

            if ($this->retryLater($queue, $asset, $status, $e)) {
                return;
            }

            Transcoder::$plugin->transcode->writeGifStatus(
                $asset,
                $this->gifOptions,
                $status
            );

            throw $e;
        } finally {
            $slot->release();
        }
    }

    /**
     * Return this GIF encode to the queue without consuming a failure attempt.
     */
    protected function deferForCapacity(mixed $queue, Asset $asset): void
    {
        $this->beginCapacityWait();
        $settings = Transcoder::$plugin->getSettings();
        $delay = max(1, (int)$settings->encodingConcurrencyRetryDelaySeconds);
        $status = Transcoder::$plugin->transcode->getGifStatusData($asset, $this->gifOptions);
        $jobId = $this->pushCapacityReplacement(new self([
            'assetId' => $asset->id,
            'gifOptions' => $this->gifOptions,
            'queueTtrSeconds' => $this->queueTtrSeconds,
            'attempt' => $this->attempt,
            'maxRetries' => $this->maxRetries,
            'retryDelaySeconds' => $this->retryDelaySeconds,
            'capacityWaitStartedAt' => $this->capacityWaitStartedAt,
        ]), $delay, $this->queueTtrSeconds);
        $message = Craft::t('transcoder', 'Waiting for an available GIF encoding slot; retrying in {seconds}s', [
            'seconds' => $delay,
        ]);
        $this->recordCapacityDeferral($jobId, function() use ($queue, $asset, $status, $jobId, $message, $delay): void {
            Transcoder::$plugin->transcode->writeGifStatus(
                $asset,
                $this->gifOptions,
                array_merge($status, [
                    'status' => 'queued',
                    'url' => '',
                    'progress' => 0,
                    'jobId' => $jobId,
                    'info' => $message,
                    'capacityDelay' => $delay,
                    'capacityWaitStartedAt' => $this->capacityWaitStartedAt,
                ])
            );
            $this->setProgress($queue, 1, $message);
        });
        Craft::info('Transcoder deferred GIF encode for asset #' . $asset->id . ': ' . $message, __METHOD__);
    }

    /**
     * @inheritdoc
     */
    protected function onCapacityWaitExpired(string $message): void
    {
        $asset = Asset::find()->id($this->assetId)->one();
        if (!$asset instanceof Asset) {
            return;
        }

        Transcoder::$plugin->transcode->writeGifStatus($asset, $this->gifOptions, [
            'status' => 'error',
            'url' => '',
            'progress' => 0,
            'error' => $message,
        ]);
    }

    /**
     * Record that encoding is switched off and finish without error.
     */
    private function markDisabled(mixed $queue, Asset $asset): void
    {
        Transcoder::$plugin->transcode->writeGifStatus(
            $asset,
            $this->gifOptions,
            [
                'status' => 'disabled',
                'url' => '',
                'progress' => 0,
            ]
        );
        $this->setProgress($queue, 1, Craft::t('transcoder', 'Encoding disabled'));
    }

    /**
     * Keep the queue job alive while the background ffmpeg process runs.
     *
     * @param mixed $queue
     * @param Asset $asset
     * @param array $initialStatus
     * @return bool true when the encode completed, false when encoding was disabled
     */
    protected function waitForGifEncode(mixed $queue, Asset $asset, array $initialStatus): bool
    {
        if (($initialStatus['status'] ?? null) === 'ok') {
            $this->setProgress($queue, 1, Craft::t('transcoder', 'GIF encode complete'));
            return true;
        }

        if (($initialStatus['status'] ?? null) === 'error') {
            throw new \RuntimeException($this->formatErrorMessage($initialStatus));
        }

        $deadline = $this->getExecutionDeadline($this->queueTtrSeconds);
        while (time() < $deadline) {
            $status = Transcoder::$plugin->transcode->getGifStatusData($asset, $this->gifOptions);
            $state = $status['status'] ?? 'unknown';
            $rawProgress = $status['progress'] ?? 0;
            $progress = is_numeric($rawProgress) ? (int)$rawProgress : 0;

            if ($state === 'ok') {
                $this->setProgress($queue, 1, Craft::t('transcoder', 'GIF encode complete'));
                return true;
            }

            if ($state === 'error') {
                throw new \RuntimeException($this->formatErrorMessage($status));
            }

            if ($state === 'disabled') {
                Transcoder::$plugin->transcode->terminateGifEncode($asset, $this->gifOptions);
                $this->markDisabled($queue, $asset);
                return false;
            }

            if (!in_array($state, ['encoding', 'queued'], true)) {
                // `pending`/`unknown`: ffmpeg is no longer tracked for this output.
                throw new RetryableEncodingException(Craft::t('transcoder', 'GIF encoding process crashed (status {status})', [
                    'status' => $state,
                ]));
            }

            Transcoder::$plugin->transcode->writeGifStatus($asset, $this->gifOptions, $status);
            $this->setProgress(
                $queue,
                min(0.98, max(0, $progress / 100)),
                Craft::t('transcoder', 'Encoding GIF: {progress}%', ['progress' => $progress])
            );

            sleep(self::POLL_INTERVAL_SECONDS);
        }

        // Stop ffmpeg before the worker's TTR hard-kills this job.
        Transcoder::$plugin->transcode->terminateGifEncode($asset, $this->gifOptions);

        throw new RetryableEncodingException(Craft::t('transcoder', 'GIF encoding timed out'));
    }

    /**
     * Queue the next GIF encode attempt when the failure looks transient.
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
        $message = Craft::t('transcoder', 'Retrying GIF encode attempt {attempt} of {total} in {seconds}s', [
            'attempt' => $nextAttempt,
            'total' => $totalAttempts,
            'seconds' => $delay,
        ]);

        $queuedJob = new self([
            'assetId' => $asset->id,
            'gifOptions' => $this->gifOptions,
            'queueTtrSeconds' => $this->queueTtrSeconds,
            'attempt' => $nextAttempt,
            'maxRetries' => $maxRetries,
            'retryDelaySeconds' => $delay,
        ]);

        $jobId = Craft::$app->getQueue()
            ->ttr(max(1, $this->queueTtrSeconds))
            ->delay($delay)
            ->push($queuedJob);

        Craft::warning($message . ': ' . $e->getMessage(), __METHOD__);
        Transcoder::$plugin->transcode->writeGifStatus(
            $asset,
            $this->gifOptions,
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
            ])
        );
        $this->setProgress($queue, 1, $message);

        return true;
    }

    /**
     * Return whether a GIF failure should be retried.
     *
     * @param Throwable $e
     * @param array $status
     * @return bool
     */
    protected function shouldRetry(Throwable $e, array $status): bool
    {
        if ($e instanceof RetryableEncodingException) {
            return true;
        }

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
            'original gif source is not reachable yet',
            'original gif not found',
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
        $message = $status['error'] ?? Craft::t('transcoder', 'GIF encoding failed');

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
        $description = 'Encoding GIF asset #' . ($this->assetId ?? 'unknown');

        if ($this->attempt > 1) {
            $description .= ' (attempt ' . $this->attempt . ')';
        }

        return $description;
    }
}
