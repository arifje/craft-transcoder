<?php
/**
 * Transcoder plugin for Craft CMS
 *
 * Transcode videos to various formats, and provide thumbnails of the video
 *
 * @link      https://nystudio107.com
 * @copyright Copyright (c) 2017 nystudio107
 */

namespace nystudio107\transcoder\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\LocalFsInterface;
use craft\base\NestedElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\db\ElementQueryInterface;
use craft\events\DefineAssetThumbUrlEvent;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\Json as JsonHelper;
use craft\helpers\UrlHelper;
use mikehaertl\shellcommand\Command as ShellCommand;
use nystudio107\transcoder\events\TranscoderQueueEvent;
use nystudio107\transcoder\jobs\EncodeGif;
use nystudio107\transcoder\jobs\EncodeVideo;
use nystudio107\transcoder\jobs\GenerateVideoPosters;
use nystudio107\transcoder\jobs\InspectMediaAsset;
use nystudio107\transcoder\jobs\RefreshVideoAsset;
use nystudio107\transcoder\jobs\ReencodeVideo;
use nystudio107\transcoder\models\Settings;
use nystudio107\transcoder\Transcoder;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\validators\UrlValidator;

use function count;
use function function_exists;
use function in_array;
use function is_bool;
use function is_iterable;

/**
 * @author    nystudio107
 * @package   Transcode
 * @since     1.0.0
 */
class Transcode extends Component
{
	// Constants
	// =========================================================================

	public const EVENT_BEFORE_QUEUE_VIDEO = 'beforeQueueVideo';

	public const EVENT_BEFORE_QUEUE_GIF = 'beforeQueueGif';

	protected const MIN_VALID_VIDEO_FILE_SIZE = 16384;

	protected const REMOTE_FILE_EXISTS_TIMEOUT_SECONDS = 1;

	// Seconds without ffmpeg progress output before an encode is treated as stalled
	protected const ENCODE_STALL_SECONDS = 120;

	// Inactive, non-completed status files older than this are pruned
	protected const STATUS_RETENTION_SECONDS = 30 * 86400;

	// Roughly one in this many status writes triggers a prune pass
	protected const STATUS_PRUNE_CHANCE = 500;

	// Leave room for the atomic publish suffix: ".part-" plus 16 hex characters.
	protected const GENERATED_FILENAME_MAX_BYTES = 233;

	/** @var array<string, Asset> */
	private array $resolvedVideoAssetInputs = [];

	/** @var array<int, string> */
	private array $videoSourcePathOverrides = [];

	/**
	 * @var bool Whether ffmpeg may be started directly for Asset sources. Only
	 * queue jobs, which hold a concurrency slot, set this.
	 */
	private bool $directEncodeAllowed = false;

	/** @var array<int, bool> */
	private array $assetExistsCache = [];

	// Suffixes to add to the generated filename params
	protected const SUFFIX_MAP = [
		'videoFrameRate' => 'fps',
		'videoBitRate' => 'bps',
		'audioBitRate' => 'bps',
		'audioChannels' => 'c',
		'height' => 'h',
		'width' => 'w',
		'timeInSecs' => 's',
	];

	// Params that should be excluded from being part of the generated filename
	protected const EXCLUDE_PARAMS = [
		'videoEncoder',
		'audioEncoder',
		'fileSuffix',
		'sharpen',
		'synchronous',
		'stripMetadata',
		'preVideoFilters',
		'videoBitRate',
		'videoCodecOptions',
	];

	// Allowed value formats for caller-supplied media options
	protected const MEDIA_OPTION_PATTERNS = [
		'width' => '/^-?\d{1,5}$/',
		'height' => '/^-?\d{1,5}$/',
		'videoFrameRate' => '/^\d{1,4}(\.\d{1,4})?(\/\d{1,4})?$/',
		'videoBitRate' => '/^\d{1,9}(\.\d{1,3})?[kKmM]?$/',
		'audioBitRate' => '/^\d{1,9}(\.\d{1,3})?[kKmM]?$/',
		'audioSampleRate' => '/^\d{1,6}$/',
		'audioChannels' => '/^\d{1,2}$/',
		'timeInSecs' => '/^\d{1,6}(\.\d{1,3})?$/',
		'seekInSecs' => '/^\d{1,6}(\.\d{1,3})?$/',
		'aspectRatio' => '/^(none|crop|letterbox)$/',
		'letterboxColor' => '/^[#A-Za-z0-9@.]{1,32}$/',
		'fileSuffix' => '/^[A-Za-z0-9_.\-]{0,16}$/',
	];

	// Status fields that may be returned to anonymous clients and GraphQL tokens
	public const PUBLIC_STATUS_FIELDS = [
		'status', 'url', 'progress', 'filename', 'jobId', 'key', 'updatedAt',
		'posterStatus', 'posterProgress', 'posterJobId', 'posterUrls',
	];

	protected const WATERMARK_POSITIONS = [
		'top-left',
		'top-center',
		'top-right',
		'center-left',
		'center',
		'center-right',
		'bottom-left',
		'bottom-center',
		'bottom-right',
	];

	// Mappings for getFileInfo() summary values
	protected const INFO_SUMMARY = [
		'format' => [
			'filename' => 'filename',
			'duration' => 'duration',
			'size' => 'size',
		],
		'audio' => [
			'codec_name' => 'audioEncoder',
			'bit_rate' => 'audioBitRate',
			'sample_rate' => 'audioSampleRate',
			'channels' => 'audioChannels',
		],
		'video' => [
			'codec_name' => 'videoEncoder',
			'bit_rate' => 'videoBitRate',
			'avg_frame_rate' => 'videoFrameRate',
			'height' => 'height',
			'width' => 'width',
		],
	];

	// Public Methods
	// =========================================================================

	/**
	 * Return whether runtime encoding is enabled from the CP Utility switch.
	 *
	 * @return bool
	 */
	public function isRuntimeEncodingEnabled(): bool
	{
		return Transcoder::$plugin->runtimeSettings->isEncodingEnabled();
	}

	/**
	 * Return whether this request is allowed to start new encode work.
	 *
	 * Empty `encodingServerNames` keeps the original behavior and allows every
	 * server. Console requests are allowed so queued jobs can run without a host.
	 *
	 * @return bool
	 */
	public function canStartEncodingFromCurrentRequest(): bool
	{
		$allowedServerNames = $this->getAllowedEncodingServerNames();
		if (empty($allowedServerNames)) {
			return true;
		}

		$request = Craft::$app->getRequest();
		if ($request->getIsConsoleRequest()) {
			return true;
		}

		$serverName = strtolower((string)$request->getServerName());
		if ($serverName === '') {
			return false;
		}

		foreach ($allowedServerNames as $allowedServerName) {
			if ($this->serverNameMatches($serverName, $allowedServerName)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stop active ffmpeg processes that Transcoder is tracking.
	 *
	 * @return int
	 */
	public function stopActiveEncodingProcesses(): int
	{
		$stopped = 0;
		$statusFiles = glob($this->getVideoStatusDirectory() . DIRECTORY_SEPARATOR . '*.json') ?: [];

		foreach ($statusFiles as $statusFile) {
			$status = JsonHelper::decodeIfJson((string)@file_get_contents($statusFile), true);
			if (!is_array($status)) {
				continue;
			}

			$lockFile = $status['lockFile'] ?? null;
			$progressFile = $status['progressFile'] ?? null;
			if (!$lockFile || !is_file($lockFile)) {
				continue;
			}

			$pid = trim((string)@file_get_contents($lockFile));
			if ($pid === '' || !ctype_digit($pid) || !$this->isProcessRunningFromLockFile($lockFile)) {
				$this->removeEncodeTempFiles($lockFile, $progressFile);
				continue;
			}

			if (!$this->isTranscoderProcess((int)$pid)) {
				$this->removeEncodeTempFiles($lockFile, $progressFile);
				continue;
			}

			exec('kill -TERM ' . $pid . ' 2>&1', $output, $exitCode);
			if ($exitCode === 0 || !$this->isProcessRunningFromLockFile($lockFile)) {
				$stopped++;
				$this->removeEncodeTempFiles($lockFile, $progressFile);
				$status['status'] = 'disabled';
				$status['url'] = '';
				$status['progress'] = 0;
				$status['error'] = Craft::t('transcoder', 'Encoding stopped by runtime switch.');
				if (!empty($status['key'])) {
					$this->writeVideoStatusByKey((string)$status['key'], $status);
				}
			}
		}

		return $stopped;
	}

	/**
	 * Returns a JSON-encoded status response for a transcoded video.
	 *
	 * @param string|Asset $filePath path to the original video -OR- an Asset
	 * @param array $videoOptions options for the video
	 * @param bool $generate whether the video should be encoded
	 * @param array $encodingOptions extra options recorded with queued encodes
	 *
	 * @return string
	 * @throws InvalidConfigException
	 */

	public function getVideoUrl(string|Asset $filePath, array $videoOptions, bool $generate = true, array $encodingOptions = []): string
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$settings = Transcoder::$plugin->getSettings();
		if (!$this->isRuntimeEncodingEnabled() || !$settings->enableVideoEncoding) {
			return JsonHelper::encode([
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			]);
		}

		// Outside a queue job, Asset encodes go through the queue so ffmpeg only
		// runs inside the configured concurrency slots.
		if ($generate && $filePath instanceof Asset && !$this->directEncodeAllowed && $this->isVideoAsset($filePath)) {
			return JsonHelper::encode($this->sanitizeVideoStatus(
				$this->queueVideoEncode($filePath, $videoOptions, $encodingOptions)
			));
		}

		$subfolder = $this->getSubfolderFromPath($filePath);

		// Environment check
		$isDev = App::env('CRAFT_ENVIRONMENT') === 'development';

		// --- Normalize input ---
		$canStartEncoding = $this->canStartEncodingFromCurrentRequest();
		$normalized = $this->normalizeFilePath($filePath);
		$originalExists = false;
		$filePathResolved = null;

		if (isset($normalized['url'])) {
			$filePathResolved = $normalized['url'];
			$originalExists = $canStartEncoding && $this->doesRemoteFileExist($filePathResolved);
		} elseif (isset($normalized['path'])) {
			$filePathResolved = $normalized['path'];
			$originalExists = file_exists($filePathResolved);
		}

		if ($isDev) {
			Craft::info("Normalized filePath: " . json_encode($normalized), __METHOD__);
			Craft::info("Resolved filePath: " . $filePathResolved, __METHOD__);
			Craft::info("Original exists? " . ($originalExists ? 'yes' : 'no'), __METHOD__);
		}

		// Destination path & URL
		$outputLocation = $this->getMediaOutputLocation('video', $subfolder);
		$destVideoPath = $outputLocation['path'];
		$urlBase = $outputLocation['url'];

		if ($isDev) {
			Craft::info("Destination path: $destVideoPath", __METHOD__);
			Craft::info("Base URL: $urlBase", __METHOD__);
		}

		$videoOptions = $this->coalesceOptions('defaultVideoOptions', $videoOptions);
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$videoOptions['videoEncoder']];
		$videoOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
		$videoOptions['autoCropVideoBlackBars'] = (bool)$settings->autoCropVideoBlackBars;

		$videoFilenameInput = $filePath instanceof Asset ? $filePath : ($filePathResolved ?? '');
		$destVideoFile = $this->getVideoEncodedFilename(
			$videoFilenameInput,
			$videoOptions
		);
		$videoFilenameCandidates = $this->getVideoFilenameCandidates(
			$filePath,
			$filePathResolved,
			$videoOptions,
			$destVideoFile
		);
		$destVideoFile = $this->getExistingVideoFilenameCandidate(
			$destVideoPath,
			$filePath,
			$filePathResolved,
			$videoOptions,
			$destVideoFile
		);
		$encodedFile   = $destVideoPath . $destVideoFile;
		$publicUrl     = $urlBase . '/' . $destVideoFile;

		$lockFile     = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destVideoFile . '.lock';
		$progressFile = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destVideoFile . '.progress';
		$outputInfo = [
			'source' => $filePathResolved,
			'originalExists' => $originalExists,
			'filename' => $destVideoFile,
			'encodedFile' => $encodedFile,
			'publicUrl' => $publicUrl,
			'lockFile' => $lockFile,
			'progressFile' => $progressFile,
			'filenameCandidates' => array_values(array_unique(array_merge([$destVideoFile], $videoFilenameCandidates))),
		];

		if ($isDev) {
			Craft::info("Lock file: $lockFile", __METHOD__);
			Craft::info("Progress file: $progressFile", __METHOD__);
		}

		if (!$canStartEncoding) {
			return JsonHelper::encode($this->sanitizeVideoStatus($this->getReadOnlyVideoStatus($outputInfo)));
		}

		$statusKey = $this->getVideoStatusKey($filePath, $videoOptions, $encodingOptions);

		// --- Case 1: encoded already exists (and finished) ---
		if (is_file($encodedFile) && filesize($encodedFile) > 0 && !is_file($lockFile)) {
			if ($isDev) {
				Craft::info("Encoded file already exists: $encodedFile", __METHOD__);
			}

			// Always cleanup stale lock/progress files
			@unlink($lockFile);
			@unlink($progressFile);

			if ($isDev) {
				Craft::info("Removed lock/progress files if present", __METHOD__);
			}

			$response = [
				'status' => 'ok',
				'url' => $publicUrl,
			];
			if (!$originalExists) {
				$response['warning'] = "Original video missing, serving encoded version";
			}
			return JsonHelper::encode($response);
		}

		$remoteOutputInfo = $this->findRemoteEncodedVideoOutputInfo($outputInfo);
		if ($remoteOutputInfo !== null) {
			if ($isDev) {
				Craft::info("Encoded video found via public URL: {$remoteOutputInfo['publicUrl']}", __METHOD__);
			}

			@unlink($remoteOutputInfo['lockFile']);
			@unlink($remoteOutputInfo['progressFile']);

			$response = [
				'status' => 'ok',
				'url' => $remoteOutputInfo['publicUrl'],
				'progress' => 100,
				'detectedBy' => 'publicUrl',
			];
			if (!$originalExists) {
				$response['warning'] = "Original video missing, serving encoded version";
			}
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($remoteOutputInfo), $response))
			);

			return JsonHelper::encode($response);
		}

		// --- Case 2: check for stalled/crashed encoding ---
		if (is_file($lockFile)) {
			$pid = trim((string) @file_get_contents($lockFile));

			if ($pid !== '' && ctype_digit($pid)) {
				// If process is dead → ffmpeg crashed
				if (!$this->isPidRunning((int)$pid)) {
					// Double-check if encoded file exists → maybe finished
					if (is_file($encodedFile) && filesize($encodedFile) > 0) {
						@unlink($lockFile);
						@unlink($progressFile);
						if ($isDev) {
							Craft::info("Encoding finished, cleaned up lock/progress files", __METHOD__);
						}
						return JsonHelper::encode([
							'status' => 'ok',
							'url' => $publicUrl,
						]);
					}

					$this->removeEncodeTempFiles($lockFile, $progressFile);
					Craft::error("Transcoder: ffmpeg process $pid died unexpectedly for $filePathResolved", __METHOD__);
					return JsonHelper::encode([
						'status' => 'error',
						'url' => '',
						'error' => 'Encoding failed due to a server error (process crashed, ffmpeg error)',
					]);
				}

				// Optional: detect stalled progress
				if (file_exists($progressFile)) {
					$lastUpdate = filemtime($progressFile);
					if ($lastUpdate && (time() - $lastUpdate > self::ENCODE_STALL_SECONDS)) {
						$this->terminateEncodeProcess($lockFile, $progressFile);
						Craft::error("Transcoder: ffmpeg stalled for $filePathResolved", __METHOD__);
						return JsonHelper::encode([
							'status' => 'error',
							'url' => '',
							'error' => 'Encoding stalled (no progress updates)',
						]);
					}
				}

				if ($isDev) {
					Craft::info("Status: encoding", __METHOD__);
				}

				return JsonHelper::encode([
					'status' => 'encoding',
					'url' => '',
					'info' => 'Encoding in progress',
				]);
			} else {
				if ($isDev) {
					Craft::info("Status: encoding (PID not yet available)", __METHOD__);
				}
				return JsonHelper::encode([
					'status' => 'encoding',
					'url' => '',
					'info' => 'Encoding in progress (PID not yet available)',
				]);
			}
		}

		$activeStatus = $this->findActiveVideoStatusForFilenames($videoFilenameCandidates, $statusKey);
		if (!empty($activeStatus)) {
			if ($originalExists && $this->isOriginalVideoSourceRetryStatus($activeStatus)) {
				Craft::info('Transcoder: ignoring queued source-retry status for ' . ($filePathResolved ?? 'unknown') . ' because the original source is now reachable.', __METHOD__);
			} else {
				return JsonHelper::encode($this->sanitizeVideoStatus($activeStatus));
			}
		}

		// --- Case 3: original missing, encoded missing ---
		if (!$originalExists) {
			$msg = "Transcoder: original video not found at " . ($filePathResolved ?? 'unknown');
			Craft::error($msg, __METHOD__);
			return JsonHelper::encode([
				'status' => 'error',
				'url' => '',
				'error' => $msg,
			]);
		}

		if ($generate && !$this->canStartEncodingFromCurrentRequest()) {
			Craft::info('Transcoder: video encoding not started because this server is not allowed to start encode work.', __METHOD__);
			return JsonHelper::encode([
				'status' => 'pending',
				'url' => '',
				'progress' => 0,
				'info' => 'Encoding is not allowed on this server',
			]);
		}

		// --- Case 4: encode new file ---
		if (!is_dir($destVideoPath)) {
			try {
				FileHelper::createDirectory($destVideoPath);
				if ($isDev) {
					Craft::info("Created destination directory: $destVideoPath", __METHOD__);
				}
			} catch (\Exception $e) {
				Craft::error($e->getMessage(), __METHOD__);
			}
		}

		[$ffmpegCmd, $watermarkConfig, $watermarkDebug, $detectedCropFilter] =
			$this->buildVideoCommand($filePathResolved, $videoOptions, $encodingOptions, $generate);

		$stagedEncodedFile = $encodedFile . '.part-' . bin2hex(random_bytes(8));
		$ffmpegCmd .= ' -f ' . $thisEncoder['fileFormat']
			. ' -y ' . escapeshellarg($stagedEncodedFile);
		$ffmpegCommand = $ffmpegCmd;
		$ffmpegCmd = $this->buildStagedFfmpegWorkerCommand($ffmpegCommand, $stagedEncodedFile, $encodedFile, $progressFile);

		if ($isDev) {
			Craft::info("Final ffmpeg command: $ffmpegCmd", __METHOD__);
		}

		if ($generate) {
			if ($filePath instanceof Asset) {
				$this->claimVideoOutput($filePath, $encodedFile);
			}
			$pid = $this->executeShellCommand($ffmpegCmd);
			file_put_contents($lockFile, $pid);

			if ($isDev) {
				Craft::info("Created lock file with PID $pid", __METHOD__);
			}

			Craft::info("Started ffmpeg PID $pid: $ffmpegCmd", __METHOD__);
			$status = [
				'status' => 'encoding',
				'url' => '',
				'info' => 'Encoding started',
			];
			if ($this->directEncodeAllowed) {
				// Queue jobs keep the command for failure diagnostics in the status file.
				$status['ffmpegCommand'] = $ffmpegCommand;
			}
			if ($watermarkConfig === null
				&& !empty($watermarkDebug['enabled'])
				&& !empty($watermarkDebug['requested'])
				&& !empty($watermarkDebug['skippedReason'])
			) {
				$status['watermarkWarning'] = 'Video watermark was skipped: ' . $watermarkDebug['skippedReason'];
				$status['warning'] = $status['watermarkWarning'];
			}
			if ($detectedCropFilter !== null) {
				$status['detectedCrop'] = $detectedCropFilter;
				$status['detectedCropSource'] = 'cropdetect';
			}
			if ($watermarkConfig !== null) {
				$status['watermarkAssetId'] = $watermarkConfig['assetId'];
				$status['watermarkSource'] = $watermarkConfig['source'];
				$status['watermarkLabel'] = $watermarkConfig['label'];
			}

			return JsonHelper::encode($status);
		}

		if ($isDev) {
			Craft::error("Encoding not possible, no url", __METHOD__);
		}

		return JsonHelper::encode([
			'status' => 'error',
			'url' => '',
			'error' => 'Encoding disabled',
		]);
	}

	/** Keep manual requests separate from playback status so the published file stays live. */
	public function queueForcedVideoEncode(Asset $asset, ?ReencodeVideo $replacement = null, int $delay = 0): bool
	{
		$key = 'reencode-' . $asset->id;
		$lock = $this->acquireVideoQueueLock($key);
		if (!is_resource($lock)) {
			throw new RuntimeException('Cannot lock the re-encode request.');
		}
		try {
			$jobId = $this->readVideoStatus($key)['jobId'] ?? null;
			if (!$replacement && $jobId && in_array(Craft::$app->getQueue()->status($jobId), [
				\yii\queue\Queue::STATUS_WAITING, \yii\queue\Queue::STATUS_RESERVED,
			], true)) {
				return false;
			}
			$job = $replacement ?? new ReencodeVideo([
				'assetId' => $asset->id,
				'queueTtrSeconds' => max(1, (int)Transcoder::$plugin->getSettings()->videoQueueTtrSeconds),
			]);
			$id = $this->pushQueueJob($job, $delay, $job->queueTtrSeconds);
			if (!$id) {
				throw new RuntimeException('Queue rejected video re-encode.');
			}
			$this->writeVideoStatusByKey($key, ['jobId' => $id]);
			return true;
		} finally {
			$this->releaseVideoQueueLock($lock);
		}
	}

	/** Replace only an existing managed video, never the source or posters. */
	public function replaceEncodedVideo(Asset $asset, int $deadline): void
	{
		$settings = Transcoder::$plugin->getSettings();
		$options = $settings->autoEncodeVideoOptions;
		$encoding = $settings->autoEncodeEncodingOptions;
		$info = $this->getVideoOutputInfo($asset, $options, false);
		$target = $info['encodedFile'];
		$source = $info['source'];
		$owner = $this->getVideoOutputOwnerId($target);
		if (!$source || !is_file($source) || !is_file($target) || is_link($target)
			|| realpath($source) === realpath($target) || !$this->isSafeAutomaticRefreshPath($target, 'output')
			|| ($owner !== null && $owner !== (int)$asset->id)) {
			throw new RuntimeException('Cannot safely replace this video. Check the original and use Retry missing video/posters for missing output.');
		}
		$before = $this->videoFileIdentity($target);
		$sourceBefore = $this->videoFileIdentity($source);
		$options = $this->coalesceOptions('defaultVideoOptions', $options);
		$encoder = $settings->videoEncoders[$options['videoEncoder']];
		[$command, $watermark, $debug] = $this->buildVideoCommand($source, $options, $encoding, true);
		if ($debug['enabled'] && $debug['requested'] && !$watermark) {
			throw new RuntimeException('Configured watermark unavailable. Existing video preserved.');
		}

		$staged = $target . '.part-' . bin2hex(random_bytes(8));
		$lock = $this->acquireVideoQueueLock('video-asset-' . $asset->id);
		if (!is_resource($lock)) {
			throw new RuntimeException('Cannot lock video replacement.');
		}
		try {
			if ($this->isAutomaticVideoAssetWorkActive($asset) || $this->hasAutomaticVideoAssetStagingFiles($asset)) {
				throw new RuntimeException('Video processing is active. Retry after it completes.');
			}
			// Reserve the staging path before releasing the short-lived queue lock.
			$handle = fopen($staged, 'x');
			if (!$handle) {
				throw new RuntimeException('Cannot create temporary video output.');
			}
			fclose($handle);
		} finally {
			$this->releaseVideoQueueLock($lock);
		}

		try {
			$this->renderReplacement($command . ' -f ' . $encoder['fileFormat'], $staged, $deadline);
			clearstatcache();
			$current = Asset::find()->id($asset->id)->siteId($asset->siteId)->one();
			if (!$current || $current->getPath() !== $asset->getPath() || $current->volumeId !== $asset->volumeId
				|| $current->dateModified != $asset->dateModified || !$this->isRuntimeEncodingEnabled()
				|| $this->videoFileIdentity($target) !== $before || $this->videoFileIdentity($source) !== $sourceBefore) {
				throw new RuntimeException('Encoding disabled or video changed during re-encode. Replacement cancelled.');
			}
			if (!rename($staged, $target)) {
				throw new RuntimeException('Could not publish replacement video.');
			}
			$this->claimVideoOutput($asset, $target);
		} finally {
			if (is_file($staged)) {
				@unlink($staged);
			}
		}
	}

	/** Ignore access times, which change during playback and encoding. */
	private function videoFileIdentity(string $path): array
	{
		$stat = stat($path);
		if (!$stat || is_link($path)) {
			throw new RuntimeException('Cannot verify video file identity.');
		}
		return [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
	}

	/** Run inside the queue slot and verify a video stream before publication. */
	protected function renderReplacement(string $command, string $staged, int $deadline): void
	{
		if (time() >= $deadline) {
			throw new RuntimeException('Video re-encode deadline exceeded.');
		}
		$process = Process::fromShellCommandline('exec ' . $command . ' -nostdin -loglevel error -y ' . escapeshellarg($staged));
		$process->setTimeout(max(1, $deadline - time()));
		try {
			$process->start();
			while ($process->isRunning()) {
				$process->checkTimeout();
				if (!$this->isRuntimeEncodingEnabled()) {
					throw new RuntimeException('Video re-encode disabled.');
				}
				usleep(500000);
			}
			if (!$process->isSuccessful()) {
				throw new RuntimeException('FFmpeg re-encode failed with exit code ' . $process->getExitCode());
			}
		} finally {
			$process->stop(2);
		}
		foreach ($this->getFileInfo($staged)['streams'] ?? [] as $stream) {
			if (($stream['codec_type'] ?? '') === 'video' && !empty($stream['width']) && !empty($stream['height'])) {
				return;
			}
		}
		throw new RuntimeException('Replacement video failed verification.');
	}

	/** Shared command for ordinary encodes and staged editor replacements. */
	protected function buildVideoCommand(string $filePathResolved, array $videoOptions, array $encodingOptions, bool $generate): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$thisEncoder = $settings->videoEncoders[$videoOptions['videoEncoder']];
		$detectedCropFilter = null;
		if ($generate && $settings->autoCropVideoBlackBars) {
			Craft::info("Transcoder: video black-bar auto crop enabled for $filePathResolved", __METHOD__);
			$detectedCropFilter = $this->detectVideoBlackBarCrop($filePathResolved);
			if ($detectedCropFilter !== null) {
				$videoOptions['preVideoFilters'][] = $detectedCropFilter;
				Craft::info("Transcoder: applying detected video crop filter $detectedCropFilter for $filePathResolved", __METHOD__);
			} else {
				Craft::info("Transcoder: no video crop filter applied for $filePathResolved", __METHOD__);
			}
		}

		$watermarkDebug = $this->getVideoWatermarkStatusDebug($encodingOptions);
		$watermarkConfig = $this->getVideoWatermarkConfig($encodingOptions);

		$ffmpegCmd = $settings['ffmpegPath']
			. $this->getFfmpegInputArgs($filePathResolved);

		if ($watermarkConfig !== null) {
			$ffmpegCmd .= ' -loop 1 -i ' . escapeshellarg($watermarkConfig['path']);
		}

		$ffmpegCmd .= ' -vcodec ' . $thisEncoder['videoCodec']
			. ' ' . $thisEncoder['videoCodecOptions']
			. ' -bufsize 1000k'
			. ' -threads ' . $thisEncoder['threads'];

		if (!empty($videoOptions['videoFrameRate'])) {
			$ffmpegCmd .= ' -r ' . escapeshellarg((string)$videoOptions['videoFrameRate']);
		}

		// Disabled bitrate setting (as in original)
		// if (!empty($videoOptions['videoBitRate'])) {
		//     $ffmpegCmd .= ' -b:v ' . $videoOptions['videoBitRate']
		//         . ' -maxrate ' . $videoOptions['videoBitRate'];
		// }

		if ($watermarkConfig !== null) {
			$filterComplex = $this->buildVideoWatermarkFilterComplex($videoOptions, $watermarkConfig, $filePathResolved);
			$ffmpegCmd .= ' -filter_complex ' . escapeshellarg($filterComplex)
				. ' -map ' . escapeshellarg('[vout]')
				. ' -map ' . escapeshellarg('0:a?');
			Craft::info("Transcoder: applying video watermark {$watermarkConfig['label']} with filter graph: $filterComplex", __METHOD__);
		} else {
			$ffmpegCmd = $this->addScalingFfmpegArgs($videoOptions, $ffmpegCmd);
		}

		if (empty($videoOptions['audioBitRate']) && empty($videoOptions['audioSampleRate']) && empty($videoOptions['audioChannels'])) {
			$ffmpegCmd .= ' -c:a copy';
		} else {
			$ffmpegCmd .= ' -acodec ' . $thisEncoder['audioCodec'];
			if (!empty($videoOptions['audioBitRate'])) {
				$ffmpegCmd .= ' -b:a ' . escapeshellarg((string)$videoOptions['audioBitRate']);
			}
			if (!empty($videoOptions['audioSampleRate'])) {
				$ffmpegCmd .= ' -ar ' . escapeshellarg((string)$videoOptions['audioSampleRate']);
			}
			if (!empty($videoOptions['audioChannels'])) {
				$ffmpegCmd .= ' -ac ' . escapeshellarg((string)$videoOptions['audioChannels']);
			}
			$ffmpegCmd .= ' ' . $thisEncoder['audioCodecOptions'];
		}
		return [$ffmpegCmd, $watermarkConfig, $watermarkDebug, $detectedCropFilter];
	}

	/**
	 * Start a video encode from a queue job that already holds a concurrency slot.
	 *
	 * @param Asset $asset
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function startQueuedVideoEncode(Asset $asset, array $videoOptions, array $encodingOptions = []): string
	{
		$previous = $this->directEncodeAllowed;
		$this->directEncodeAllowed = true;
		try {
			return $this->getVideoUrl($asset, $videoOptions, true, $encodingOptions);
		} finally {
			$this->directEncodeAllowed = $previous;
		}
	}

	/**
	 * Start a GIF encode from a queue job that already holds a concurrency slot.
	 *
	 * @param Asset $asset
	 * @param array $gifOptions
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function startQueuedGifEncode(Asset $asset, array $gifOptions): string
	{
		$previous = $this->directEncodeAllowed;
		$this->directEncodeAllowed = true;
		try {
			return $this->getGifUrl($asset, $gifOptions, true);
		} finally {
			$this->directEncodeAllowed = $previous;
		}
	}

	/**
	 * Queue video encodes for all video assets found on an element.
	 *
	 * @param ElementInterface $element
	 * @return int
	 */
	public function queueVideoEncodesForElement(ElementInterface $element): int
	{
		$settings = Transcoder::$plugin->getSettings();
		$videoOptions = $settings['autoEncodeVideoOptions'] ?? [];
		$encodingOptions = $settings['autoEncodeEncodingOptions'] ?? [];
		$assets = $this->getVideoAssetsForElement($element);

		$queued = 0;
		foreach ($assets as $asset) {
			$event = new TranscoderQueueEvent([
				'element' => $element,
				'assetId' => $asset->id,
				'videoOptions' => $videoOptions,
				'encodingOptions' => $encodingOptions,
			]);
			$this->trigger(self::EVENT_BEFORE_QUEUE_VIDEO, $event);

			if (!$event->isValid) {
				continue;
			}

			$status = $this->queueVideoEncode(
				$asset,
				$event->videoOptions,
				$event->encodingOptions,
				$this->getElementTitle($event->element)
			);
			if (($status['status'] ?? null) === 'queued') {
				$queued++;
			}
		}

		return $queued;
	}

	/**
	 * Return video Assets found through the configured fields of an element.
	 *
	 * This is intentionally explicit API/console behavior. Entry save events do
	 * not call it.
	 *
	 * @return Asset[]
	 */
	public function getVideoAssetsForElement(ElementInterface $element): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$fieldHandles = $settings['autoEncodeVideoFieldHandles'] ?? [];
		$assets = [];
		$visitedElements = [];

		if (!empty($fieldHandles)) {
			foreach ($fieldHandles as $fieldHandle) {
				try {
					$this->collectVideoAssets($element->getFieldValue($fieldHandle), $assets, $visitedElements);
				} catch (Throwable $e) {
					Craft::warning('Unable to inspect Transcoder field handle "' . $fieldHandle . '": ' . $e->getMessage(), __METHOD__);
				}
			}
		} else {
			$this->collectVideoAssetsFromElement($element, $assets, $visitedElements);
		}

		return array_values($assets);
	}

	/**
	 * Return the best available entry/owner title for a video asset.
	 *
	 * @param Asset $asset
	 * @return string|null
	 */
	public function getAssetOwnerTitle(Asset $asset): ?string
	{
		if (!$asset->id) {
			return null;
		}

		$title = $this->getMatrixBlockOwnerTitle($asset);
		if ($title !== null) {
			return $title;
		}

		$title = $this->getRelatedEntryTitle($asset);
		if ($title !== null) {
			return $title;
		}

		return $this->getAssetFolderEntryTitle($asset);
	}

	/**
	 * Return whether an asset still points at Craft's temporary upload storage.
	 *
	 * @param Asset $asset
	 * @return bool
	 */
	public function isTemporaryUploadAsset(Asset $asset): bool
	{
		// Craft keeps temporary uploads outside any volume.
		try {
			if ($asset->id && $asset->volumeId === null && $asset->getFolder()->volumeId === null) {
				return true;
			}
		} catch (Throwable) {
		}

		foreach ($this->getAssetReferenceCandidates($asset) as $reference) {
			if ($this->isTemporaryUploadReference($reference)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return path/URL/folder references that can identify temporary upload assets.
	 *
	 * @param Asset $asset
	 * @return array
	 */
	protected function getAssetReferenceCandidates(Asset $asset): array
	{
		$candidates = [];

		try {
			foreach ([$asset->folderPath, $asset->getPath()] as $value) {
				if ($value !== '') {
					$candidates[] = $value;
				}
			}
		} catch (Throwable) {
		}

		try {
			$folderPath = $asset->getFolder()->path ?? null;
			if ($folderPath !== null && $folderPath !== '') {
				$candidates[] = (string)$folderPath;
			}
		} catch (Throwable) {
		}

		try {
			$url = $asset->getUrl();
			if ($url !== null && $url !== '') {
				$candidates[] = $url;
			}
		} catch (Throwable) {
		}

		try {
			$assetPath = $this->getAssetPath($asset);
			if ($assetPath !== '') {
				$candidates[] = $assetPath;
			}
		} catch (Throwable) {
		}

		return array_values(array_unique($candidates));
	}

	/**
	 * Return whether a path/URL points at Craft's temp upload directory.
	 *
	 * @param string|null $reference
	 * @return bool
	 */
	protected function isTemporaryUploadReference(?string $reference): bool
	{
		$reference = str_replace('\\', '/', trim((string)$reference));
		if ($reference === '') {
			return false;
		}

		// A `user_123` folder inside a real volume is ordinary content, so only
		// Craft's local temp upload directory is matched by path.
		return preg_match('~(?:^|/)(?:storage/)?runtime/assets/tempuploads(?:/|$)~i', $reference) === 1;
	}

	/**
	 * Return a non-error status for assets that are not in their final folder yet.
	 *
	 * @param string $mediaType
	 * @return array
	 */
	protected function getTemporaryUploadStatus(string $mediaType): array
	{
		return [
			'status' => 'pending',
			'url' => '',
			'progress' => 0,
			'info' => 'Transcoder: ' . $mediaType . ' asset is still in Craft temporary upload storage',
		];
	}

	/**
	 * Return whether an asset can produce any queued media work.
	 *
	 * @param Asset $asset
	 * @return bool
	 */
	public function isQueueableMediaAsset(Asset $asset): bool
	{
		if ($this->isVideoAsset($asset)) {
			return $this->isVideoAutomaticQueueConfigured();
		}

		if ($this->isGifAsset($asset)) {
			return $this->isGifQueueEnabled();
		}

		return false;
	}

	/**
	 * Return whether queueing should wait for Craft to resolve the asset's final source.
	 *
	 * @param Asset $asset
	 * @return bool
	 */
	public function shouldDeferAssetQueue(Asset $asset): bool
	{
		if (!$this->isQueueableMediaAsset($asset)) {
			return false;
		}

		return $this->isTemporaryUploadAsset($asset);
	}

	/**
	 * Return whether the original asset file is currently reachable.
	 *
	 * @param Asset $asset
	 * @return bool
	 */
	public function isAssetOriginalAvailable(Asset $asset): bool
	{
		if ($asset->id && isset($this->videoSourcePathOverrides[(int)$asset->id])) {
			$sourcePath = $this->videoSourcePathOverrides[(int)$asset->id];
			return is_file($sourcePath) && filesize($sourcePath) > 0;
		}

		try {
			return $asset->getVolume()->fileExists($asset->getPath());
		} catch (Throwable $e) {
			Craft::warning('Transcoder could not verify source asset #' . ($asset->id ?? 'unknown') . ': ' . $e->getMessage(), __METHOD__);
			return false;
		}
	}

	/**
	 * Run an operation with a Craft-managed local source copy when one is needed.
	 *
	 * @template T
	 * @param Asset $asset
	 * @param callable(Throwable|null): T $callback
	 * @return T
	 */
	public function withLocalVideoSource(Asset $asset, callable $callback): mixed
	{
		$sourceCopy = null;
		try {
			if (!$asset->getVolume()->getFs() instanceof LocalFsInterface) {
				$sourceCopy = $asset->getCopyOfFile();
			}
		} catch (Throwable $e) {
			return $callback($e);
		}
		// Only source-resolution failures belong in the catch above, never callback failures.
		if ($sourceCopy === null) {
			return $callback(null);
		}
		$assetId = (int)$asset->id;
		$previousPath = $this->videoSourcePathOverrides[$assetId] ?? null;
		$this->videoSourcePathOverrides[$assetId] = $sourceCopy;
		try {
			return $callback(null);
		} finally {
			if ($previousPath !== null) {
				$this->videoSourcePathOverrides[$assetId] = $previousPath;
			} else {
				unset($this->videoSourcePathOverrides[$assetId]);
			}
			if (is_file($sourceCopy)) {
				if (!@unlink($sourceCopy)) {
					Craft::warning('Transcoder could not immediately remove a temporary video source copy.', __METHOD__);
					FileHelper::deleteFileAfterRequest($sourceCopy);
				}
			}
		}
	}

	/**
	 * Return whether a status represents a missing original video source.
	 *
	 * @param array $status
	 * @return bool
	 */
	public function isOriginalVideoMissingStatus(array $status): bool
	{
		return ($status['status'] ?? null) === 'error'
			&& str_contains((string)($status['error'] ?? ''), 'Transcoder: original video not found at ');
	}

	/**
	 * Return whether a status represents a missing original GIF source.
	 *
	 * @param array $status
	 * @return bool
	 */
	public function isOriginalGifMissingStatus(array $status): bool
	{
		return ($status['status'] ?? null) === 'error'
			&& str_contains((string)($status['error'] ?? ''), 'Transcoder: original GIF not found at ');
	}

	/**
	 * Return the owner entry title for an asset related through a Matrix block.
	 *
	 * @param Asset $asset
	 * @return string|null
	 */
	protected function getMatrixBlockOwnerTitle(Asset $asset): ?string
	{
		try {
			// Matrix blocks are nested Entries in Craft 5.
			$query = Entry::find()->fieldId(':notempty:');
			$query->relatedTo(['targetElement' => $asset]);
			$this->prepareOwnerLookupQuery($query);

			$block = $query->one();
			if ($block instanceof Entry) {
				return $this->getRootOwnerTitle($block);
			}
		} catch (Throwable $e) {
			Craft::debug('Unable to resolve Transcoder Matrix owner title for asset ' . $asset->id . ': ' . $e->getMessage(), __METHOD__);
		}

		return null;
	}

	/**
	 * Resolve the containing article through any number of nested Matrix entries.
	 */
	protected function getRootOwnerTitle(ElementInterface $element): ?string
	{
		$visited = [];
		while ($element instanceof NestedElementInterface) {
			$key = $element->id ?? spl_object_id($element);
			if (isset($visited[$key])) {
				break;
			}
			$visited[$key] = true;
			$owner = $element->getOwner();
			if ($owner === null) {
				break;
			}
			$element = $owner;
		}

		return $this->getElementTitle($element);
	}

	/**
	 * Return a directly related entry title for an asset.
	 *
	 * @param Asset $asset
	 * @return string|null
	 */
	protected function getRelatedEntryTitle(Asset $asset): ?string
	{
		try {
			$query = Entry::find();
			$query->relatedTo(['targetElement' => $asset]);
			$this->prepareOwnerLookupQuery($query);

			$entry = $query->one();
			return $entry instanceof ElementInterface ? $this->getRootOwnerTitle($entry) : null;
		} catch (Throwable $e) {
			Craft::debug('Unable to resolve Transcoder related entry title for asset ' . $asset->id . ': ' . $e->getMessage(), __METHOD__);
		}

		return null;
	}

	/**
	 * Return an entry title from numeric asset folder segments, such as /videos/12345/.
	 *
	 * This covers asynchronous upload inspection where Craft relations may not
	 * exist yet, but the project stores assets in per-entry folders.
	 *
	 * @param Asset $asset
	 * @return string|null
	 */
	protected function getAssetFolderEntryTitle(Asset $asset): ?string
	{
		$folderPath = '';

		try {
			$folderPath = trim((string)($asset->folderPath ?? ''));
		} catch (Throwable) {
		}

		if ($folderPath === '') {
			try {
				$folderPath = trim((string)($asset->getFolder()->path ?? ''));
			} catch (Throwable $e) {
				Craft::debug('Unable to inspect Transcoder asset folder for asset ' . $asset->id . ': ' . $e->getMessage(), __METHOD__);
			}
		}

		if ($folderPath === '' || !preg_match_all('/(?:^|[\/\\\\])(\d+)(?=[\/\\\\]|$)/', $folderPath, $matches)) {
			return null;
		}

		$entryIds = array_reverse(array_values(array_unique(array_map('intval', $matches[1]))));
		foreach ($entryIds as $entryId) {
			if ($entryId <= 0) {
				continue;
			}

			try {
				$query = Entry::find()->id($entryId);
				$this->prepareOwnerLookupQuery($query);

				$entry = $query->one();
				$title = $entry instanceof ElementInterface ? $this->getElementTitle($entry) : null;
				if ($title !== null) {
					Craft::info('Transcoder: resolved owner title from asset folder "' . $folderPath . '" for asset ' . $asset->id . ': ' . $title, __METHOD__);
					return $title;
				}
			} catch (Throwable $e) {
				Craft::debug('Unable to resolve Transcoder entry title from folder segment ' . $entryId . ' for asset ' . $asset->id . ': ' . $e->getMessage(), __METHOD__);
			}
		}

		return null;
	}

	/**
	 * Apply broad query options for owner lookups when available.
	 *
	 * @param ElementQueryInterface $query
	 * @return void
	 */
	protected function prepareOwnerLookupQuery(ElementQueryInterface $query): void
	{
		$query->site('*')
			->status(null)
			->drafts(null)
			->revisions(null)
			->limit(1);
	}

	/**
	 * Return a trimmed title from any element that exposes one.
	 *
	 * @param ElementInterface|null $element
	 * @return string|null
	 */
	protected function getElementTitle(?ElementInterface $element): ?string
	{
		if ($element === null) {
			return null;
		}

		try {
			$title = trim((string)($element->title ?? ''));
			return $title !== '' ? $title : null;
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * Queue a single video encode.
	 *
	 * @param Asset $asset
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @param string|null $ownerTitle
	 * @param bool $deferIfOriginalMissing
	 * @param int|null $queueDelaySeconds
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function queueVideoEncode(
		Asset $asset,
		array $videoOptions = [],
		array $encodingOptions = [],
		?string $ownerTitle = null,
		bool $deferIfOriginalMissing = false,
		?int $queueDelaySeconds = null,
		bool $recoverMissingOutputs = false
	): array
	{
		$settings = Transcoder::$plugin->getSettings();
		if (!$this->isRuntimeEncodingEnabled()) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}
		if (!$this->isVideoAsset($asset)) {
			return [
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'Transcoder: asset is not a video',
			];
		}
		if ($this->isTemporaryUploadAsset($asset)) {
			return $this->getTemporaryUploadStatus('video');
		}
		if (!$settings->enableVideoEncoding && !$settings->enableVideoPosters) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}
		if (!$this->canStartEncodingFromCurrentRequest()) {
			return [
				'status' => 'pending',
				'url' => '',
				'progress' => 0,
				'info' => 'Encoding is not allowed on this server',
			];
		}

		$statusKey = $this->getVideoStatusKey($asset, $videoOptions, $encodingOptions);
		$queueLock = $this->acquireVideoQueueLock('video-asset-' . $asset->id);
		try {
			if ($recoverMissingOutputs) {
				if (!is_resource($queueLock)) {
					throw new RuntimeException('Could not lock video recovery; no files were changed.');
				}
				if (!$this->clearInactiveVideoRecoveryState($asset)) {
					return ['status' => 'queued', 'info' => 'Existing video/poster work is active; recovery skipped.'];
				}
			}
			$outputInfo = $this->getVideoOutputInfo($asset, $videoOptions);
			$status = $this->getVideoStatusData($asset, $videoOptions, $encodingOptions);
			$originalMissing = !$this->isAssetOriginalAvailable($asset);
			if ($originalMissing && !$deferIfOriginalMissing) {
				return $status;
			}

			$activeAssetStatus = $this->findActiveVideoStatusForAsset(
				$asset,
				$statusKey,
				true,
				true,
				$outputInfo['filenameCandidates'] ?? [$outputInfo['filename']]
			);
			if (!empty($activeAssetStatus)) {
				if (!$originalMissing && $this->isOriginalVideoSourceRetryStatus($activeAssetStatus)) {
					Craft::info('Transcoder: ignoring queued source-retry status for asset ' . $asset->id . ' because the original source is now reachable.', __METHOD__);
				} else {
					return $this->sanitizeVideoStatus($activeAssetStatus);
				}
			}

			$missingPosters = $settings->enableVideoPosters && $this->hasMissingVideoPosters($asset);
			$videoComplete = ($status['status'] ?? null) === 'ok'
				&& (
					(is_file($outputInfo['encodedFile']) && filesize($outputInfo['encodedFile']) > 0)
					|| !empty($status['url'])
				);
			$videoInProgress = in_array($status['status'] ?? null, ['queued', 'encoding'], true);
			$postersInProgress = $this->isVideoPosterStatusActive($status);
			$queueVideo = $settings->enableVideoEncoding && !$videoComplete && !$videoInProgress;
			$queuePosters = $settings->enableVideoPosters && $missingPosters && !$postersInProgress;
			if ($originalMissing) {
				unset($status['error']);
			}

			if (!$queueVideo && !$queuePosters) {
				return $status;
			}

			$videoQueueTtrSeconds = max(1, (int)$settings->videoQueueTtrSeconds);
			$videoPosterQueueDelaySeconds = max(0, (int)$settings->videoPosterQueueDelaySeconds);
			$videoQueueDelaySeconds = max(0, (int)($queueDelaySeconds ?? 0));
			if ($originalMissing) {
				$videoQueueDelaySeconds = max(5, $videoQueueDelaySeconds, $videoPosterQueueDelaySeconds);
			}

			if ($queueVideo) {
				$queue = Craft::$app->getQueue()->ttr($videoQueueTtrSeconds);
				if ($videoQueueDelaySeconds > 0) {
					$queue->delay($videoQueueDelaySeconds);
				}

				$jobId = $queue->push(new EncodeVideo([
					'assetId' => $asset->id,
					'ownerTitle' => $ownerTitle ?: $this->getAssetOwnerTitle($asset),
					'videoOptions' => $videoOptions,
					'encodingOptions' => $encodingOptions,
					'queueTtrSeconds' => $videoQueueTtrSeconds,
					'attempt' => 1,
					'maxRetries' => max(0, (int)$settings->videoEncodeMaxRetries),
					'retryDelaySeconds' => max(0, (int)$settings->videoEncodeRetryDelaySeconds),
				]));

				$status = array_merge($status, [
					'status' => 'queued',
					'url' => '',
					'progress' => 0,
					'jobId' => $jobId,
					'queueTtrSeconds' => $videoQueueTtrSeconds,
					'delay' => $videoQueueDelaySeconds,
					'info' => $originalMissing ? 'Original video source is not reachable yet; queued a delayed retry' : ($status['info'] ?? ''),
				]);
			}

			if ($queuePosters) {
				$posterJobId = Craft::$app->getQueue()->ttr($videoQueueTtrSeconds)->delay($videoPosterQueueDelaySeconds)->push(new GenerateVideoPosters([
					'assetId' => $asset->id,
					'ownerTitle' => $ownerTitle ?: $this->getAssetOwnerTitle($asset),
					'videoOptions' => $videoOptions,
					'encodingOptions' => $encodingOptions,
					'queueTtrSeconds' => $videoQueueTtrSeconds,
					'attempt' => 1,
					'maxRetries' => max(0, (int)$settings->videoPosterMaxRetries),
					'retryDelaySeconds' => max(0, (int)$settings->videoPosterRetryDelaySeconds),
				]));

				$status = array_merge($status, [
					'status' => $videoInProgress || $queueVideo ? ($status['status'] ?? 'queued') : 'queued',
					'posterStatus' => 'queued',
					'posterProgress' => 0,
					'posterMessage' => Craft::t('transcoder', 'Video posters are queued'),
					'posterError' => '',
					'posterJobId' => $posterJobId,
					'posterDelay' => $videoPosterQueueDelaySeconds,
					'posterQueueTtrSeconds' => $videoQueueTtrSeconds,
				]);
			}

			$this->writeVideoStatus($asset, $videoOptions, $status, $encodingOptions);

			return $status;
		} finally {
			$this->releaseVideoQueueLock($queueLock);
		}
	}

	/**
	 * Queue poster generation for a video asset.
	 *
	 * @param Asset $asset
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @param string|null $ownerTitle
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function queueVideoPosters(Asset $asset, array $videoOptions = [], array $encodingOptions = [], ?string $ownerTitle = null): array
	{
		$settings = Transcoder::$plugin->getSettings();

		if (!$this->isRuntimeEncodingEnabled()) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}

		if (!$this->isVideoAsset($asset)) {
			return [
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'Transcoder: asset is not a video',
			];
		}
		if ($this->isTemporaryUploadAsset($asset)) {
			return $this->getTemporaryUploadStatus('video');
		}

		if (!$settings->enableVideoPosters) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}
		if (!$this->canStartEncodingFromCurrentRequest()) {
			return [
				'status' => 'pending',
				'url' => '',
				'progress' => 0,
				'info' => 'Encoding is not allowed on this server',
			];
		}

		$statusKey = $this->getVideoStatusKey($asset, $videoOptions, $encodingOptions);
		$queueLock = $this->acquireVideoQueueLock('video-asset-' . $asset->id);
		try {
			$status = $this->getVideoStatusData($asset, $videoOptions, $encodingOptions);
			if (!$this->isAssetOriginalAvailable($asset)) {
				return $status;
			}

			$activeAssetStatus = $this->findActiveVideoStatusForAsset($asset, $statusKey, false, true);
			if (!empty($activeAssetStatus)) {
				if ($this->isOriginalVideoSourceRetryStatus($activeAssetStatus)) {
					Craft::info('Transcoder: ignoring queued poster source-retry status for asset ' . $asset->id . ' because the original source is now reachable.', __METHOD__);
				} else {
					return $this->sanitizeVideoStatus($activeAssetStatus);
				}
			}

			if (!$this->hasMissingVideoPosters($asset) || $this->isVideoPosterStatusActive($status)) {
				return $status;
			}

			$videoQueueTtrSeconds = max(1, (int)$settings->videoQueueTtrSeconds);
			$videoPosterQueueDelaySeconds = max(0, (int)$settings->videoPosterQueueDelaySeconds);
			$posterJobId = Craft::$app->getQueue()->ttr($videoQueueTtrSeconds)->delay($videoPosterQueueDelaySeconds)->push(new GenerateVideoPosters([
				'assetId' => $asset->id,
				'ownerTitle' => $ownerTitle ?: $this->getAssetOwnerTitle($asset),
				'videoOptions' => $videoOptions,
				'encodingOptions' => $encodingOptions,
				'queueTtrSeconds' => $videoQueueTtrSeconds,
				'attempt' => 1,
				'maxRetries' => max(0, (int)$settings->videoPosterMaxRetries),
				'retryDelaySeconds' => max(0, (int)$settings->videoPosterRetryDelaySeconds),
			]));

			$status = array_merge($status, [
				'status' => in_array($status['status'] ?? null, ['queued', 'encoding'], true) ? $status['status'] : 'queued',
				'posterStatus' => 'queued',
				'posterProgress' => 0,
				'posterMessage' => Craft::t('transcoder', 'Video posters are queued'),
				'posterError' => '',
				'posterJobId' => $posterJobId,
				'posterDelay' => $videoPosterQueueDelaySeconds,
				'posterQueueTtrSeconds' => $videoQueueTtrSeconds,
			]);
			$this->writeVideoStatus($asset, $videoOptions, $status, $encodingOptions);

			return $status;
		} finally {
			$this->releaseVideoQueueLock($queueLock);
		}
	}

	/**
	 * Inspect current media output/status and queue any missing work for an asset.
	 *
	 * Automatic upload processing calls this from InspectMediaAsset so these
	 * checks never run inside the asset-save request.
	 *
	 * @param Asset $asset
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function queueMediaForAsset(Asset $asset): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$statuses = [];

		if ($this->isVideoQueueEnabled() && $this->isVideoAsset($asset)) {
			$statuses['video'] = $this->queueVideoEncode(
				$asset,
				$settings['autoEncodeVideoOptions'] ?? [],
				$settings['autoEncodeEncodingOptions'] ?? [],
				null,
				true,
				max(0, (int)$settings->videoQueueDelaySeconds)
			);
		}

		if ($this->isGifQueueEnabled() && $this->isGifAsset($asset)) {
			$statuses['gif'] = $this->queueGifEncode(
				$asset,
				$settings['autoEncodeGifOptions'] ?? [],
				max(0, (int)$settings->gifQueueDelaySeconds),
				true
			);
		}

		return $statuses;
	}

	/**
	 * Clear only inactive status/temporary files, never generated media, under the asset queue lock.
	 */
	protected function clearInactiveVideoRecoveryState(Asset $asset): bool
	{
		$metadata = $this->getAutomaticVideoAssetRefreshMetadata($asset);
		foreach ($metadata['lockPaths'] as $path) {
			if (is_file($path) && $this->isProcessRunningFromLockFile($path)) {
				return false;
			}
		}
		$queue = Craft::$app->getQueue();
		foreach ($metadata['statuses'] as $status) {
			foreach (['jobId', 'posterJobId'] as $key) {
				if (!empty($status[$key])) {
					$state = $queue->status($status[$key]);
					if (in_array($state, [\yii\queue\Queue::STATUS_WAITING, \yii\queue\Queue::STATUS_RESERVED], true)) {
						return false;
					}
				}
			}
			// Older/direct encodes may not have a queue ID. Keep recent untracked work intact.
			if ((empty($status['jobId']) && ($status['status'] ?? null) === 'encoding'
				|| empty($status['posterJobId']) && ($status['posterStatus'] ?? null) === 'generating')
				&& $this->isRecentVideoStatus($status, $this->getAutomaticVideoAssetActiveMaxAge())) {
				return false;
			}
		}
		if ($this->hasAutomaticVideoAssetStagingFiles($asset)) {
			return false;
		}
		$files = [];
		foreach (['status', 'temporary'] as $kind) {
			foreach ($metadata['pathsByKind'][$kind] ?? [] as $path) {
				$files[] = ['path' => $path, 'kind' => $kind];
			}
		}
		$this->removeVideoRepairFiles($files);
		return true;
	}

	/**
	 * Build a read-only repair plan for one video Asset.
	 *
	 * @return array{
	 *     assetId: int,
	 *     filename: string,
	 *     folderPath: string,
	 *     sourceAvailable: bool,
	 *     active: bool,
	 *     canonicalVideo: array{filename: string, path: string, exists: bool, valid: bool, size: int},
	 *     posters: array<string, array{filename: string, path: string, exists: bool, size: int}>,
	 *     missingPosterHandles: string[],
	 *     cleanupFiles: array<int, array{path: string, kind: string, reason: string, size: int}>,
	 *     queueVideo: bool,
	 *     queuePosters: bool,
	 *     actionable: bool
	 * }
	 */
	public function getVideoAssetRepairPlan(Asset $asset): array
	{
		if (!$asset->id || !$this->isVideoAsset($asset)) {
			throw new RuntimeException('Transcoder can only inspect a persisted video Asset.');
		}

		/** @var Settings $settings */
		$settings = Transcoder::$plugin->getSettings();
		$videoOptions = $settings['autoEncodeVideoOptions'] ?? [];
		$outputInfo = $this->getVideoOutputInfo($asset, $videoOptions, false);
		$canonicalFilename = (string)($outputInfo['canonicalFilename'] ?? $outputInfo['filename']);
		$canonicalPath = (string)($outputInfo['canonicalEncodedFile'] ?? $outputInfo['encodedFile']);
		$canonicalSize = is_file($canonicalPath) ? max(0, (int)@filesize($canonicalPath)) : 0;
		$canonicalExists = is_file($canonicalPath);
		$canonicalValid = $canonicalExists && $canonicalSize >= self::MIN_VALID_VIDEO_FILE_SIZE;
		$cleanupFiles = [];

		$addCleanupFile = static function (array &$files, string $path, string $kind, string $reason): void {
			if ((!is_file($path) && !is_link($path)) || isset($files[$path])) {
				return;
			}

			$files[$path] = [
				'path' => $path,
				'kind' => $kind,
				'reason' => $reason,
				'size' => is_file($path) ? max(0, (int)@filesize($path)) : 0,
			];
		};

		if ($settings->enableVideoEncoding) {
			if ($canonicalExists && !$canonicalValid) {
				$addCleanupFile($cleanupFiles, $canonicalPath, 'output', 'invalid canonical video');
			}

			$videoDirectory = dirname($canonicalPath);
			foreach ($outputInfo['filenameCandidates'] ?? [] as $candidateFilename) {
				$candidatePath = $videoDirectory . DIRECTORY_SEPARATOR . $candidateFilename;
				if ($candidatePath !== $canonicalPath) {
					$addCleanupFile($cleanupFiles, $candidatePath, 'output', 'alternate video filename');
				}
			}
		}

		$posters = [];
		$missingPosterHandles = [];
		$canonicalOutputPaths = [$canonicalPath => true];
		$validCanonicalOutputPaths = $canonicalValid ? [$canonicalPath => true] : [];
		if ($settings->enableVideoPosters) {
			foreach ($this->getVideoPosterStatusDebug($asset) as $handle => $poster) {
				if (!is_array($poster) || !is_string($poster['primaryFilename'] ?? null) || !is_string($poster['destinationPath'] ?? null)) {
					continue;
				}

				$posterPath = rtrim($poster['destinationPath'], DIRECTORY_SEPARATOR)
					. DIRECTORY_SEPARATOR
					. $poster['primaryFilename'];
				$posterSize = is_file($posterPath) ? max(0, (int)@filesize($posterPath)) : 0;
				$posterExists = is_file($posterPath) && $posterSize > 0;
				$canonicalOutputPaths[$posterPath] = true;
				if ($posterExists) {
					$validCanonicalOutputPaths[$posterPath] = true;
				}
				$posters[(string)$handle] = [
					'filename' => $poster['primaryFilename'],
					'path' => $posterPath,
					'exists' => $posterExists,
					'size' => $posterSize,
				];

				if (!$posterExists) {
					$missingPosterHandles[] = (string)$handle;
					if (is_file($posterPath) || is_link($posterPath)) {
						$addCleanupFile($cleanupFiles, $posterPath, 'output', 'invalid canonical poster');
					}
				}

				foreach ($poster['candidates'] ?? [] as $candidate) {
					$candidatePath = is_array($candidate) ? ($candidate['path'] ?? null) : null;
					if (is_string($candidatePath) && $candidatePath !== $posterPath) {
						$addCleanupFile($cleanupFiles, $candidatePath, 'output', 'alternate poster filename');
					}
				}
			}
		}
		foreach (array_keys($validCanonicalOutputPaths) as $validCanonicalPath) {
			unset($cleanupFiles[$validCanonicalPath]);
		}

		$queueVideo = (bool)$settings->enableVideoEncoding && !$canonicalValid;
		$queuePosters = (bool)$settings->enableVideoPosters && !empty($missingPosterHandles);
		$videoSuffixes = [];
		foreach ($settings->videoEncoders as $encoder) {
			$suffix = strtolower((string)($encoder['fileSuffix'] ?? ''));
			if ($suffix !== '') {
				$videoSuffixes[$suffix] = true;
			}
		}
		$metadata = $this->getAutomaticVideoAssetRefreshMetadata($asset);
		if ($queueVideo || $queuePosters || !empty($cleanupFiles)) {
			foreach ($metadata['pathsByKind'] as $kind => $paths) {
				foreach ($paths as $path) {
					if ($kind === 'output' && isset($canonicalOutputPaths[$path])) {
						continue;
					}
					if ($kind === 'output') {
						$outputTypePath = preg_replace('/\.part-[a-f0-9]+$/i', '', $path) ?: $path;
						$suffix = '.' . strtolower(pathinfo($outputTypePath, PATHINFO_EXTENSION));
						$isVideoOutput = isset($videoSuffixes[$suffix]);
						if (($isVideoOutput && !$settings->enableVideoEncoding)
							|| (!$isVideoOutput && !$settings->enableVideoPosters)
						) {
							continue;
						}
					}
					$addCleanupFile(
						$cleanupFiles,
						$path,
						$kind,
						$kind === 'output' ? 'alternate generated output' : 'stale Transcoder runtime state'
					);
				}
			}
		}

		$active = !empty($this->findActiveVideoStatusForAsset($asset, null, true, true, [], false))
			|| $this->isAutomaticVideoAssetWorkActive($asset)
			|| $this->hasAutomaticVideoAssetStagingFiles($asset);
		if ($active) {
			$cleanupFiles = [];
		}

		return [
			'assetId' => (int)$asset->id,
			'filename' => (string)$asset->filename,
			'folderPath' => trim(str_replace('\\', '/', (string)($asset->folderPath ?? '')), '/'),
			'sourceAvailable' => $this->isAssetOriginalAvailable($asset),
			'active' => $active,
			'canonicalVideo' => [
				'filename' => $canonicalFilename,
				'path' => $canonicalPath,
				'exists' => $canonicalExists,
				'valid' => $canonicalValid,
				'size' => $canonicalSize,
			],
			'posters' => $posters,
			'missingPosterHandles' => $missingPosterHandles,
			'cleanupFiles' => array_values($cleanupFiles),
			'queueVideo' => !$active && $queueVideo,
			'queuePosters' => !$active && $queuePosters,
			'actionable' => !$active && ($queueVideo || $queuePosters || !empty($cleanupFiles)),
		];
	}

	/**
	 * Apply a freshly computed video repair plan and queue missing work.
	 *
	 * @return array{removedFiles: int, queued: bool, status: array, plan: array}
	 */
	public function repairVideoAsset(Asset $asset): array
	{
		$plan = $this->getVideoAssetRepairPlan($asset);
		if (!$plan['actionable']) {
			return [
				'removedFiles' => 0,
				'queued' => false,
				'status' => [],
				'plan' => $plan,
			];
		}

		$removedFiles = $this->removeVideoRepairFiles($plan['cleanupFiles']);

		$status = [];
		if ($plan['queueVideo'] || $plan['queuePosters']) {
			/** @var Settings $settings */
			$settings = Transcoder::$plugin->getSettings();
			$status = $this->queueVideoEncode(
				$asset,
				$settings['autoEncodeVideoOptions'] ?? [],
				$settings['autoEncodeEncodingOptions'] ?? [],
				$this->getAssetOwnerTitle($asset),
				true,
				max(0, (int)$settings->videoQueueDelaySeconds)
			);
		}

		return [
			'removedFiles' => $removedFiles,
			'queued' => ($status['status'] ?? null) === 'queued',
			'status' => $status,
			'plan' => $plan,
		];
	}

	/**
	 * Remove files from a confirmed video repair plan after validating roots.
	 *
	 * @param array<int, array{path: string, kind: string}> $files
	 */
	public function removeVideoRepairFiles(array $files): int
	{
		$validatedPaths = [];
		foreach ($files as $file) {
			$path = $file['path'];
			$kind = $file['kind'];
			if (!is_file($path) && !is_link($path)) {
				continue;
			}
			if (!$this->isSafeAutomaticRefreshPath($path, $kind)) {
				throw new RuntimeException('Refusing to remove a Transcoder file outside its managed roots: ' . $path);
			}
			$validatedPaths[$path] = true;
		}

		$removedFiles = 0;
		foreach (array_keys($validatedPaths) as $path) {
			if (!@unlink($path) && (is_file($path) || is_link($path))) {
				throw new RuntimeException('Unable to remove managed Transcoder file: ' . $path);
			}
			$removedFiles++;
		}

		return $removedFiles;
	}

	/**
	 * Queue invalidation and regeneration after an integration replaces a video Asset.
	 *
	 * The destructive filesystem work runs in Transcoder's queue, not in the
	 * replacement request. Canonical and recognized legacy automatic output is managed.
	 *
	 * @param Asset $asset
	 * @return array{queued: bool, jobId: mixed}
	 */
	public function refreshVideoAsset(Asset $asset): array
	{
		if (!$asset->id || !$this->isVideoAsset($asset)) {
			throw new RuntimeException('Transcoder can only refresh a persisted video Asset.');
		}

		$maxAttempts = max(1, 1 + (int)ceil($this->getAutomaticVideoAssetRefreshWaitSeconds() / 15));
		$jobId = Craft::$app->getQueue()->push(new RefreshVideoAsset([
			'assetId' => (int)$asset->id,
			'maxAttempts' => $maxAttempts,
		]));

		return [
			'queued' => true,
			'jobId' => $jobId,
		];
	}

	/**
	 * Remove exact automatic output owned by an Asset and queue fresh inspection.
	 *
	 * @param Asset $asset
	 * @return array{removedFiles: int, queued: bool, jobId: mixed, active?: bool}
	 */
	public function performVideoAssetRefresh(Asset $asset): array
	{
		if (!$asset->id || !$this->isVideoAsset($asset)) {
			throw new RuntimeException('Transcoder can only refresh a persisted video Asset.');
		}

		// Hold the same per-asset lock as queue decisions so no encode can be
		// queued between the activity check and the file removal.
		$queueLock = $this->acquireVideoQueueLock('video-asset-' . $asset->id);
		if (!is_resource($queueLock)) {
			throw new RuntimeException('Could not lock video refresh; no files were changed.');
		}
		try {
			if ($this->isAutomaticVideoAssetWorkActive($asset)) {
				return ['removedFiles' => 0, 'queued' => false, 'jobId' => null, 'active' => true];
			}
			if ($this->hasAutomaticVideoAssetStagingFiles($asset)) {
				return ['removedFiles' => 0, 'queued' => false, 'jobId' => null, 'active' => true];
			}

			$removedFiles = $this->invalidateAutomaticVideoAssetOutput($asset);
		} finally {
			$this->releaseVideoQueueLock($queueLock);
		}
		$jobId = null;

		if ($this->isVideoAutomaticQueueConfigured()) {
			/** @var Settings $settings */
			$settings = Transcoder::$plugin->getSettings();
			$jobId = Craft::$app->getQueue()->push(new InspectMediaAsset([
				'assetId' => (int)$asset->id,
				'attempt' => 1,
				'maxRetries' => max(0, (int)$settings->mediaInspectionMaxRetries),
				'retryDelaySeconds' => max(0, (int)$settings->mediaInspectionRetryDelaySeconds),
			]));
		}

		return [
			'removedFiles' => $removedFiles,
			'queued' => $jobId !== null,
			'jobId' => $jobId,
		];
	}

	/**
	 * Wait for an existing Asset-owned encoder rather than signaling its PID.
	 */
	protected function isAutomaticVideoAssetWorkActive(Asset $asset): bool
	{
		$metadata = $this->getAutomaticVideoAssetRefreshMetadata($asset);
		$activeMaxAge = $this->getAutomaticVideoAssetActiveMaxAge();
		foreach ($metadata['lockPaths'] as $lockPath) {
			$modifiedAt = @filemtime($lockPath);
			if (is_file($lockPath)
				&& $modifiedAt !== false
				&& time() - $modifiedAt <= $activeMaxAge
				&& $this->isProcessRunningFromLockFile($lockPath)
			) {
				return true;
			}
		}

		foreach ($metadata['statuses'] as $status) {
			if ((int)($status['assetId'] ?? 0) !== (int)$asset->id || !$this->isRecentVideoStatus($status, $activeMaxAge)) {
				continue;
			}
			if (in_array($status['status'] ?? null, ['queued', 'encoding'], true)
				|| in_array($status['posterStatus'] ?? null, ['queued', 'generating'], true)
			) {
				return true;
			}
		}

		return false;
	}

	protected function hasAutomaticVideoAssetStagingFiles(Asset $asset): bool
	{
		$activeMaxAge = $this->getAutomaticVideoAssetActiveMaxAge();
		foreach ($this->getAutomaticVideoAssetRefreshMetadata($asset)['publishTargets'] as $target) {
			foreach ($this->findFilesWithPrefix($target, '.part-') as $stagingPath) {
				$modifiedAt = @filemtime($stagingPath);
				if ($modifiedAt === false || time() - $modifiedAt <= $activeMaxAge) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Return whether automatic video work is configured, independent of host.
	 */
	public function isVideoAutomaticQueueConfigured(): bool
	{
		/** @var Settings $settings */
		$settings = Transcoder::$plugin->getSettings();

		return $this->isRuntimeEncodingEnabled()
			&& ($settings->queueVideosOnSave || $settings->queueVideosOnEntrySave)
			&& ($settings->enableVideoEncoding || $settings->enableVideoPosters);
	}

	/**
	 * Delete exact canonical and recognized legacy automatic video/poster files.
	 */
	protected function invalidateAutomaticVideoAssetOutput(Asset $asset): int
	{
		$paths = [];
		foreach ($this->getAutomaticVideoAssetRefreshMetadata($asset)['pathsByKind'] as $kind => $candidatePaths) {
			foreach ($candidatePaths as $path) {
				if (!is_file($path) && !is_link($path)) {
					continue;
				}
				if (!$this->isSafeAutomaticRefreshPath($path, $kind)) {
					throw new RuntimeException('Refusing to remove a Transcoder file outside its managed roots.');
				}
				if ($kind === 'output' && $this->isOutputOwnedByOtherAsset($asset, $path)) {
					Craft::warning('Transcoder kept ' . $path . ' because it belongs to another Asset with the same source filename.', __METHOD__);
					continue;
				}
				$paths[] = $path;
			}
		}

		$removed = 0;
		foreach (array_unique($paths) as $path) {
			if (!@unlink($path) && (is_file($path) || is_link($path))) {
				throw new RuntimeException('Unable to remove a managed Transcoder file.');
			}
			$removed++;
		}

		return $removed;
	}

	/**
	 * Compute exact canonical and Asset-ID-qualified legacy paths.
	 *
	 * @return array{pathsByKind: array<string, string[]>, lockPaths: string[], publishTargets: string[], statuses: array[]}
	 */
	protected function getAutomaticVideoAssetRefreshMetadata(Asset $asset): array
	{
		/** @var Settings $settings */
		$settings = Transcoder::$plugin->getSettings();
		$videoOptions = $settings['autoEncodeVideoOptions'] ?? [];
		$encodingOptions = $settings['autoEncodeEncodingOptions'] ?? [];
		$outputInfo = $this->getVideoOutputInfo($asset, $videoOptions, false);
		$statusKey = $this->getVideoStatusKey($asset, $videoOptions, $encodingOptions);
		$statusPath = $this->getVideoStatusPath($statusKey);
		$canonicalFilename = $outputInfo['canonicalFilename'] ?? $outputInfo['filename'];
		$canonicalOutput = $outputInfo['canonicalEncodedFile'] ?? $outputInfo['encodedFile'];
		$canonicalLock = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $canonicalFilename . '.lock';
		$canonicalProgress = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $canonicalFilename . '.progress';
		$pathsByKind = [
			'output' => [$canonicalOutput, $outputInfo['encodedFile']],
			'temporary' => [$canonicalLock, $canonicalProgress, $outputInfo['lockFile'], $outputInfo['progressFile']],
			'status' => [$statusPath],
		];
		$lockPaths = [$canonicalLock, $outputInfo['lockFile']];
		$publishTargets = [$canonicalOutput, $outputInfo['encodedFile']];
		$statuses = [$this->readVideoStatus($statusKey)];

		$posters = $this->getVideoPosterStatusDebug($asset);
		foreach ($posters as $poster) {
			if (!is_array($poster)) {
				continue;
			}
			$primaryFilename = $poster['primaryFilename'] ?? null;
			$destinationPath = $poster['destinationPath'] ?? null;
			if (is_string($primaryFilename) && is_string($destinationPath)) {
				$target = rtrim($destinationPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $primaryFilename;
				$pathsByKind['output'][] = $target;
				$publishTargets[] = $target;
			}
		}

		$resolvedVideoOptions = $this->coalesceOptions('defaultVideoOptions', $videoOptions);
		$videoEncoders = $settings['videoEncoders'];
		$encoder = $videoEncoders[$resolvedVideoOptions['videoEncoder']];
		$resolvedVideoOptions['fileSuffix'] = $encoder['fileSuffix'];
		$legacyStatusFilename = $this->getLegacyAssetIdVideoEncodedFilename($asset, $resolvedVideoOptions);
		$legacyStatusKey = 'video-' . sha1($legacyStatusFilename . JsonHelper::encode($encodingOptions));
		$resolvedVideoOptions['autoCropVideoBlackBars'] = (bool)$settings->autoCropVideoBlackBars;
		$legacyFilename = $this->getLegacyAssetIdVideoEncodedFilename($asset, $resolvedVideoOptions);
		$legacyStatus = $this->readVideoStatus($legacyStatusKey);
		$legacyIncluded = false;
		if ($legacyFilename !== $canonicalFilename) {
			$legacyIncluded = true;
			$legacyOutput = dirname($canonicalOutput) . DIRECTORY_SEPARATOR . $legacyFilename;
			$legacyLock = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $legacyFilename . '.lock';
			$legacyProgress = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $legacyFilename . '.progress';
			$pathsByKind['output'][] = $legacyOutput;
			$pathsByKind['temporary'][] = $legacyLock;
			$pathsByKind['temporary'][] = $legacyProgress;
			$pathsByKind['status'][] = $this->getVideoStatusPath($legacyStatusKey);
			$lockPaths[] = $legacyLock;
			$publishTargets[] = $legacyOutput;
			if (!empty($legacyStatus)) {
				$statuses[] = $legacyStatus;
			}

			foreach ($posters as $poster) {
				if (!is_array($poster) || !is_array($poster['options'] ?? null) || !is_string($poster['destinationPath'] ?? null)) {
					continue;
				}
				$legacyPosterFilename = $this->getLegacyAssetIdFilename(
					$asset,
					$poster['options'],
					$this->getThumbnailFilenameExcludeParams()
				);
				$legacyPoster = rtrim($poster['destinationPath'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $legacyPosterFilename;
				$pathsByKind['output'][] = $legacyPoster;
				$publishTargets[] = $legacyPoster;
			}
		}

		foreach ($publishTargets as $target) {
			foreach ($this->findFilesWithPrefix($target, '.part-') as $stagingPath) {
				$pathsByKind['output'][] = $stagingPath;
			}
		}
		$knownStatusPaths = [$statusPath];
		if ($legacyIncluded) {
			$knownStatusPaths[] = $this->getVideoStatusPath($legacyStatusKey);
		}
		foreach ($knownStatusPaths as $knownStatusPath) {
			foreach ($this->findFilesWithPrefix($knownStatusPath, '.tmp-') as $tempStatusPath) {
				$pathsByKind['status'][] = $tempStatusPath;
			}
		}

		return [
			'pathsByKind' => array_map(
				static fn(array $paths): array => array_values(array_unique($paths)),
				$pathsByKind
			),
			'lockPaths' => array_values(array_unique($lockPaths)),
			'publishTargets' => array_values(array_unique($publishTargets)),
			'statuses' => $statuses,
		];
	}

	/**
	 * Find literal filename-prefix matches without interpreting Asset names as globs.
	 *
	 * @return string[]
	 */
	protected function findFilesWithPrefix(string $target, string $suffixPrefix): array
	{
		$directory = dirname($target);
		$entries = @scandir($directory);
		if (!is_array($entries)) {
			return [];
		}

		$prefix = basename($target) . $suffixPrefix;
		$files = [];
		foreach ($entries as $entry) {
			if (!str_starts_with($entry, $prefix)) {
				continue;
			}
			$path = $directory . DIRECTORY_SEPARATOR . $entry;
			if (is_file($path) || is_link($path)) {
				$files[] = $path;
			}
		}

		return $files;
	}

	/**
	 * Verify an exact file path without following a symlink outside managed roots.
	 */
	protected function isSafeAutomaticRefreshPath(string $path, string $kind): bool
	{
		$path = FileHelper::normalizePath($path);
		/** @var Settings $settings */
		$settings = Transcoder::$plugin->getSettings();
		if ($kind === 'temporary') {
			$roots = [$this->getWorkDirectory(), sys_get_temp_dir()];
		} elseif ($kind === 'status') {
			$roots = [$this->getVideoStatusDirectory()];
		} elseif ($kind === 'output') {
			$roots = [];
			foreach (['default', 'video', 'thumbnail'] as $key) {
				if (!empty($settings->transcoderPaths[$key])) {
					$roots[] = (string)App::parseEnv($settings->transcoderPaths[$key]);
				}
			}
		} else {
			return false;
		}

		foreach ($roots as $root) {
			$root = rtrim(FileHelper::normalizePath($root), DIRECTORY_SEPARATOR);
			$realRoot = realpath($root);
			$realParent = realpath(dirname($path));
			if ($realRoot !== false
				&& $realParent !== false
				&& ($realParent === $realRoot || str_starts_with($realParent, $realRoot . DIRECTORY_SEPARATOR))
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Maximum age for one active automatic encode, poster, delay, or retry phase.
	 */
	protected function getAutomaticVideoAssetActiveMaxAge(): int
	{
		/** @var Settings $settings */
		$settings = Transcoder::$plugin->getSettings();
		$delay = max(
			0,
			(int)$settings->videoQueueDelaySeconds,
			(int)$settings->videoPosterQueueDelaySeconds,
			(int)$settings->videoEncodeRetryDelaySeconds,
			(int)$settings->videoPosterRetryDelaySeconds
		);

		return max(60, (int)$settings->videoQueueTtrSeconds + $delay + 60);
	}

	/**
	 * Allow the refresh job to outlive every configured encode or poster retry.
	 */
	protected function getAutomaticVideoAssetRefreshWaitSeconds(): int
	{
		/** @var Settings $settings */
		$settings = Transcoder::$plugin->getSettings();
		$ttr = max(1, (int)$settings->videoQueueTtrSeconds);
		$videoRetries = max(0, (int)$settings->videoEncodeMaxRetries);
		$posterRetries = max(0, (int)$settings->videoPosterMaxRetries);
		$videoWait = max(0, (int)$settings->videoQueueDelaySeconds)
			+ (($videoRetries + 1) * $ttr)
			+ ($videoRetries * max(0, (int)$settings->videoEncodeRetryDelaySeconds));
		$posterWait = max(0, (int)$settings->videoPosterQueueDelaySeconds)
			+ (($posterRetries + 1) * $ttr)
			+ ($posterRetries * max(0, (int)$settings->videoPosterRetryDelaySeconds));

		return $videoWait + $posterWait + 120;
	}

	/**
	 * Returns whether video queueing is enabled.
	 *
	 * @return bool
	 */
	public function isVideoQueueEnabled(): bool
	{
		return $this->isVideoAutomaticQueueConfigured()
			&& $this->canStartEncodingFromCurrentRequest();
	}

	/**
	 * Returns whether GIF queueing is enabled.
	 *
	 * @return bool
	 */
	public function isGifQueueEnabled(): bool
	{
		$settings = Transcoder::$plugin->getSettings();

		return $this->isRuntimeEncodingEnabled()
			&& $this->canStartEncodingFromCurrentRequest()
			&& ($settings->queueGifsOnSave || $settings->queueGifsOnEntrySave)
			&& $settings->enableGifEncoding;
	}

	/**
	 * Queue GIF encodes for all GIF assets found on an element.
	 *
	 * @param ElementInterface $element
	 * @return int
	 */
	public function queueGifEncodesForElement(ElementInterface $element): int
	{
		$settings = Transcoder::$plugin->getSettings();
		$fieldHandles = $settings['autoEncodeGifFieldHandles'] ?? [];
		$gifOptions = $settings['autoEncodeGifOptions'] ?? [];
		$assets = [];

		if (!empty($fieldHandles)) {
			foreach ($fieldHandles as $fieldHandle) {
				try {
					$this->collectGifAssets($element->getFieldValue($fieldHandle), $assets);
				} catch (Throwable $e) {
					Craft::warning('Unable to inspect Transcoder GIF field handle "' . $fieldHandle . '": ' . $e->getMessage(), __METHOD__);
				}
			}
		} else {
			$this->collectGifAssetsFromElement($element, $assets);
		}

		$queued = 0;
		$delaySeconds = max(0, (int)$settings->gifQueueDelaySeconds);
		foreach (array_values($assets) as $index => $asset) {
			$event = new TranscoderQueueEvent([
				'element' => $element,
				'assetId' => $asset->id,
				'videoOptions' => $gifOptions,
			]);
			$this->trigger(self::EVENT_BEFORE_QUEUE_GIF, $event);

			if (!$event->isValid) {
				continue;
			}

			$status = $this->queueGifEncode($asset, $event->videoOptions, $index * $delaySeconds);
			if (($status['status'] ?? null) === 'queued') {
				$queued++;
			}
		}

		return $queued;
	}

	/**
	 * Queue a single GIF encode.
	 *
	 * @param Asset $asset
	 * @param array $gifOptions
	 * @param int $delay
	 * @param bool $deferIfOriginalMissing
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function queueGifEncode(Asset $asset, array $gifOptions = [], int $delay = 0, bool $deferIfOriginalMissing = false): array
	{
		if (!$this->isRuntimeEncodingEnabled()) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}

		if (!$this->isGifAsset($asset)) {
			return [
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'Transcoder: asset is not a GIF',
			];
		}
		if ($this->isTemporaryUploadAsset($asset)) {
			return $this->getTemporaryUploadStatus('GIF');
		}
		if (!Transcoder::$plugin->getSettings()->enableGifEncoding) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}
		if (!$this->canStartEncodingFromCurrentRequest()) {
			return [
				'status' => 'pending',
				'url' => '',
				'progress' => 0,
				'info' => 'Encoding is not allowed on this server',
			];
		}

		// Serialize queue decisions per asset so concurrent requests cannot
		// queue two jobs that write the same GIF output.
		$queueLock = $this->acquireVideoQueueLock('gif-asset-' . $asset->id);
		try {
			$outputInfo = $this->getGifOutputInfo($asset, $gifOptions);
			$status = $this->getGifStatusData($asset, $gifOptions);
			$originalMissing = !$this->isAssetOriginalAvailable($asset);
			if ($originalMissing && !$deferIfOriginalMissing) {
				return $status;
			}

			if (($status['status'] ?? null) === 'ok' && is_file($outputInfo['encodedFile']) && filesize($outputInfo['encodedFile']) > 0) {
				return $status;
			}
			if (in_array($status['status'] ?? null, ['queued', 'encoding'], true)) {
				return $status;
			}

			$job = new EncodeGif([
				'assetId' => $asset->id,
				'gifOptions' => $gifOptions,
			]);
			$jobId = $this->pushQueueJob($job, $delay, $job->queueTtrSeconds);

			$status = [
				'status' => 'queued',
				'url' => '',
				'progress' => 0,
				'jobId' => $jobId,
				'delay' => $delay,
			];
			if ($originalMissing) {
				$status['info'] = 'Original GIF source is not reachable yet; queued a delayed retry';
			}
			$this->writeGifStatus($asset, $gifOptions, $status);

			return $status;
		} finally {
			$this->releaseVideoQueueLock($queueLock);
		}
	}

	/**
	 * Stop a running ffmpeg process for a video encode, if any.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @return void
	 * @throws InvalidConfigException
	 */
	public function terminateVideoEncode(Asset|string $filePath, array $videoOptions): void
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$outputInfo = $this->getVideoOutputInfo($filePath, $videoOptions, false);
		$this->terminateEncodeProcess($outputInfo['lockFile'] ?? null, $outputInfo['progressFile'] ?? null);
	}

	/**
	 * Stop a running ffmpeg process for a GIF encode, if any.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @return void
	 * @throws InvalidConfigException
	 */
	public function terminateGifEncode(Asset|string $filePath, array $gifOptions): void
	{
		$outputInfo = $this->getGifOutputInfo($filePath, $gifOptions);
		$this->terminateEncodeProcess($outputInfo['lockFile'] ?? null, $outputInfo['progressFile'] ?? null);
	}

	/**
	 * Return the queue-aware video status as a JSON string for Twig usage.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @param bool $queueIfMissing
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getVideoStatus(Asset|string $filePath, array $videoOptions = [], array $encodingOptions = [], bool $queueIfMissing = false, bool $includeDebug = false): string
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$status = $this->getVideoStatusData($filePath, $videoOptions, $encodingOptions);
		$missingPosters = $filePath instanceof Asset
			&& $this->isRuntimeEncodingEnabled()
			&& Transcoder::$plugin->getSettings()->enableVideoPosters
			&& $this->hasMissingVideoPosters($filePath);

		if ($queueIfMissing
			&& $filePath instanceof Asset
			&& $this->isRuntimeEncodingEnabled()
			&& $this->canStartEncodingFromCurrentRequest()
			&& (
				($status['status'] ?? null) === 'pending'
				|| (($status['status'] ?? null) === 'ok' && $missingPosters)
				|| (($status['status'] ?? null) === 'disabled' && $missingPosters)
			)
		) {
			$status = $this->queueVideoEncode($filePath, $videoOptions, $encodingOptions);
		}

		if ($includeDebug) {
			$status['debug'] = $this->getVideoStatusDebug($filePath, $videoOptions, $encodingOptions);
		}

		return JsonHelper::encode($status);
	}

	/**
	 * Return a URL that can be polled for queue-aware video status.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getVideoStatusUrl(Asset|string $filePath, array $videoOptions = [], array $encodingOptions = []): string
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		return UrlHelper::actionUrl('transcoder/default/video-status', [
			'key' => $this->getVideoStatusKey($filePath, $videoOptions, $encodingOptions),
		]);
	}

	/**
	 * Return queue-aware video status data.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function getVideoStatusData(Asset|string $filePath, array $videoOptions = [], array $encodingOptions = []): array
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		if (!$this->isRuntimeEncodingEnabled() || !Transcoder::$plugin->getSettings()->enableVideoEncoding) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}
		if ($filePath instanceof Asset && $this->isTemporaryUploadAsset($filePath)) {
			return $this->sanitizeVideoStatus($this->getTemporaryUploadStatus('video'));
		}

		$canStartEncoding = $this->canStartEncodingFromCurrentRequest();
		$outputInfo = $this->getVideoOutputInfo($filePath, $videoOptions, $canStartEncoding);
		if (!$canStartEncoding) {
			return $this->sanitizeVideoStatus($this->getReadOnlyVideoStatus($outputInfo));
		}

		$statusKey = $this->getVideoStatusKey($filePath, $videoOptions, $encodingOptions);
		$storedStatus = $this->readVideoStatus($statusKey);

		if (is_file($outputInfo['encodedFile'])
			&& filesize($outputInfo['encodedFile']) > 0
			&& (!is_file($outputInfo['lockFile']) || !$this->isProcessRunningFromLockFile($outputInfo['lockFile']))
		) {
			$failure = $this->getVideoEncodeFailure($outputInfo, $storedStatus);
			if ($failure) {
				$this->removeEncodeTempFiles($outputInfo['lockFile'], $outputInfo['progressFile']);
				@unlink($outputInfo['encodedFile']);
				$status = array_merge([
					'status' => 'error',
					'url' => '',
					'progress' => 0,
				], $failure);
				$this->writeVideoStatusByKey(
					$statusKey,
					$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
				);
				Craft::error($status['error'], __METHOD__);
				return $this->sanitizeVideoStatus($status);
			}
			@unlink($outputInfo['lockFile']);
			@unlink($outputInfo['progressFile']);
			$status = $this->buildCompletedVideoStatus($outputInfo, $storedStatus);
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
			);
			return $this->sanitizeVideoStatus($status);
		}

		if ($this->isEncodeLockStale($outputInfo['lockFile'], $outputInfo['progressFile'])) {
			$failure = $this->getVideoProcessCrashedFailure($outputInfo, $storedStatus);
			$this->terminateEncodeProcess($outputInfo['lockFile'], $outputInfo['progressFile']);
			$status = array_merge([
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'Encoding failed due to a server error (process crashed, ffmpeg error)',
			], $failure);
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
			);
			Craft::error('Transcoder: ffmpeg process died unexpectedly for ' . ($outputInfo['source'] ?? 'unknown'), __METHOD__);
			return $this->sanitizeVideoStatus($status);
		}

		if (is_file($outputInfo['lockFile'])) {
			$status = array_merge(
				[
					'status' => 'encoding',
					'url' => '',
					'progress' => 0,
				],
				!empty($storedStatus['ffmpegCommand']) ? ['ffmpegCommand' => $storedStatus['ffmpegCommand']] : [],
				!empty($storedStatus['watermarkWarning']) ? [
					'watermarkWarning' => $storedStatus['watermarkWarning'],
					'warning' => $storedStatus['watermarkWarning'],
				] : [],
				$this->getVideoPosterStatusFields($storedStatus),
				$this->getProgressData($outputInfo['filename'])
			);
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
			);
			return $this->sanitizeVideoStatus($status);
		}

		// Local lock checks above are cheap; only probe public URLs once no local encode is active.
		$remoteOutputInfo = $this->findRemoteEncodedVideoOutputInfo($outputInfo);
		if ($remoteOutputInfo !== null) {
			@unlink($remoteOutputInfo['lockFile']);
			@unlink($remoteOutputInfo['progressFile']);
			$status = $this->buildCompletedVideoStatus($remoteOutputInfo, $storedStatus, true);
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($remoteOutputInfo), $status))
			);
			Craft::info('Transcoder: encoded video found via public URL: ' . $remoteOutputInfo['publicUrl'], __METHOD__);
			return $this->sanitizeVideoStatus($status);
		}

		$activeStatus = $this->findActiveVideoStatusForFilenames($outputInfo['filenameCandidates'] ?? [$outputInfo['filename']], $statusKey);
		if (!empty($activeStatus)) {
			if ($outputInfo['originalExists'] && $this->isOriginalVideoSourceRetryStatus($activeStatus)) {
				Craft::info('Transcoder: ignoring queued source-retry status for ' . ($outputInfo['source'] ?? 'unknown') . ' because the original source is now reachable.', __METHOD__);
			} else {
				return $this->sanitizeVideoStatus($activeStatus);
			}
		}

		if ($filePath instanceof Asset) {
			$activeStatus = $this->findActiveVideoStatusForAsset(
				$filePath,
				$statusKey,
				true,
				true,
				$outputInfo['filenameCandidates'] ?? [$outputInfo['filename']]
			);
			if (!empty($activeStatus)) {
				if ($outputInfo['originalExists'] && $this->isOriginalVideoSourceRetryStatus($activeStatus)) {
					Craft::info('Transcoder: ignoring queued source-retry status for asset ' . $filePath->id . ' because the original source is now reachable.', __METHOD__);
				} else {
					return $this->sanitizeVideoStatus($activeStatus);
				}
			}
		}

		if (!empty($storedStatus) && ($storedStatus['status'] ?? null) === 'ok') {
			$storedStatus = [];
		}

		if (!empty($storedStatus)
			&& ($storedStatus['status'] ?? null) === 'encoding'
			&& !is_file($outputInfo['encodedFile'])
			&& !is_file($outputInfo['lockFile'])
		) {
			if (!empty($storedStatus['lockFile'])) {
				@unlink($storedStatus['lockFile']);
			}
			if (!empty($storedStatus['progressFile'])) {
				@unlink($storedStatus['progressFile']);
			}
			$storedStatus = [];
		}

		if (!empty($storedStatus)
			&& ($storedStatus['status'] ?? null) === 'queued'
			&& !$this->isRecentVideoStatus($storedStatus, 1800)
		) {
			$storedStatus = [];
		}

		if (!empty($storedStatus)
			&& $outputInfo['originalExists']
			&& in_array($storedStatus['status'] ?? null, ['queued', 'encoding'], true)
			&& $this->isOriginalVideoSourceRetryStatus($storedStatus)
		) {
			Craft::info('Transcoder: clearing stored source-retry status for ' . ($outputInfo['source'] ?? 'unknown') . ' because the original source is now reachable.', __METHOD__);
			$storedStatus = [];
		}

		if (!empty($storedStatus)) {
			return $this->sanitizeVideoStatus($storedStatus);
		}

		if (!$outputInfo['originalExists']) {
			return $this->sanitizeVideoStatus([
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'Transcoder: original video not found at ' . ($outputInfo['source'] ?? 'unknown'),
			]);
		}

		return $this->sanitizeVideoStatus([
			'status' => 'pending',
			'url' => '',
			'progress' => 0,
		]);
	}

	/**
	 * Write queue-aware video status for a file.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $status
	 * @param array $encodingOptions
	 * @throws InvalidConfigException
	 */
	public function writeVideoStatus(Asset|string $filePath, array $videoOptions, array $status, array $encodingOptions = []): void
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$statusKey = $this->getVideoStatusKey($filePath, $videoOptions, $encodingOptions);
		$writeLock = $this->acquireVideoQueueLock('status-' . $statusKey);
		try {
			$outputInfo = $this->getVideoOutputInfo($filePath, $videoOptions);
			$storedStatus = $this->readVideoStatus($statusKey);
			// Poster fields are owned by poster jobs; the copy read under this lock
			// is newer than any poster fields carried in a status read earlier.
			$status = array_merge($status, $this->getVideoPosterStatusFields($storedStatus));
			unset($status['statusOwner']);
			$status = array_merge($this->getVideoStatusStorageInfo($outputInfo), $status);
			$status = $this->addAssetStatusInfo($filePath, $status);

			$this->writeVideoStatusByKey($statusKey, $status);
		} finally {
			$this->releaseVideoQueueLock($writeLock);
		}
	}

	/**
	 * Write poster generation status without erasing current video progress.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $status
	 * @param array $encodingOptions
	 * @throws InvalidConfigException
	 */
	public function writeVideoPosterStatus(Asset|string $filePath, array $videoOptions, array $status, array $encodingOptions = []): void
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$statusKey = $this->getVideoStatusKey($filePath, $videoOptions, $encodingOptions);
		$writeLock = $this->acquireVideoQueueLock('status-' . $statusKey);
		try {
			$outputInfo = $this->getVideoOutputInfo($filePath, $videoOptions);
			$storedStatus = $this->readVideoStatus($statusKey);

			// Never let poster progress overwrite the state of a video encode that
			// is queued, running or finished; only fill in the shared fields when
			// no video work owns them.
			$videoOwnsStatus = in_array($storedStatus['status'] ?? null, ['queued', 'encoding', 'ok'], true)
				&& ($storedStatus['statusOwner'] ?? 'video') !== 'poster';
			if ($videoOwnsStatus) {
				$status = array_diff_key(
					$status,
					array_flip(['status', 'url', 'progress', 'error', 'info', 'jobId', 'warning'])
				);
			} elseif (array_key_exists('status', $status)) {
				$status['statusOwner'] = 'poster';
			}

			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo(
					$filePath,
					array_merge($this->getVideoStatusStorageInfo($outputInfo), $storedStatus, $status)
				)
			);
		} finally {
			$this->releaseVideoQueueLock($writeLock);
		}
	}

	/**
	 * Return the stable status key for a video/options pair.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getVideoStatusKey(Asset|string $filePath, array $videoOptions = [], array $encodingOptions = []): string
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$videoOptions = $this->coalesceOptions('defaultVideoOptions', $videoOptions);
		$settings = Transcoder::$plugin->getSettings();
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$videoOptions['videoEncoder']];
		$videoOptions['fileSuffix'] = $thisEncoder['fileSuffix'];

		return 'video-' . sha1(
			$this->getVideoEncodedFilename($filePath, $videoOptions)
			. JsonHelper::encode($this->normalizeEncodingOptions($encodingOptions))
		);
	}

	/**
	 * Keep only supported encoding options so arbitrary input cannot create
	 * unbounded status keys.
	 *
	 * @param array $encodingOptions
	 * @return array
	 */
	public function normalizeEncodingOptions(array $encodingOptions): array
	{
		return array_key_exists('watermark', $encodingOptions)
			? ['watermark' => (bool)$encodingOptions['watermark']]
			: [];
	}

	/**
	 * Normalize asset or path into either a usable URL or local path.
	 */
	private function normalizeFilePath(string|Asset $input): array
	{
		if ($input instanceof Asset) {
			if ($input->id && isset($this->videoSourcePathOverrides[(int)$input->id])) {
				return ['path' => $this->videoSourcePathOverrides[(int)$input->id]];
			}

			$filePath = $this->getAssetPath($input);
			if ($filePath !== '' && !$this->isUrl($filePath) && file_exists($filePath)) {
				return ['path' => $filePath];
			}

			$url = $this->isUrl($filePath) ? $filePath : ($input->getUrl() ?? '');
			$url = $this->normalizeSiteUrl($url);
			return ['url' => $url];
		}

		$input = (string)App::parseEnv($input);
		if ($this->isUrl($input)) {
			return ['url' => $input];
		}

		if (file_exists($input)) {
			return ['path' => $input];
		}

		return ['url' => $this->normalizeSiteUrl($input)];
	}

	/**
	 * Resolve an unambiguous Asset URL/path to its Asset so integrations using
	 * `asset.url` receive the same canonical derivative as Asset callers.
	 */
	protected function resolveVideoAssetInput(Asset|string $input): Asset|string
	{
		if ($input instanceof Asset) {
			return $input;
		}

		$reference = trim((string)App::parseEnv($input));
		$cacheKey = sha1($reference);
		if (array_key_exists($cacheKey, $this->resolvedVideoAssetInputs)) {
			return $this->resolvedVideoAssetInputs[$cacheKey];
		}
		$referencePath = parse_url($reference, PHP_URL_PATH);
		$referencePath = is_string($referencePath) && $referencePath !== '' ? $referencePath : $reference;
		$filename = rawurldecode(basename(str_replace('\\', '/', $referencePath)));
		if ($filename === '') {
			return $input;
		}

		try {
			$candidates = Asset::find()
				->filename(Db::escapeParam($filename))
				->kind(Asset::KIND_VIDEO)
				->status(null)
				->all();
		} catch (Throwable) {
			return $input;
		}

		$referenceIdentities = $this->getVideoSourceReferenceIdentities($reference);
		$exactMatches = [];
		$pathMatches = [];
		foreach ($candidates as $candidate) {
			if (!$candidate->id) {
				continue;
			}

			$candidateReferences = [];
			try {
				$candidateReferences[] = $candidate->getUrl();
			} catch (Throwable) {
			}
			try {
				$candidateReferences[] = $this->getAssetPath($candidate);
			} catch (Throwable) {
			}

			foreach ($candidateReferences as $candidateReference) {
				if (!is_string($candidateReference) || $candidateReference === '') {
					continue;
				}
				$candidateIdentities = $this->getVideoSourceReferenceIdentities($candidateReference);
				if ($referenceIdentities['exact'] !== '' && hash_equals($referenceIdentities['exact'], $candidateIdentities['exact'])) {
					$exactMatches[(int)$candidate->id] = $candidate;
				}
				if ($referenceIdentities['path'] !== '' && hash_equals($referenceIdentities['path'], $candidateIdentities['path'])) {
					$pathMatches[(int)$candidate->id] = $candidate;
				}
			}
		}

		if (count($exactMatches) === 1) {
			$resolved = array_values($exactMatches)[0];
			$this->cacheResolvedVideoAssetInput($cacheKey, $resolved);
			return $resolved;
		}
		if (empty($exactMatches) && count($pathMatches) === 1) {
			$resolved = array_values($pathMatches)[0];
			$this->cacheResolvedVideoAssetInput($cacheKey, $resolved);
			return $resolved;
		}

		return $input;
	}

	private function cacheResolvedVideoAssetInput(string $key, Asset $asset): void
	{
		if (count($this->resolvedVideoAssetInputs) >= 256) {
			array_shift($this->resolvedVideoAssetInputs);
		}
		$this->resolvedVideoAssetInputs[$key] = $asset;
	}

	/**
	 * @return array{exact: string, path: string}
	 */
	private function getVideoSourceReferenceIdentities(string $reference): array
	{
		$reference = trim((string)App::parseEnv($reference));
		if ($reference === '') {
			return ['exact' => '', 'path' => ''];
		}
		if (!$this->isUrl($reference) && file_exists($reference)) {
			$path = str_replace('\\', '/', realpath($reference) ?: $reference);
			return ['exact' => 'file:' . $path, 'path' => ''];
		}

		$url = $this->isUrl($reference) ? $reference : $this->normalizeSiteUrl($reference);
		$parts = parse_url($url);
		if (!is_array($parts)) {
			return ['exact' => '', 'path' => ''];
		}

		$path = rawurldecode((string)($parts['path'] ?? '/'));
		$path = preg_replace('~/+~', '/', '/' . ltrim($path, '/')) ?: '/';
		$host = strtolower((string)($parts['host'] ?? ''));
		$port = isset($parts['port']) ? ':' . $parts['port'] : '';

		return [
			'exact' => $host !== '' ? 'url:' . $host . $port . $path : '',
			'path' => 'url-path:' . $path,
		];
	}

	/**
	 * Normalize a root-relative or relative asset URL to an absolute site URL.
	 *
	 * @param string|null $url
	 * @return string
	 */
	private function normalizeSiteUrl(?string $url): string
	{
		$url = trim((string)App::parseEnv($url ?? ''));
		if ($url === '' || $this->isUrl($url)) {
			return $url;
		}

		$siteUrl = Craft::$app->getSites()->getCurrentSite()->getBaseUrl();

		return rtrim($siteUrl, '/') . '/' . ltrim($url, '/');
	}


	/**
	 * Returns true if a string is a valid URL
	 *
	 */
	private function isUrl(string $url): bool
	{
		return filter_var($url, FILTER_VALIDATE_URL) !== false;
	}

	/**
	 * Returns a subfolder name based on the provided file path and settings.
	 *
	 * - If `$filePath` is an `Asset` and `createSubfolders` is enabled in settings, 
	 *   the folder path from the asset will be used.
	 * - If `subfolderUrlSegment` is set in settings and `$filePath` is a string (URL), 
	 *   the corresponding segment will be returned.
	 *
	 * @param string|Asset $filePath The file path or an Asset object
	 * @return string The subfolder name, with a trailing slash if found, or an empty string
	 */
	function getSubfolderFromPath(string|Asset $filePath): string
	{
		$settings = Transcoder::$plugin->getSettings();

		// Case: filePath is an Asset and subfolders are enabled
		if (($filePath instanceof Asset) && !empty($settings['createSubfolders'])) {
			return $filePath->folderPath ?? '';
		}

		// Case: extract subfolder from URL segment
		if (!empty($settings['subfolderUrlSegment']) && is_string($filePath)) {
			$urlPath = parse_url($filePath, PHP_URL_PATH); // Extract the path part
			$segments = array_values(array_filter(explode('/', $urlPath))); // Clean up and reindex

			$index = $settings['subfolderUrlSegment'] - 1; // Convert to zero-based index
			return isset($segments[$index]) ? $segments[$index] . '/' : '';
		}

		return '';
	}

	/**
	 * Return the media-specific output path and URL, with an optional subfolder.
	 *
	 * @param string $mediaType
	 * @param string $subfolder
	 * @return array{path: string, url: string}
	 */
	protected function getMediaOutputLocation(string $mediaType, string $subfolder = ''): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$path = $settings['transcoderPaths'][$mediaType] ?? $settings['transcoderPaths']['default'];
		$url = $settings['transcoderUrls'][$mediaType] ?? $settings['transcoderUrls']['default'];
		$path = rtrim((string)App::parseEnv($path), '/\\') . DIRECTORY_SEPARATOR;
		$url = rtrim((string)App::parseEnv($url), '/');

		$subfolder = trim(str_replace('\\', '/', $subfolder), '/');
		if ($subfolder !== '') {
			$path .= str_replace('/', DIRECTORY_SEPARATOR, $subfolder) . DIRECTORY_SEPARATOR;
			$url .= '/' . $subfolder;
		}

		return [
			'path' => $path,
			'url' => $url,
		];
	}

	/**
	 * Checks if a remote file exists via HTTP.
	 *
	 * @param string $url The URL to check.
	 * @param int $attempts
	 * @param int $delaySeconds
	 * @param int $timeoutSeconds
	 * @return bool True if the file exists, false otherwise.
	 */
	private function doesRemoteFileExist(
		string $url,
		int $attempts = 1,
		int $delaySeconds = 0,
		int $timeoutSeconds = self::REMOTE_FILE_EXISTS_TIMEOUT_SECONDS
	): bool
	{
		// Bail early if not a valid absolute URL
		if (!filter_var($url, FILTER_VALIDATE_URL)) {
			return false;
		}

		// Add custom params to the url
		$url = $this->addCustomParams($url);

		$attempts = max(1, $attempts);
		$delaySeconds = max(0, $delaySeconds);
		$timeoutSeconds = max(1, $timeoutSeconds);
		for ($attempt = 1; $attempt <= $attempts; $attempt++) {
			if ($this->remoteHeadExists($url, $timeoutSeconds)) {
				return true;
			}

			if ($attempt < $attempts && $delaySeconds > 0) {
				sleep($delaySeconds);
			}
		}

		return false;
	}

	/**
	 * Execute a single timeout-bounded remote HEAD check.
	 *
	 * @param string $url
	 * @param int $timeoutSeconds
	 * @return bool
	 */
	private function remoteHeadExists(string $url, int $timeoutSeconds): bool
	{
		$allowedStatusCodes = [200, 206, 302, 303, 307, 308];

		if (function_exists('curl_init')) {
			$curl = curl_init($url);
			if ($curl !== false) {
				curl_setopt_array($curl, [
					CURLOPT_NOBODY => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_FOLLOWLOCATION => true,
					CURLOPT_MAXREDIRS => 3,
					CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
					CURLOPT_TIMEOUT => $timeoutSeconds,
					CURLOPT_USERAGENT => 'Craft Transcoder',
				]);
				curl_exec($curl);
				$statusCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
				curl_close($curl);

				return in_array($statusCode, $allowedStatusCodes, true);
			}
		}

		$context = stream_context_create([
			'http' => [
				'method' => 'HEAD',
				'timeout' => $timeoutSeconds,
				'ignore_errors' => true,
				'follow_location' => 1,
				'max_redirects' => 3,
				'header' => "User-Agent: Craft Transcoder\r\n",
			],
		]);
		$headers = @get_headers($url, true, $context);
		if (!$headers || empty($headers[0])) {
			return false;
		}

		$statusLine = (string)(is_array($headers[0]) ? end($headers[0]) : $headers[0]);

		return preg_match('/\s(' . implode('|', $allowedStatusCodes) . ')\s/', $statusLine) === 1;
	}

	/**
	 * Adds direct=1 param to url, so secure url check on nginx server is skipped
	 * Also add nocache=1, so cloudflare does not cache it // you have to setup this rule on cloudflare for your domain
	 *
	 * @param string $url The URL to check.
	 * @return string $url 
	 */
	private function addCustomParams(string $url): string
	{
		$parsedUrl = parse_url($url);

		// Parse existing query parameters
		parse_str($parsedUrl['query'] ?? '', $queryParams);

		// Add or update `is_skoften=true`
		$queryParams['direct'] = '1';
		$queryParams['nocache'] = '1';

		// Build the new query string
		$newQueryString = http_build_query($queryParams);

		// Reconstruct the full URL
		$newUrl = $parsedUrl['scheme'] . '://' . $parsedUrl['host'];

		if (isset($parsedUrl['port'])) {
			$newUrl .= ':' . $parsedUrl['port'];
		}

		$newUrl .= $parsedUrl['path'];
		$newUrl .= '?' . $newQueryString;

		if (isset($parsedUrl['fragment'])) {
			$newUrl .= '#' . $parsedUrl['fragment'];
		}

		return $newUrl;
	}

	/**
	 * Returns a URL to a video thumbnail
	 *
	 * @param Asset|string $filePath path to the original video or an Asset
	 * @param array $thumbnailOptions of options for the thumbnail
	 * @param bool $generate whether the thumbnail should be
	 *                                 generated if it doesn't exists
	 * @param bool $asPath Whether we should return a path or not
	 * @param bool $synchronous Whether ffmpeg should run synchronously
	 *
	 * @return string|false|null URL or path of the video thumbnail
	 * @throws InvalidConfigException
	 */
	public function getVideoThumbnailUrl(Asset|string $filePath, array $thumbnailOptions, bool $generate = true, bool $asPath = false, bool $synchronous = false): string|false|null
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		if ($generate && !$this->isRuntimeEncodingEnabled()) {
			return false;
		}

		$result = null;
		$settings = Transcoder::$plugin->getSettings();
		$subfolder = $this->getSubfolderFromPath($filePath);

		// --- Normalize input (same as getVideoUrl) ---
		$normalized = $this->normalizeFilePath($filePath);
		$filePathResolved = null;

		if (isset($normalized['url'])) {
			// Remote or site-relative URL (normalized to full URL)
			$filePathResolved = $normalized['url'];
		} elseif (isset($normalized['path'])) {
			// Local filesystem path
			$filePathResolved = $normalized['path'];
		}

		$hasAssetIdentity = $filePath instanceof Asset && $filePath->id;
		if (!empty($filePathResolved) || $hasAssetIdentity) {
			// Destination path & public URL base
			$outputLocation = $this->getMediaOutputLocation('thumbnail', $subfolder);
			$destThumbnailPath = $outputLocation['path'];
			$urlBase = $outputLocation['url'];

			// Options
			$thumbnailOptions = $this->coalesceOptions('defaultThumbnailOptions', $thumbnailOptions);

			// Build the file name. Poster handles and visual generation toggles should
			// not change poster filenames; time/size/aspect options already separate them.
			$primaryThumbnailFile = $this->getFilename(
				$filePath instanceof Asset ? $filePath : $filePathResolved,
				$thumbnailOptions,
				$this->getThumbnailFilenameExcludeParams()
			);
			$destThumbnailFile = $primaryThumbnailFile;
			$destThumbnailFile = $this->getExistingThumbnailFilenameCandidate(
				$destThumbnailPath,
				$filePath,
				$filePathResolved,
				$thumbnailOptions,
				$destThumbnailFile
			);
			if ($destThumbnailFile !== $primaryThumbnailFile) {
				Craft::info('Transcoder: using existing legacy video poster/thumbnail filename ' . $destThumbnailFile . ' for ' . $filePathResolved, __METHOD__);
			}

			// Public URL
			$publicUrl = $urlBase . '/' . $destThumbnailFile;
			$destThumbnailFilePath = $destThumbnailPath . $destThumbnailFile;

			if (is_file($destThumbnailFilePath) && filesize($destThumbnailFilePath) > 0) {
				return $asPath ? $destThumbnailFilePath : $publicUrl;
			}

			// A read-only frontend may not be able to resolve a private source, but it
			// can still discover the exact Asset-owned poster through its public URL.
			if (!$asPath && $this->doesRemoteFileExist($publicUrl)) {
				return $publicUrl;
			}

			if (empty($filePathResolved)) {
				return false;
			}

			// Stop before building the ffmpeg command: clamping the seek time runs
			// ffprobe against the source, which is wasted (and slow for remote or
			// missing sources) on every read-only lookup.
			if (!$generate) {
				Craft::info('Thumbnail does not exist, but not asked to generate it: ' . $filePathResolved, __METHOD__);
				return false;
			}

			// Build the ffmpeg command
			$ffmpegCmd = $settings['ffmpegPath']
				. $this->getFfmpegInputArgs($filePathResolved)
				. ' -vcodec mjpeg'
				. ' -vframes 1';

			// Adjust scaling
			$ffmpegCmd = $this->addScalingFfmpegArgs($thumbnailOptions, $ffmpegCmd);

			// Set timecode
			if (!empty($thumbnailOptions['timeInSecs'])) {
				$seekTime = $this->getSafeVideoThumbnailSeekTime($filePathResolved, (float)$thumbnailOptions['timeInSecs']);
				$ffmpegCmd .= ' -ss ' . escapeshellarg($this->formatFfmpegTimecode($seekTime));
			}

			// Ensure directory exists
			if (!is_dir($destThumbnailPath)) {
				try {
					FileHelper::createDirectory($destThumbnailPath);
				} catch (Exception $e) {
					Craft::error($e->getMessage(), __METHOD__);
				}
			}

			// Destination file path
			$destThumbnailPath = $destThumbnailFilePath;

			// Publish only complete posters.
			$stagedThumbnailPath = $destThumbnailPath . '.part-' . bin2hex(random_bytes(8));
			$ffmpegCmd .= ' -f image2 -y ' . escapeshellarg($stagedThumbnailPath)
				. ' && mv -f ' . escapeshellarg($stagedThumbnailPath) . ' ' . escapeshellarg($destThumbnailPath);
			$thumbnailWorkerCommand = '( ' . $ffmpegCmd
				. '; result=$?; if [ "$result" -ne 0 ]; then rm -f ' . escapeshellarg($stagedThumbnailPath)
				. '; fi; exit "$result" )';

			// Generate thumbnail if not exists
			if (!file_exists($destThumbnailPath)) {
				Craft::info(
					'Transcoder: video poster/thumbnail file does not exist, checked candidates before generation: '
					. JsonHelper::encode($this->getThumbnailCandidateDebug($filePath, $filePathResolved, $thumbnailOptions, dirname($destThumbnailPath) . DIRECTORY_SEPARATOR)),
					__METHOD__
				);

				if ($synchronous) {
					$shellOutput = $this->executeShellCommand($thumbnailWorkerCommand . ' 2>&1');
					Craft::info($ffmpegCmd, __METHOD__);

					if (!file_exists($destThumbnailPath) || filesize($destThumbnailPath) === 0) {
						$message = 'Video poster generation failed for ' . $filePathResolved
							. "\n\nFFmpeg command:\n" . $ffmpegCmd
							. "\n\nFFmpeg log:\n" . trim($shellOutput);
						Craft::error($message, __METHOD__);
						throw new \RuntimeException($message);
					}
				} else {
					$shellOutput = $this->executeShellCommand($thumbnailWorkerCommand . ' >/dev/null 2>/dev/null &');
					Craft::info($ffmpegCmd, __METHOD__);
				}

				if (!file_exists($destThumbnailPath)) {
					return false;
				}
			}

			// Return path or URL
			if ($asPath) {
				$result = $destThumbnailPath;
			} else {
				$result = $publicUrl;
			}
		}

		return $result;
	}

	/**
	 * Clamp poster seek time to a real frame inside the source duration.
	 *
	 * @param Asset|string $filePath
	 * @param float $requestedTime
	 * @return float
	 * @throws InvalidConfigException
	 */
	protected function getSafeVideoThumbnailSeekTime(Asset|string $filePath, float $requestedTime): float
	{
		$requestedTime = max(0.0, $requestedTime);
		$fileInfo = $this->getFileInfo($filePath, true) ?? [];
		$duration = isset($fileInfo['duration']) && is_numeric($fileInfo['duration'])
			? (float)$fileInfo['duration']
			: 0.0;

		if ($duration <= 0) {
			return $requestedTime;
		}

		$padding = min(0.25, max(0.05, $duration * 0.05));
		$safeMax = max(0.0, $duration - $padding);
		$seekTime = min($requestedTime, $safeMax);

		if ($seekTime < $requestedTime) {
			Craft::info(
				'Transcoder: clamped video poster timestamp from '
				. $requestedTime
				. 's to '
				. $seekTime
				. 's for '
				. $filePath
				. ' because source duration is '
				. $duration
				. 's',
				__METHOD__
			);
		}

		return $seekTime;
	}

	/**
	 * Format seconds as an ffmpeg timecode with millisecond precision.
	 *
	 * @param float $seconds
	 * @return string
	 */
	protected function formatFfmpegTimecode(float $seconds): string
	{
		$totalMilliseconds = (int)floor(max(0.0, $seconds) * 1000);
		$hours = intdiv($totalMilliseconds, 3600000);
		$totalMilliseconds %= 3600000;
		$minutes = intdiv($totalMilliseconds, 60000);
		$totalMilliseconds %= 60000;
		$wholeSeconds = intdiv($totalMilliseconds, 1000);
		$milliseconds = $totalMilliseconds % 1000;

		return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $wholeSeconds, $milliseconds);
	}

	/**
	 * Return a configured poster URL, or an empty string if it has not been generated.
	 *
	 * @param Asset|string $filePath
	 * @param string $formatHandle
	 * @param bool $generate
	 * @param bool $synchronous
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getVideoPosterUrl(Asset|string $filePath, string $formatHandle, bool $generate = false, bool $synchronous = false): string
	{
		if (!$this->isRuntimeEncodingEnabled() || !Transcoder::$plugin->getSettings()->enableVideoPosters) {
			return '';
		}
		if ($generate && !$this->canStartEncodingFromCurrentRequest()) {
			Craft::info('Transcoder: video poster generation not started because this server is not allowed to start encode work.', __METHOD__);
			return '';
		}

		$formats = $this->getVideoPosterFormats();
		if (!array_key_exists($formatHandle, $formats)) {
			return '';
		}

		$options = $this->coalesceOptions('defaultThumbnailOptions', $formats[$formatHandle]);
		$options['posterFormat'] = $formatHandle;
		$options['preventBlackBars'] = (bool)Transcoder::$plugin->getSettings()->preventVideoPosterBlackBars;

		$url = $this->getVideoThumbnailUrl($filePath, $options, $generate, false, $synchronous);

		return is_string($url) ? $url : '';
	}

	/**
	 * Return configured poster URLs keyed by format handle.
	 *
	 * @param Asset|string $filePath
	 * @param bool $generate
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function getVideoPosterUrls(Asset|string $filePath, bool $generate = false): array
	{
		$result = [];
		foreach ($this->getVideoPosterFormats() as $formatHandle => $format) {
			$result[$formatHandle] = $this->getVideoPosterUrl($filePath, $formatHandle, $generate);
		}

		return $result;
	}

	/**
	 * Return debug data for configured video poster files.
	 *
	 * @param Asset|string $filePath
	 * @return array
	 */
	public function getVideoPosterDebug(Asset|string $filePath): array
	{
		return $this->getVideoPosterStatusDebug($this->resolveVideoAssetInput($filePath));
	}

	/**
	 * Generate all configured poster formats for a video.
	 *
	 * @param Asset|string $filePath
	 * @param callable|null $progressCallback
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function generateVideoPosters(Asset|string $filePath, ?callable $progressCallback = null): array
	{
		$result = [];
		$formats = $this->getVideoPosterFormats();
		$total = count($formats);
		$current = 0;

		foreach ($formats as $formatHandle => $format) {
			$current++;
			if ($progressCallback !== null) {
				$progressCallback($formatHandle, $current, $total);
			}

			$result[$formatHandle] = $this->getVideoPosterUrl($filePath, $formatHandle, true, true);
		}

		return $result;
	}

	/**
	 * Return whether any configured poster is missing.
	 *
	 * @param Asset|string $filePath
	 * @return bool
	 * @throws InvalidConfigException
	 */
	protected function hasMissingVideoPosters(Asset|string $filePath): bool
	{
		foreach ($this->getVideoPosterUrls($filePath) as $url) {
			if ($url === '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return normalized poster format rows for the settings UI.
	 *
	 * @return array
	 */
	public function getVideoPosterFormatRows(): array
	{
		$rows = [];
		foreach ($this->getVideoPosterFormats() as $handle => $format) {
			$rows[] = [
				'handle' => $handle,
				'width' => $format['width'] ?? '',
				'height' => $format['height'] ?? '',
				'timeInSecs' => $format['timeInSecs'] ?? '',
			];
		}

		return $rows;
	}

	/**
	 * Return configured poster formats keyed by handle.
	 *
	 * @return array
	 */
	protected function getVideoPosterFormats(): array
	{
		$formats = Transcoder::$plugin->getSettings()->videoPosterFormats;
		$result = [];

		foreach ($formats as $key => $format) {
			if (!is_array($format)) {
				continue;
			}

			$handle = is_string($key) ? $key : ($format['handle'] ?? '');
			$handle = trim((string)$handle);
			if ($handle === '') {
				continue;
			}

			$options = [];
			foreach (['width', 'height', 'timeInSecs'] as $optionKey) {
				if (isset($format[$optionKey]) && $format[$optionKey] !== '') {
					$options[$optionKey] = (int)$format[$optionKey];
				}
			}

			$result[$handle] = $options;
		}

		return $result;
	}

	/**
	 * Returns a URL to the transcoded audio file or "" if it doesn't exist
	 * (at which time it will create it).
	 *
	 * @param Asset|string $filePath path to the original audio file -OR- an Asset
	 * @param array $audioOptions array of options for the audio file
	 *
	 * @return string       URL of the transcoded audio file or ""
	 * @throws InvalidConfigException
	 */
	public function getAudioUrl(Asset|string $filePath, array $audioOptions): string
	{
		$result = '';
		$settings = Transcoder::$plugin->getSettings();
		$subfolder = '';

		// Subfolder check
		$subfolder = $this->getSubfolderFromPath($filePath);

		// Asset path
		$filePath = $this->getAssetPath($filePath);

		if (!empty($filePath)) {
			$destAudioPath = ($settings['transcoderPaths']['audio'] ?? $settings['transcoderPaths']['default']) . $subfolder;
			$destAudioPath = App::parseEnv($destAudioPath);

			$audioOptions = $this->coalesceOptions('defaultAudioOptions', $audioOptions);

			// Get the audio encoder presets to use
			$audioEncoders = $settings['audioEncoders'];
			$thisEncoder = $audioEncoders[$audioOptions['audioEncoder']];

			$audioOptions['fileSuffix'] = $thisEncoder['fileSuffix'];

			// Build the basic command for ffmpeg
			$ffmpegCmd = $settings['ffmpegPath']
				. $this->getFfmpegInputArgs($filePath)
				. ' -acodec ' . $thisEncoder['audioCodec']
				. ' ' . $thisEncoder['audioCodecOptions']
				. ' -bufsize 1000k'
				. ' -vn'
				. ' -threads ' . $thisEncoder['threads'];

			// Set the bitrate if desired
			if (!empty($audioOptions['audioBitRate'])) {
				$ffmpegCmd .= ' -b:a ' . escapeshellarg((string)$audioOptions['audioBitRate']);
			}
			// Set the sample rate if desired
			if (!empty($audioOptions['audioSampleRate'])) {
				$ffmpegCmd .= ' -ar ' . escapeshellarg((string)$audioOptions['audioSampleRate']);
			}
			// Set the audio channels if desired
			if (!empty($audioOptions['audioChannels'])) {
				$ffmpegCmd .= ' -ac ' . escapeshellarg((string)$audioOptions['audioChannels']);
			}
			$ffmpegCmd .= ' ' . $thisEncoder['audioCodecOptions'];

			if (!empty($audioOptions['seekInSecs'])) {
				$ffmpegCmd .= ' -ss ' . escapeshellarg((string)$audioOptions['seekInSecs']);
			}

			if (!empty($audioOptions['timeInSecs'])) {
				$ffmpegCmd .= ' -t ' . escapeshellarg((string)$audioOptions['timeInSecs']);
			}

			// Create the directory if it isn't there already
			if (!is_dir($destAudioPath)) {
				try {
					FileHelper::createDirectory($destAudioPath);
				} catch (Exception $e) {
					Craft::error($e->getMessage(), __METHOD__);
				}
			}

			$destAudioFile = $this->getFilename($filePath, $audioOptions);

			// File to store the audio encoding progress in
			$progressFile = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destAudioFile . '.progress';

			// Assemble the destination path and final ffmpeg command
			$destAudioPath .= $destAudioFile;
			// Handle the `stripMetadata` setting
			$stripMetadata = false;
			if (!empty($audioOptions['stripMetadata'])) {
				$stripMetadata = $audioOptions['stripMetadata'];
			}
			if ($stripMetadata) {
				$ffmpegCmd .= ' -map_metadata -1 ';
			}
			// Add the file format
			$ffmpegCmd .= ' -f '
				. $thisEncoder['fileFormat']
				. ' -y ' . escapeshellarg($destAudioPath);
			// Handle the `synchronous` setting
			$synchronous = false;
			if (!empty($audioOptions['synchronous'])) {
				$synchronous = $audioOptions['synchronous'];
			}
			if (!$synchronous) {
				$ffmpegCmd .= ' 1> ' . escapeshellarg($progressFile) . ' 2>&1 & echo $!';
				// Make sure there isn't a lockfile for this audio file already
				$lockFile = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destAudioFile . '.lock';
				$oldPid = @file_get_contents($lockFile);
				if ($oldPid !== false) {
					$oldPid = trim($oldPid);
					if (ctype_digit($oldPid) && $this->isPidRunning((int)$oldPid)) {
						return $result;
					}
					// It's finished transcoding, so delete the lockfile and progress file
					@unlink($lockFile);
					@unlink($progressFile);
				}
			}

			// If the audio file already exists and hasn't been modified, return it.  Otherwise, start it transcoding
			if (file_exists($destAudioPath) && (@filemtime($destAudioPath) >= @filemtime($filePath))) {
				$url = ($settings['transcoderUrls']['audio'] ?? $settings['transcoderUrls']['default']) . $subfolder;
				$result = App::parseEnv($url) . $destAudioFile;
			} else {
				// Kick off the transcoding
				$pid = $this->executeShellCommand($ffmpegCmd);

				if ($synchronous) {
					Craft::info($ffmpegCmd, __METHOD__);
					$url = ($settings['transcoderUrls']['audio'] ?? $settings['transcoderUrls']['default']) . $subfolder;
					$result = App::parseEnv($url) . $destAudioFile;
				} else {
					Craft::info($ffmpegCmd . "\nffmpeg PID: " . $pid, __METHOD__);
					// Create a lockfile in tmp
					file_put_contents($lockFile, $pid);
				}
			}
		}

		return $result;
	}

	/**
	 * Extract information from a video/audio file
	 *
	 * @param Asset|string $filePath
	 * @param bool $summary
	 *
	 * @return null|array
	 * @throws InvalidConfigException
	 */
	public function getFileInfo(Asset|string $filePath, bool $summary = false): ?array
	{
		$result = null;
		$settings = Transcoder::$plugin->getSettings();
		$filePath = $this->getAssetPath($filePath);

		if (!empty($filePath)) {
			// Build the basic command for ffprobe
			$ffprobeOptions = $settings['ffprobeOptions'];
			$ffprobeCmd = $settings['ffprobePath']
				. ' ' . $ffprobeOptions
				. ' -protocol_whitelist ' . $this->getFfmpegInputProtocols($filePath)
				. ' ' . escapeshellarg($filePath);

			$shellOutput = $this->executeShellCommand($ffprobeCmd);
			Craft::info($ffprobeCmd, __METHOD__);
			$result = JsonHelper::decodeIfJson($shellOutput, true);
			Craft::info(print_r($result, true), __METHOD__);
			// Handle the case it not being JSON
			if (!is_array($result)) {
				$result = [];
			}
			// Trim down the arrays to just a summary
			if ($summary && !empty($result)) {
				$summaryResult = [];
				foreach ($result as $topLevelKey => $topLevelValue) {
					switch ($topLevelKey) {
						// Format info
						case 'format':
							foreach (self::INFO_SUMMARY['format'] as $settingKey => $settingValue) {
								if (!empty($topLevelValue[$settingKey])) {
									$summaryResult[$settingValue] = $topLevelValue[$settingKey];
								}
							}
							break;
						// Stream info
						case 'streams':
							foreach ($topLevelValue as $stream) {
								$infoSummaryType = $stream['codec_type'] ?? null;
								if ($infoSummaryType !== null && array_key_exists($infoSummaryType, self::INFO_SUMMARY)) {
									foreach (self::INFO_SUMMARY[$infoSummaryType] as $settingKey => $settingValue) {
										if (!empty($stream[$settingKey])) {
											$summaryResult[$settingValue] = $stream[$settingKey];
										}
									}
								}
							}
							break;
						// Unknown info
						default:
							break;
					}
				}
				// Handle cases where the framerate is returned as XX/YY
				if (!empty($summaryResult['videoFrameRate'])
					&& (str_contains($summaryResult['videoFrameRate'], '/'))
				) {
					$parts = explode('/', $summaryResult['videoFrameRate']);
					$summaryResult['videoFrameRate'] = (float)$parts[0] / (float)$parts[1];
				}
				$result = $summaryResult;
			}
		}

		return $result;
	}

	/**
	 * Get the name of a video file from a path and options
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 *
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getVideoFilename(Asset|string $filePath, array $videoOptions): string
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$settings = Transcoder::$plugin->getSettings();
		$videoOptions = $this->coalesceOptions('defaultVideoOptions', $videoOptions);

		// Get the video encoder presets to use
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$videoOptions['videoEncoder']];

		$videoOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
		$videoOptions['autoCropVideoBlackBars'] = (bool)$settings->autoCropVideoBlackBars;

		return $this->getVideoEncodedFilename($filePath, $videoOptions);
	}

	/**
	 * Return whether a completed video status still matches the current asset source filename.
	 *
	 * Source-based filenames are expected to match the current asset filename. If another
	 * plugin renames the asset while ffmpeg is running, the completed output should be retried
	 * instead of being treated as the valid source encode.
	 *
	 * @param Asset $asset
	 * @param array $videoOptions
	 * @param array $status
	 * @return bool
	 * @throws InvalidConfigException
	 */
	public function isVideoStatusCurrentForAsset(Asset $asset, array $videoOptions, array $status): bool
	{
		if ((Transcoder::$plugin->getSettings()->videoFilenameStrategy ?: 'source') !== 'source') {
			return true;
		}

		if (!$asset->id) {
			return true;
		}

		$freshAsset = Asset::find()->id($asset->id)->one();
		if ($freshAsset instanceof Asset) {
			$asset = $freshAsset;
		}

		$currentFilename = $this->getVideoFilename($asset, $videoOptions);
		$statusFilename = $this->getStatusFilename($status);
		if ($currentFilename === '' || $statusFilename === '') {
			return true;
		}

		if ($currentFilename !== $statusFilename) {
			Craft::warning(
				'Transcoder: completed source filename ' . $statusFilename . ' no longer matches current asset #' . $asset->id . ' filename ' . $currentFilename,
				__METHOD__
			);

			return false;
		}

		return true;
	}

	/**
	 * Get the name of an audio file from a path and options
	 *
	 * @param Asset|string $filePath
	 * @param array $audioOptions
	 *
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getAudioFilename(Asset|string $filePath, array $audioOptions): string
	{
		$settings = Transcoder::$plugin->getSettings();
		$audioOptions = $this->coalesceOptions('defaultAudioOptions', $audioOptions);

		// Get the video encoder presets to use
		$audioEncoders = $settings['audioEncoders'];
		$thisEncoder = $audioEncoders[$audioOptions['audioEncoder']];

		$audioOptions['fileSuffix'] = $thisEncoder['fileSuffix'];

		return $this->getFilename($filePath, $audioOptions);
	}

	/**
	 * Get the name of a gif video file from a path and options
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 *
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getGifFilename(Asset|string $filePath, array $gifOptions): string
	{
		$settings = Transcoder::$plugin->getSettings();
		$gifOptions = $this->coalesceOptions('defaultGifOptions', $gifOptions);

		// Get the video encoder presets to use
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$gifOptions['videoEncoder']];

		$gifOptions['fileSuffix'] = $thisEncoder['fileSuffix'];

		return $this->getFilename($filePath, $gifOptions);
	}

	/**
	 * Handle generated a thumbnail for the Control Panel
	 *
	 * @param DefineAssetThumbUrlEvent $event
	 *
	 * @return null|false|string
	 * @throws InvalidConfigException
	 */
	public function handleGetAssetThumbPath(DefineAssetThumbUrlEvent $event): null|false|string
	{
		if (!$this->isRuntimeEncodingEnabled()) {
			return null;
		}

		$options = [
			'width' => $event->width,
			'height' => $event->height,
		];
		return $this->getVideoThumbnailUrl($event->asset, $options);
	}

	// Protected Methods
	// =========================================================================

	/**
	 * Return the queue-aware GIF status as a JSON string for Twig usage.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @param bool $queueIfMissing
	 * @param bool $includeDebug
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getGifStatus(Asset|string $filePath, array $gifOptions = [], bool $queueIfMissing = false, bool $includeDebug = false): string
	{
		$status = $this->getGifStatusData($filePath, $gifOptions);
		if ($queueIfMissing
			&& $filePath instanceof Asset
			&& $this->isRuntimeEncodingEnabled()
			&& ($status['status'] ?? null) === 'pending'
		) {
			$settings = Transcoder::$plugin->getSettings();
			$status = $this->queueGifEncode($filePath, $gifOptions, max(0, (int)$settings->gifQueueDelaySeconds));
		}

		if ($includeDebug) {
			$status['debug'] = $this->getGifStatusDebug($filePath, $gifOptions);
		}

		return JsonHelper::encode($status);
	}

	/**
	 * Return a URL that can be polled for queue-aware GIF status.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getGifStatusUrl(Asset|string $filePath, array $gifOptions = []): string
	{
		return UrlHelper::actionUrl('transcoder/default/gif-status', [
			'key' => $this->getGifStatusKey($filePath, $gifOptions),
		]);
	}

	/**
	 * Return queue-aware GIF status data.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @return array
	 * @throws InvalidConfigException
	 */
	public function getGifStatusData(Asset|string $filePath, array $gifOptions = []): array
	{
		if (!$this->isRuntimeEncodingEnabled() || !Transcoder::$plugin->getSettings()->enableGifEncoding) {
			return [
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			];
		}
		if ($filePath instanceof Asset && $this->isTemporaryUploadAsset($filePath)) {
			return $this->sanitizeVideoStatus($this->getTemporaryUploadStatus('GIF'));
		}

		$outputInfo = $this->getGifOutputInfo($filePath, $gifOptions);
		$statusKey = $this->getGifStatusKey($filePath, $gifOptions);
		$storedStatus = $this->readVideoStatus($statusKey);

		if (is_file($outputInfo['encodedFile'])
			&& filesize($outputInfo['encodedFile']) > 0
			&& (!is_file($outputInfo['lockFile']) || !$this->isProcessRunningFromLockFile($outputInfo['lockFile']))
		) {
			$failure = $this->getGifEncodeFailure($outputInfo, $storedStatus);
			if ($failure) {
				$this->removeEncodeTempFiles($outputInfo['lockFile'], $outputInfo['progressFile']);
				@unlink($outputInfo['encodedFile']);
				$status = array_merge([
					'status' => 'error',
					'url' => '',
					'progress' => 0,
				], $failure);
				$this->writeVideoStatusByKey(
					$statusKey,
					$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
				);
				Craft::error($status['error'], __METHOD__);
				return $this->sanitizeVideoStatus($status);
			}
			@unlink($outputInfo['lockFile']);
			@unlink($outputInfo['progressFile']);
			$status = [
				'status' => 'ok',
				'url' => $outputInfo['publicUrl'],
				'progress' => 100,
			];
			if (!$outputInfo['originalExists']) {
				$status['warning'] = 'Original GIF missing, serving encoded version';
			}
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
			);
			return $this->sanitizeVideoStatus($status);
		}

		if ($this->isEncodeLockStale($outputInfo['lockFile'], $outputInfo['progressFile'])) {
			$failure = $this->getGifEncodeFailure($outputInfo, $storedStatus);
			$this->terminateEncodeProcess($outputInfo['lockFile'], $outputInfo['progressFile']);
			$status = array_merge([
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'GIF encoding failed due to a server error (process crashed, ffmpeg error)',
			], $failure ?? []);
			$this->writeVideoStatusByKey(
				$statusKey,
				$this->addAssetStatusInfo($filePath, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status))
			);
			Craft::error('Transcoder: ffmpeg process died unexpectedly for GIF ' . ($outputInfo['source'] ?? 'unknown'), __METHOD__);
			return $this->sanitizeVideoStatus($status);
		}

		if (is_file($outputInfo['lockFile'])) {
			$status = array_merge(
				[
					'status' => 'encoding',
					'url' => '',
					'progress' => 0,
				],
				!empty($storedStatus['ffmpegCommand']) ? ['ffmpegCommand' => $storedStatus['ffmpegCommand']] : [],
				$this->getProgressData($outputInfo['filename'])
			);
			$this->writeVideoStatusByKey($statusKey, array_merge($this->getVideoStatusStorageInfo($outputInfo), $status));
			return $this->sanitizeVideoStatus($status);
		}

		if (!empty($storedStatus) && ($storedStatus['status'] ?? null) === 'ok') {
			$storedStatus = [];
		}

		if (!empty($storedStatus)
			&& ($storedStatus['status'] ?? null) === 'encoding'
			&& !is_file($outputInfo['encodedFile'])
			&& !is_file($outputInfo['lockFile'])
		) {
			if (!empty($storedStatus['lockFile'])) {
				@unlink($storedStatus['lockFile']);
			}
			if (!empty($storedStatus['progressFile'])) {
				@unlink($storedStatus['progressFile']);
			}
			$storedStatus = [];
		}

		if (!empty($storedStatus)) {
			return $this->sanitizeVideoStatus($storedStatus);
		}

		if (!$outputInfo['originalExists']) {
			return $this->sanitizeVideoStatus([
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => 'Transcoder: original GIF not found at ' . ($outputInfo['source'] ?? 'unknown'),
			]);
		}

		return $this->sanitizeVideoStatus([
			'status' => 'pending',
			'url' => '',
			'progress' => 0,
		]);
	}

	/**
	 * Write queue-aware GIF status for a file.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @param array $status
	 * @throws InvalidConfigException
	 */
	public function writeGifStatus(Asset|string $filePath, array $gifOptions, array $status): void
	{
		$outputInfo = $this->getGifOutputInfo($filePath, $gifOptions);
		$status = $this->addAssetStatusInfo(
			$filePath,
			array_merge($this->getVideoStatusStorageInfo($outputInfo), $status)
		);

		$this->writeVideoStatusByKey($this->getGifStatusKey($filePath, $gifOptions), $status);
	}

	/**
	 * Return GIF status data by key, for controller polling.
	 *
	 * @param string $key
	 * @return array
	 */
	public function getGifStatusByKey(string $key): array
	{
		$status = $this->readVideoStatus($key);
		if (empty($status)) {
			return [
				'status' => 'unknown',
				'url' => '',
				'progress' => 0,
			];
		}

		if (!empty($status['encodedFile']) && is_file($status['encodedFile']) && filesize($status['encodedFile']) > 0) {
			$lockFile = $status['lockFile'] ?? null;
			$progressFile = $status['progressFile'] ?? null;
			if (!$lockFile || !is_file($lockFile) || $this->isEncodeLockStale($lockFile, $progressFile)) {
				$failure = $this->getGifEncodeFailure($status, $status);
				if ($failure) {
					$this->removeEncodeTempFiles($lockFile, $progressFile);
					@unlink($status['encodedFile']);
					$status = array_merge($status, [
						'status' => 'error',
						'url' => '',
						'progress' => 0,
					], $failure);
					$this->writeVideoStatusByKey($key, $status);
					return $this->sanitizeVideoStatus($status);
				}
				$this->removeEncodeTempFiles($lockFile, $progressFile);
				$status['status'] = 'ok';
				$status['url'] = $status['publicUrl'] ?? ($status['url'] ?? '');
				$status['progress'] = 100;
				$this->writeVideoStatusByKey($key, $status);
				return $this->sanitizeVideoStatus($status);
			}
		}

		if (($status['status'] ?? null) === 'encoding'
			&& !empty($status['lockFile'])
			&& $this->isEncodeLockStale($status['lockFile'], $status['progressFile'] ?? null)
		) {
			$failure = $this->getVideoProcessCrashedFailure($status, $status);
			$this->terminateEncodeProcess($status['lockFile'], $status['progressFile'] ?? null);
			$status = array_merge($status, [
				'status' => 'error',
				'url' => '',
				'progress' => 0,
			], $failure);
			$this->writeVideoStatusByKey($key, $status);
			return $this->sanitizeVideoStatus($status);
		}

		if (($status['filename'] ?? null) && ($status['status'] ?? null) === 'encoding') {
			$status = array_merge($status, $this->getProgressData($status['filename']));
		}

		return $this->sanitizeVideoStatus($status);
	}

	/**
	 * Return the stable status key for a GIF/options pair.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @return string
	 * @throws InvalidConfigException
	 */
	public function getGifStatusKey(Asset|string $filePath, array $gifOptions = []): string
	{
		$gifOptions = $this->coalesceOptions('defaultGifOptions', $gifOptions);
		$settings = Transcoder::$plugin->getSettings();
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$gifOptions['videoEncoder']];
		$gifOptions['fileSuffix'] = $thisEncoder['fileSuffix'];

		return 'gif-' . sha1($this->getFilename($filePath, $gifOptions));
	}

	/**
	 * Build destination and status metadata for a GIF encode.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @return array
	 * @throws InvalidConfigException
	 */
	protected function getGifOutputInfo(Asset|string $filePath, array $gifOptions): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$subfolder = $this->getSubfolderFromPath($filePath);
		$normalized = $this->normalizeFilePath($filePath);
		$originalExists = false;
		$filePathResolved = null;

		if (isset($normalized['url'])) {
			$filePathResolved = $normalized['url'];
			$originalExists = $this->doesRemoteFileExist($filePathResolved);
		} elseif (isset($normalized['path'])) {
			$filePathResolved = $normalized['path'];
			$originalExists = file_exists($filePathResolved);
		}

		$outputLocation = $this->getMediaOutputLocation('gif', $subfolder);
		$destGifPath = $outputLocation['path'];
		$urlBase = $outputLocation['url'];

		$gifOptions = $this->coalesceOptions('defaultGifOptions', $gifOptions);
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$gifOptions['videoEncoder']];
		$gifOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
		$destGifFile = $this->getFilename($filePath instanceof Asset ? $filePath : ($filePathResolved ?? ''), $gifOptions);
		$destGifFile = $this->getExistingGifFilenameCandidate(
			$destGifPath,
			$filePath,
			$filePathResolved,
			$gifOptions,
			$destGifFile
		);

		return [
			'source' => $filePathResolved,
			'originalExists' => $originalExists,
			'filename' => $destGifFile,
			'encodedFile' => $destGifPath . $destGifFile,
			'publicUrl' => $urlBase . '/' . $destGifFile,
			'lockFile' => $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destGifFile . '.lock',
			'progressFile' => $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destGifFile . '.progress',
		];
	}

	/**
	 * Returns a URL to an encoded GIF file (mp4)
	 *
	 * @param Asset|string $filePath path to the original video or an Asset
	 * @param array $gifOptions of options for the GIF file
	 *
	 * @return string JSON-encoded GIF status
	 * @throws InvalidConfigException
	 */

	public function getGifUrl(Asset|string $filePath, array $gifOptions, bool $generate = true): string
	{
		$settings = Transcoder::$plugin->getSettings();
		if (!$this->isRuntimeEncodingEnabled() || !$settings->enableGifEncoding) {
			return JsonHelper::encode([
				'status' => 'disabled',
				'url' => '',
				'progress' => 0,
			]);
		}

		// Outside a queue job, Asset encodes go through the queue so ffmpeg only
		// runs inside the configured concurrency slots.
		if ($generate && $filePath instanceof Asset && !$this->directEncodeAllowed && $this->isGifAsset($filePath)) {
			return JsonHelper::encode($this->sanitizeVideoStatus($this->queueGifEncode($filePath, $gifOptions)));
		}

		$subfolder = $this->getSubfolderFromPath($filePath);
	
		// Environment check
		$isDev = App::env('CRAFT_ENVIRONMENT') === 'development';
	
		// --- Normalize input ---
		$normalized = $this->normalizeFilePath($filePath);
		$originalExists = false;
		$filePathResolved = null;
	
		if (isset($normalized['url'])) {
			$filePathResolved = $normalized['url'];
			$originalExists = $this->doesRemoteFileExist($filePathResolved);
		} elseif (isset($normalized['path'])) {
			$filePathResolved = $normalized['path'];
			$originalExists = file_exists($filePathResolved);
		}
	
		if ($isDev) {
			Craft::info("Normalized filePath: " . json_encode($normalized), __METHOD__);
			Craft::info("Resolved filePath: " . $filePathResolved, __METHOD__);
			Craft::info("Original exists? " . ($originalExists ? 'yes' : 'no'), __METHOD__);
		}
	
		// Destination path & URL
		$outputLocation = $this->getMediaOutputLocation('gif', $subfolder);
		$destGifPath = $outputLocation['path'];
		$urlBase = $outputLocation['url'];
	
		$gifOptions = $this->coalesceOptions('defaultGifOptions', $gifOptions);
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$gifOptions['videoEncoder']];
		$gifOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
	
		$destGifFile = $this->getFilename($filePath instanceof Asset ? $filePath : ($filePathResolved ?? ''), $gifOptions);
		$destGifFile = $this->getExistingGifFilenameCandidate(
			$destGifPath,
			$filePath,
			$filePathResolved,
			$gifOptions,
			$destGifFile
		);
		$encodedFile = $destGifPath . $destGifFile;
		$publicUrl   = $urlBase . '/' . $destGifFile;
	
		$lockFile     = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destGifFile . '.lock';
		$progressFile = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destGifFile . '.progress';
	
		// --- Case 1: encoded GIF already exists (lazy cleanup) ---
		if (is_file($encodedFile) && filesize($encodedFile) > 0) {
			// Clean up lock/progress if finished
			if (is_file($lockFile) || is_file($progressFile)) {
				$contents = @file_get_contents($progressFile);
				if (!$contents || str_contains((string)$contents, 'progress=end')) {
					@unlink($lockFile);
					@unlink($progressFile);
				}
			}
	
			return JsonHelper::encode([
				'status' => 'ok',
				'url' => $publicUrl,
			]);
		}
	
		// --- Case 2: check for stalled/crashed encoding ---
		if (is_file($lockFile)) {
			$pid = trim((string) @file_get_contents($lockFile));
	
			if ($pid !== '' && ctype_digit($pid)) {
				if (!$this->isPidRunning((int)$pid)) {
					// process died
					if (is_file($encodedFile) && filesize($encodedFile) > 0) {
						@unlink($lockFile);
						@unlink($progressFile);
						return JsonHelper::encode([
							'status' => 'ok',
							'url' => $publicUrl,
						]);
					}
	
					$this->removeEncodeTempFiles($lockFile, $progressFile);
					Craft::error("Transcoder: ffmpeg process $pid died unexpectedly for $filePathResolved", __METHOD__);
					return JsonHelper::encode([
						'status' => 'error',
						'url' => '',
						'error' => 'Encoding failed due to a server error (process crashed, ffmpeg error)',
					]);
				}
	
				// detect stalled progress
				if (file_exists($progressFile)) {
					$contents = @file_get_contents($progressFile);
					if ($contents && str_contains($contents, 'progress=end')) {
						@unlink($lockFile);
						@unlink($progressFile);
						return JsonHelper::encode([
							'status' => 'ok',
							'url' => $publicUrl,
						]);
					}
	
					$lastUpdate = filemtime($progressFile);
					if ($lastUpdate && (time() - $lastUpdate > self::ENCODE_STALL_SECONDS)) {
						$this->terminateEncodeProcess($lockFile, $progressFile);
						Craft::error("Transcoder: ffmpeg stalled for $filePathResolved", __METHOD__);
						return JsonHelper::encode([
							'status' => 'error',
							'url' => '',
							'error' => 'Encoding stalled (no progress updates)',
						]);
					}
				}
	
				return JsonHelper::encode([
					'status' => 'encoding',
					'url' => '',
					'info' => 'Encoding in progress',
				]);
			} else {
				return JsonHelper::encode([
					'status' => 'encoding',
					'url' => '',
					'info' => 'Encoding in progress (PID not yet available)',
				]);
			}
		}
	
		// --- Case 3: original missing ---
		if (!$originalExists) {
			$msg = "Transcoder: original file not found at " . ($filePathResolved ?? 'unknown');
			Craft::error($msg, __METHOD__);
			return JsonHelper::encode([
				'status' => 'error',
				'url' => '',
				'error' => $msg,
			]);
		}

		if ($generate && !$this->canStartEncodingFromCurrentRequest()) {
			Craft::info('Transcoder: GIF encoding not started because this server is not allowed to start encode work.', __METHOD__);
			return JsonHelper::encode([
				'status' => 'pending',
				'url' => '',
				'progress' => 0,
				'info' => 'Encoding is not allowed on this server',
			]);
		}
	
		// --- Case 4: encode new GIF ---
		if (!is_dir($destGifPath)) {
			try {
				FileHelper::createDirectory($destGifPath);
			} catch (\Exception $e) {
				Craft::error($e->getMessage(), __METHOD__);
			}
		}
	
		$gifWidth = (string)(($gifOptions['width'] ?? '') !== '' ? $gifOptions['width'] : -1);
		$gifHeight = (string)(($gifOptions['height'] ?? '') !== '' ? $gifOptions['height'] : -1);
		$stagedEncodedFile = $encodedFile . '.part-' . bin2hex(random_bytes(8));
		$ffmpegCmd = $settings['ffmpegPath']
			. $this->getFfmpegInputArgs($filePathResolved)
			. ' -vf ' . escapeshellarg('fps=10,scale=' . $gifWidth . ':' . $gifHeight . ':flags=lanczos')
			. ' -c:v ' . $thisEncoder['videoCodec'] . ' ' . $thisEncoder['videoCodecOptions']
			. ' -f ' . ($thisEncoder['fileFormat'] ?? '' ?: ltrim((string)$thisEncoder['fileSuffix'], '.'))
			. ' -y ' . escapeshellarg($stagedEncodedFile);
		$ffmpegCommand = $ffmpegCmd;
		$ffmpegCmd = $this->buildStagedFfmpegWorkerCommand($ffmpegCommand, $stagedEncodedFile, $encodedFile, $progressFile);
	
		if ($isDev) {
			Craft::info("Final ffmpeg command: $ffmpegCmd", __METHOD__);
		}
	
		if ($generate) {
			$pid = $this->executeShellCommand($ffmpegCmd);
			file_put_contents($lockFile, $pid);
			Craft::info("Started ffmpeg PID $pid: $ffmpegCmd", __METHOD__);
	
			$status = [
				'status' => 'encoding',
				'url' => '',
				'info' => 'Encoding started',
			];
			if ($this->directEncodeAllowed) {
				$status['ffmpegCommand'] = $ffmpegCommand;
			}

			return JsonHelper::encode($status);
		}
	
		return JsonHelper::encode([
			'status' => 'error',
			'url' => '',
			'error' => 'Encoding disabled',
		]);
	}

	/**
	 * Get the name of a file from a path and options
	 *
	 * @param Asset|string $filePath
	 * @param array $options
	 *
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function getFilename(
		Asset|string $filePath,
		array $options,
		?array $excludeParams = null,
		?bool $useHashedNames = null
	): string
	{
		return $this->buildFilename($filePath, $options, $excludeParams, '', $useHashedNames);
	}

	/**
	 * Reproduce the short-lived Asset-ID-qualified filename format for lookup
	 * and cleanup only. New output must always use getFilename().
	 */
	protected function getLegacyAssetIdFilename(
		Asset $asset,
		array $options,
		?array $excludeParams = null,
		?bool $useHashedNames = null
	): string {
		$assetIdSuffix = $asset->id ? '_asset' . $asset->id : '';

		return $this->buildFilename($asset, $options, $excludeParams, $assetIdSuffix, $useHashedNames);
	}

	/**
	 * Build a generated filename from a source and encoding options.
	 */
	private function buildFilename(
		Asset|string $filePath,
		array $options,
		?array $excludeParams,
		string $legacySourceSuffix,
		?bool $useHashedNames
	): string {
		$settings = Transcoder::$plugin->getSettings();
		$excludeParams ??= self::EXCLUDE_PARAMS;
		$useHashedNames ??= (bool)$settings['useHashedNames'];
		$asset = $filePath instanceof Asset ? $filePath : null;
		$filePath = $this->getAssetPath($filePath);
		if ($asset !== null && $filePath === '') {
			$filePath = $asset->filename;
		}

		$validator = new UrlValidator();
		$error = '';
		if ($validator->validate($filePath, $error)) {
			$urlParts = parse_url($filePath);
			$pathParts = pathinfo($urlParts['path']);
		} else {
			$pathParts = pathinfo($filePath);
		}
		$fileName = $pathParts['filename'] . $legacySourceSuffix;

		// Add our options to the file name
		foreach ($options as $key => $value) {

			// crucial change, this results in a different filename and trigger a new ffmpeg instance!
			//if (isset($value)) {
			if (!empty($value)) { 
				$suffix = '';
				if (!empty(self::SUFFIX_MAP[$key])) {
					$suffix = self::SUFFIX_MAP[$key];
				}
				if (is_bool($value)) {
					$value = $key;
				}
				if (!in_array($key, $excludeParams, true)) {
					$fileName .= '_' . $value . $suffix;
				}
			}
		}
		// See if we should use a hash instead
		if ($useHashedNames) {
			$fileName = $pathParts['filename'] . md5($fileName);
		}
		
		$fileName .= $options['fileSuffix'];
		if (strlen($fileName) > self::GENERATED_FILENAME_MAX_BYTES) {
			$extension = pathinfo($fileName, PATHINFO_EXTENSION);
			$identity = hash('sha256', $fileName);
			$fileName = ($legacySourceSuffix !== '' && $asset?->id ? 'asset' . $asset->id . '_' : 'transcoder_')
				. $identity
				. ($extension !== '' ? '.' . $extension : '');
		}

		return $fileName;
	}

	/**
	 * Extract a file system path if $filePath is an Asset object
	 *
	 * @param Asset|string $filePath
	 *
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function getAssetPath(Asset|string $filePath): string
	{
		// If we're passed an Asset, extract the path from it
		if (($filePath instanceof Asset)) {
			$asset = $filePath;
			$assetVolume = null;
			try {
				$assetVolume = $asset->getVolume();
			} catch (InvalidConfigException $e) {
				Craft::error($e->getMessage(), __METHOD__);
			}

			if ($assetVolume) {
				// If it's local, get a path to the file
				$fs = $assetVolume->getFs();
				if ($fs instanceof LocalFsInterface) {
					$sourcePath = rtrim($fs->getRootPath(), DIRECTORY_SEPARATOR);
					$sourcePath .= DIRECTORY_SEPARATOR . $assetVolume->getSubpath();
					$folderPath = '';
					try {
						$folderPath = rtrim($asset->getFolder()->path, DIRECTORY_SEPARATOR);
					} catch (InvalidConfigException $e) {
						Craft::error($e->getMessage(), __METHOD__);
					}
					$folderPath .= '' === $folderPath ? '' : DIRECTORY_SEPARATOR;

					$filePath = $sourcePath . $folderPath . $asset->filename;
				} else {
					// Otherwise, get a URL
					$filePath = $asset->getUrl() ?? '';
				}
			}
		}

		$filePath = (string)App::parseEnv($filePath);

		// Make sure that $filePath is either an existing file, or a valid URL
		/*if (!file_exists($filePath)) {
			$validator = new UrlValidator();
			$error = '';
			if (!$validator->validate($filePath, $error)) {
				Craft::error($error, __METHOD__);
				$filePath = '';
			}
		}*/

		return $filePath;
	}

	/**
	 * Set the width & height if desired
	 *
	 * @param array $options
	 * @param string $ffmpegCmd
	 *
	 * @return string
	 */
	protected function addScalingFfmpegArgs(array $options, string $ffmpegCmd): string
	{
		$preFilters = $this->getPreVideoFilters($options);

		if (!empty($options['width']) && !empty($options['height'])) {
			$sharpen = '';
			if (!empty($options['sharpen'])) {
				$sharpen = ',unsharp=5:5:1.0:5:5:0.0';
			}

			if (!empty($options['preventBlackBars'])) {
				$ffmpegCmd .= ' -vf ' . escapeshellarg($this->joinVideoFilters(array_merge($preFilters, ['split=2[bg][fg]'])) . ';'
					. '[bg]scale=' . $options['width'] . ':' . $options['height'] . ':force_original_aspect_ratio=increase'
					. ',crop=' . $options['width'] . ':' . $options['height']
					. ',boxblur=20:1[bg];'
					. '[fg]scale=' . $options['width'] . ':' . $options['height'] . ':force_original_aspect_ratio=decrease[fg];'
					. '[bg][fg]overlay=(W-w)/2:(H-h)/2'
					. $sharpen);

				return $ffmpegCmd;
			}

			// Handle "none", "crop", and "letterbox" aspectRatios
			$aspectRatio = '';
			if (!empty($options['aspectRatio'])) {
				switch ($options['aspectRatio']) {
					// Scale to the appropriate aspect ratio, padding
					case 'letterbox':
						$letterboxColor = '';
						if (!empty($options['letterboxColor'])) {
							$letterboxColor = ':color=' . $options['letterboxColor'];
						}
						$aspectRatio = ':force_original_aspect_ratio=decrease'
							. ',pad=' . $options['width'] . ':' . $options['height'] . ':(ow-iw)/2:(oh-ih)/2'
							. $letterboxColor;
						break;
					// Scale to the appropriate aspect ratio, cropping
					case 'crop':
						$aspectRatio = ':force_original_aspect_ratio=increase'
							. ',crop=' . $options['width'] . ':' . $options['height'];
						break;
					// No aspect ratio scaling at all
					default:
						$aspectRatio = ':force_original_aspect_ratio=disable';
						$options['aspectRatio'] = 'none';
						break;
				}
			}
			$filters = array_merge($preFilters, [
				'scale=' . $options['width'] . ':' . $options['height'] . $aspectRatio . $sharpen,
			]);
			$ffmpegCmd .= ' -vf ' . escapeshellarg($this->joinVideoFilters($filters));
		} elseif (!empty($preFilters)) {
			$ffmpegCmd .= ' -vf ' . escapeshellarg($this->joinVideoFilters($preFilters));
		}

		return $ffmpegCmd;
	}

	/**
	 * Return watermark configuration for video encodes, or null when disabled.
	 *
	 * @param array $encodingOptions
	 * @return array|null
	 * @throws InvalidConfigException
	 */
	protected function getVideoWatermarkConfig(array $encodingOptions = []): ?array
	{
		$settings = Transcoder::$plugin->getSettings();
		if (!$settings->enableVideoWatermark) {
			return null;
		}

		if (array_key_exists('watermark', $encodingOptions) && empty($encodingOptions['watermark'])) {
			return null;
		}

		$watermarkSource = $this->getConfiguredVideoWatermarkSource();
		if ($watermarkSource === null) {
			$watermarkSource = $this->getAssetVideoWatermarkSource($settings->videoWatermarkAsset);
		}

		if ($watermarkSource === null) {
			Craft::warning('Transcoder: video watermarking is enabled, but no watermark source is configured.', __METHOD__);
			return null;
		}

		$watermarkPath = $watermarkSource['path'];
		$extension = $this->getPathOrUrlExtension($watermarkPath);
		if (!in_array($extension, ['svg', 'jpg', 'jpeg', 'png'], true)) {
			Craft::warning("Transcoder: video watermark source {$watermarkSource['label']} has unsupported extension .$extension.", __METHOD__);
			return null;
		}

		if (!$this->isUrl($watermarkPath) && !file_exists($watermarkPath)) {
			Craft::warning("Transcoder: video watermark file not found at $watermarkPath.", __METHOD__);
			return null;
		}

		$width = $this->normalizeWatermarkDimension($settings->videoWatermarkWidth);
		$height = $this->normalizeWatermarkDimension($settings->videoWatermarkHeight);
		$rasterizedSvg = false;
		if ($extension === 'svg') {
			try {
				$watermarkPath = $this->rasterizeSvgWatermark(
					$watermarkPath,
					$watermarkSource['sourceId'],
					$width,
					$height,
					$settings->videoWatermarkAnimation
				);
				$rasterizedSvg = true;
			} catch (Throwable $e) {
				Craft::error('Transcoder: could not rasterize SVG watermark source ' . $watermarkSource['label'] . ': ' . $e->getMessage(), __METHOD__);
				throw $e;
			}
		}

		return [
			'assetId' => $watermarkSource['assetId'],
			'source' => $watermarkSource['source'],
			'sourceId' => $watermarkSource['sourceId'],
			'label' => $watermarkSource['label'],
			'path' => $watermarkPath,
			'width' => $width,
			'height' => $height,
			'rasterizedSvg' => $rasterizedSvg,
			'position' => in_array($settings->videoWatermarkPosition, self::WATERMARK_POSITIONS, true)
				? $settings->videoWatermarkPosition
				: 'bottom-right',
			'paddingTop' => max(0, (int)$settings->videoWatermarkPaddingTop),
			'paddingRight' => max(0, (int)$settings->videoWatermarkPaddingRight),
			'paddingBottom' => max(0, (int)$settings->videoWatermarkPaddingBottom),
			'paddingLeft' => max(0, (int)$settings->videoWatermarkPaddingLeft),
			'opacity' => min(100, max(0, (int)$settings->videoWatermarkOpacity)),
			'animation' => in_array($settings->videoWatermarkAnimation, ['none', 'fade-in', 'fade-out', 'fade-in-out', 'rotate', 'pulse'], true)
				? $settings->videoWatermarkAnimation
				: 'none',
			'reposition' => (bool)$settings->videoWatermarkReposition,
			'repositionInterval' => max(1, (int)$settings->videoWatermarkRepositionInterval),
			'repositionPositions' => $this->normalizeWatermarkPositions($settings->videoWatermarkRepositionPositions, $settings->videoWatermarkPosition),
		];
	}

	/**
	 * Build the ffmpeg filter_complex graph for applying a watermark.
	 *
	 * @param array $videoOptions
	 * @param array $watermarkConfig
	 * @param string|null $sourcePath
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function buildVideoWatermarkFilterComplex(array $videoOptions, array $watermarkConfig, ?string $sourcePath = null): string
	{
		$parts = [];
		$baseLabel = '[0:v]';
		$baseGraph = $this->buildBaseVideoFilterGraph($videoOptions, '[0:v]', '[vbase]');
		if ($baseGraph !== null) {
			$parts[] = $baseGraph;
			$baseLabel = '[vbase]';
		}

		$duration = null;
		if ($sourcePath !== null && in_array($watermarkConfig['animation'], ['fade-out', 'fade-in-out'], true)) {
			$fileInfo = $this->getFileInfo($sourcePath, true) ?? [];
			if (!empty($fileInfo['duration'])) {
				$duration = (float)$fileInfo['duration'];
			}
		}

		$watermarkLabel = '[wm0]';
		$parts[] = '[1:v]format=rgba' . $watermarkLabel;

		$scale2RefFilter = $this->getWatermarkScale2RefFilter($watermarkConfig);
		$parts[] = $watermarkLabel . $baseLabel . $scale2RefFilter . '[wmScaled][vwmref]';
		$watermarkLabel = '[wmScaled]';
		$baseLabel = '[vwmref]';

		$watermarkFilters = $this->getWatermarkPostScaleFilters($watermarkConfig, $duration);
		if (!empty($watermarkFilters)) {
			$parts[] = $watermarkLabel . $this->joinVideoFilters($watermarkFilters) . '[wm]';
			$watermarkLabel = '[wm]';
		}

		[$x, $y] = $this->getWatermarkOverlayExpressions($watermarkConfig);
		$parts[] = $baseLabel . $watermarkLabel . 'overlay=x=' . $x . ':y=' . $y . ':eval=frame:shortest=1[vout]';

		return implode(';', $parts);
	}

	/**
	 * Build a labeled base video filter graph from existing scaling/crop options.
	 *
	 * @param array $options
	 * @param string $inputLabel
	 * @param string $outputLabel
	 * @return string|null
	 */
	protected function buildBaseVideoFilterGraph(array $options, string $inputLabel, string $outputLabel): ?string
	{
		$preFilters = $this->getPreVideoFilters($options);

		if (!empty($options['width']) && !empty($options['height']) && !empty($options['preventBlackBars'])) {
			$sharpen = '';
			if (!empty($options['sharpen'])) {
				$sharpen = ',unsharp=5:5:1.0:5:5:0.0';
			}

			$prefix = $inputLabel;
			if (!empty($preFilters)) {
				$prefix .= $this->joinVideoFilters($preFilters) . ',';
			}

			return $prefix . 'split=2[bg][fg];'
				. '[bg]scale=' . $options['width'] . ':' . $options['height'] . ':force_original_aspect_ratio=increase'
				. ',crop=' . $options['width'] . ':' . $options['height']
				. ',boxblur=20:1[bg];'
				. '[fg]scale=' . $options['width'] . ':' . $options['height'] . ':force_original_aspect_ratio=decrease[fg];'
				. '[bg][fg]overlay=(W-w)/2:(H-h)/2'
				. $sharpen
				. $outputLabel;
		}

		$filterChain = $this->getSimpleVideoFilterChain($options);
		if ($filterChain === null) {
			return null;
		}

		return $inputLabel . $filterChain . $outputLabel;
	}

	/**
	 * Build the existing simple video filter chain without labels.
	 *
	 * @param array $options
	 * @return string|null
	 */
	protected function getSimpleVideoFilterChain(array $options): ?string
	{
		$preFilters = $this->getPreVideoFilters($options);

		if (!empty($options['width']) && !empty($options['height'])) {
			$sharpen = '';
			if (!empty($options['sharpen'])) {
				$sharpen = ',unsharp=5:5:1.0:5:5:0.0';
			}

			$aspectRatio = '';
			if (!empty($options['aspectRatio'])) {
				switch ($options['aspectRatio']) {
					case 'letterbox':
						$letterboxColor = '';
						if (!empty($options['letterboxColor'])) {
							$letterboxColor = ':color=' . $options['letterboxColor'];
						}
						$aspectRatio = ':force_original_aspect_ratio=decrease'
							. ',pad=' . $options['width'] . ':' . $options['height'] . ':(ow-iw)/2:(oh-ih)/2'
							. $letterboxColor;
						break;
					case 'crop':
						$aspectRatio = ':force_original_aspect_ratio=increase'
							. ',crop=' . $options['width'] . ':' . $options['height'];
						break;
					default:
						$aspectRatio = ':force_original_aspect_ratio=disable';
						break;
				}
			}

			return $this->joinVideoFilters(array_merge($preFilters, [
				'scale=' . $options['width'] . ':' . $options['height'] . $aspectRatio . $sharpen,
			]));
		}

		if (!empty($preFilters)) {
			return $this->joinVideoFilters($preFilters);
		}

		return null;
	}

	/**
	 * Build filters that should run after watermark scaling.
	 *
	 * @param array $watermarkConfig
	 * @param float|null $duration
	 * @return array
	 */
	protected function getWatermarkPostScaleFilters(array $watermarkConfig, ?float $duration = null): array
	{
		$filters = [];

		switch ($watermarkConfig['animation']) {
			case 'rotate':
				$filters[] = 'rotate=2*PI*t/10:c=none:ow=rotw(iw):oh=roth(ih)';
				break;
			case 'pulse':
				// Pulse is handled inside scale2ref so it can stay proportional to the video frame.
				break;
			case 'fade-in':
				$filters[] = 'fade=t=in:st=0:d=1:alpha=1';
				break;
			case 'fade-out':
				if ($duration !== null && $duration > 1) {
					$filters[] = 'fade=t=out:st=' . max(0, round($duration - 1, 3)) . ':d=1:alpha=1';
				}
				break;
			case 'fade-in-out':
				$filters[] = 'fade=t=in:st=0:d=1:alpha=1';
				if ($duration !== null && $duration > 1) {
					$filters[] = 'fade=t=out:st=' . max(0, round($duration - 1, 3)) . ':d=1:alpha=1';
				}
				break;
		}

		if ($watermarkConfig['opacity'] < 100) {
			$filters[] = 'colorchannelmixer=aa=' . rtrim(rtrim(number_format($watermarkConfig['opacity'] / 100, 3, '.', ''), '0'), '.');
		}

		return $filters;
	}

	/**
	 * Return a scale2ref filter that sizes the watermark relative to the encoded video width.
	 *
	 * Configured watermark dimensions are treated as pixel values for a 720px-wide video.
	 * ffmpeg scales them against the actual encoded frame so higher-resolution videos keep
	 * the same visual watermark proportions.
	 *
	 * @param array $watermarkConfig
	 * @return string
	 */
	protected function getWatermarkScale2RefFilter(array $watermarkConfig): string
	{
		// In scale2ref, iw is the second input (processed video). main_w/main_h
		// describe the first input (logo). -1 would inherit the video's aspect ratio.
		$width = $watermarkConfig['width'];
		$height = $watermarkConfig['height'];
		if ($width === null && $height === null) {
			// Limit unconfigured high-resolution artwork to 7.5% of the frame width.
			$width = 'min(main_w,54)';
		}
		$width ??= $height . '*main_w/main_h';
		$height ??= $width . '*main_h/main_w';
		$scale = '*iw/720';
		if ($watermarkConfig['animation'] === 'pulse') {
			$scale .= '*(1+0.04*sin(2*PI*t/3))';
		}

		return "scale2ref=w='max(1,round({$width}{$scale}))':h='max(1,round({$height}{$scale}))':eval=frame";
	}

	/**
	 * Return overlay x/y expressions for the watermark.
	 *
	 * @param array $watermarkConfig
	 * @return array
	 */
	protected function getWatermarkOverlayExpressions(array $watermarkConfig): array
	{
		if (empty($watermarkConfig['reposition'])) {
			return $this->getWatermarkPositionExpressions($watermarkConfig['position'], $watermarkConfig);
		}

		$positions = $watermarkConfig['repositionPositions'];
		if (count($positions) <= 1) {
			return $this->getWatermarkPositionExpressions($positions[0] ?? $watermarkConfig['position'], $watermarkConfig);
		}

		$xExpressions = [];
		$yExpressions = [];
		foreach ($positions as $position) {
			[$x, $y] = $this->getWatermarkPositionExpressions($position, $watermarkConfig);
			$xExpressions[] = $x;
			$yExpressions[] = $y;
		}

		return [
			$this->buildWatermarkCycleExpression($xExpressions, $watermarkConfig['repositionInterval']),
			$this->buildWatermarkCycleExpression($yExpressions, $watermarkConfig['repositionInterval']),
		];
	}

	/**
	 * Return x/y expressions for one configured position.
	 *
	 * @param string $position
	 * @param array $watermarkConfig
	 * @return array
	 */
	protected function getWatermarkPositionExpressions(string $position, array $watermarkConfig): array
	{
		$top = $this->getWatermarkPaddingExpression($watermarkConfig['paddingTop']);
		$right = $this->getWatermarkPaddingExpression($watermarkConfig['paddingRight']);
		$bottom = $this->getWatermarkPaddingExpression($watermarkConfig['paddingBottom']);
		$left = $this->getWatermarkPaddingExpression($watermarkConfig['paddingLeft']);

		return match ($position) {
			'top-left' => [$left, $top],
			'top-center' => ['(W-w)/2', $top],
			'top-right' => ['W-w-' . $right, $top],
			'center-left' => [$left, '(H-h)/2'],
			'center' => ['(W-w)/2', '(H-h)/2'],
			'center-right' => ['W-w-' . $right, '(H-h)/2'],
			'bottom-left' => [$left, 'H-h-' . $bottom],
			'bottom-center' => ['(W-w)/2', 'H-h-' . $bottom],
			default => ['W-w-' . $right, 'H-h-' . $bottom],
		};
	}

	/**
	 * Return a padding expression based on the encoded video width.
	 *
	 * @param int $pixels
	 * @return string
	 */
	protected function getWatermarkPaddingExpression(int $pixels): string
	{
		if ($pixels <= 0) {
			return '0';
		}

		return '(' . $pixels . '*W/720)';
	}

	/**
	 * Build a time-based ffmpeg expression that cycles through values.
	 *
	 * @param array $values
	 * @param int $interval
	 * @return string
	 */
	protected function buildWatermarkCycleExpression(array $values, int $interval): string
	{
		$values = array_values($values);
		$count = count($values);
		if ($count <= 1) {
			return $values[0] ?? '0';
		}

		$indexExpression = 'mod(floor(t/' . max(1, $interval) . ')\\,' . $count . ')';
		$expression = $values[$count - 1];
		for ($i = $count - 2; $i >= 0; $i--) {
			$expression = 'if(eq(' . $indexExpression . '\\,' . $i . ')\\,' . $values[$i] . '\\,' . $expression . ')';
		}

		return $expression;
	}

	/**
	 * Normalize watermark dimensions from settings.
	 *
	 * @param int|string|null $value
	 * @return int|null
	 */
	protected function normalizeWatermarkDimension(int|string|null $value): ?int
	{
		if (is_string($value)) {
			$value = trim($value);
			if ($value === '' || in_array(strtolower($value), ['auto', 'original'], true)) {
				return null;
			}
		}

		$value = (int)$value;
		return $value > 0 ? $value : null;
	}

	/**
	 * Rasterize an SVG watermark to PNG because many ffmpeg builds cannot decode SVG streams.
	 *
	 * @param string $svgPath
	 * @param int|string $sourceId
	 * @param int|null $width
	 * @param int|null $height
	 * @param string $animation
	 * @return string
	 */
	protected function rasterizeSvgWatermark(string $svgPath, int|string $sourceId, ?int $width, ?int $height, string $animation): string
	{
		$svg = @file_get_contents($svgPath);
		if ($svg === false || trim($svg) === '') {
			throw new \RuntimeException("SVG watermark file could not be read at $svgPath");
		}

		[$rasterWidth, $rasterHeight] = $this->getSvgWatermarkRasterDimensions($svg, $width, $height);
		$sourceId = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$sourceId) ?: 'source';
		$sourceStamp = $this->isUrl($svgPath) ? sha1($svg) : (string)@filemtime($svgPath);
		$cacheKey = sha1($svgPath . '|' . $sourceStamp . '|' . $rasterWidth . 'x' . $rasterHeight . '|' . $animation);
		$pngPath = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . 'transcoder-watermark-' . $sourceId . '-' . $cacheKey . '.png';

		if (is_file($pngPath) && filesize($pngPath) > 0) {
			return $pngPath;
		}

		$failureReasons = [];
		if ($this->rasterizeSvgWithImagick($svg, $pngPath, $rasterWidth, $rasterHeight, $failureReasons)) {
			return $pngPath;
		}

		$tempSvgPath = $svgPath;
		if ($this->isUrl($svgPath)) {
			$tempSvgPath = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . 'transcoder-watermark-' . $sourceId . '-' . $cacheKey . '.svg';
			file_put_contents($tempSvgPath, $svg);
		}

		if ($this->rasterizeSvgWithCommand($tempSvgPath, $pngPath, $rasterWidth, $rasterHeight, $failureReasons)) {
			return $pngPath;
		}

		throw new \RuntimeException(
			'SVG watermark could not be rasterized. Attempts: '
			. implode(' | ', $failureReasons)
			. '. Install/configure PHP Imagick with SVG support, rsvg-convert, or ImageMagick on the encoding server.'
		);
	}

	/**
	 * Rasterize SVG using PHP Imagick when available.
	 *
	 * @param string $svg
	 * @param string $pngPath
	 * @param int $width
	 * @param int $height
	 * @param array $failureReasons
	 * @return bool
	 */
	protected function rasterizeSvgWithImagick(string $svg, string $pngPath, int $width, int $height, array &$failureReasons): bool
	{
		if (!class_exists('Imagick') || !class_exists('ImagickPixel')) {
			$failureReasons[] = 'Imagick PHP classes are not available to the PHP process';
			return false;
		}

		try {
			$formats = array_unique(array_merge(
				\Imagick::queryFormats('SVG*') ?: [],
				\Imagick::queryFormats('MSVG') ?: []
			));
			if (empty($formats)) {
				$failureReasons[] = 'Imagick is installed, but ImageMagick reports no SVG/MSVG coder support';
				return false;
			}

			$image = new \Imagick();
			$image->setBackgroundColor(new \ImagickPixel('transparent'));
			$image->setResolution(384, 384);
			$image->setSize($width, $height);
			$image->readImageBlob($svg);
			$image->setImageFormat('png32');
			$image->resizeImage($width, $height, \Imagick::FILTER_LANCZOS, 1, false);
			$image->writeImage($pngPath);
			$image->clear();
			$image->destroy();

			return is_file($pngPath) && filesize($pngPath) > 0;
		} catch (Throwable $e) {
			$failureReasons[] = 'Imagick failed: ' . $e->getMessage();
			Craft::warning('Transcoder: Imagick could not rasterize SVG watermark: ' . $e->getMessage(), __METHOD__);
			return false;
		}
	}

	/**
	 * Rasterize SVG using an installed command-line renderer.
	 *
	 * @param string $svgPath
	 * @param string $pngPath
	 * @param int $width
	 * @param int $height
	 * @param array $failureReasons
	 * @return bool
	 */
	protected function rasterizeSvgWithCommand(string $svgPath, string $pngPath, int $width, int $height, array &$failureReasons): bool
	{
		$rsvg = $this->findExecutable('rsvg-convert');
		if ($rsvg !== null) {
			$command = escapeshellcmd($rsvg)
				. ' -w ' . $width
				. ' -h ' . $height
				. ' -f png'
				. ' -o ' . escapeshellarg($pngPath)
				. ' ' . escapeshellarg($svgPath)
				. ' 2>&1';
			exec($command, $output, $exitCode);
			if ($exitCode === 0 && is_file($pngPath) && filesize($pngPath) > 0) {
				return true;
			}
			$message = 'rsvg-convert failed with exit code ' . $exitCode . ': ' . trim(implode("\n", $output));
			$failureReasons[] = $message;
			Craft::warning('Transcoder: ' . $message, __METHOD__);
		} else {
			$failureReasons[] = 'rsvg-convert was not found in PATH';
		}

		$foundImageMagick = false;
		foreach (['magick', 'convert'] as $binary) {
			$executable = $this->findExecutable($binary);
			if ($executable === null) {
				continue;
			}
			$foundImageMagick = true;

			$command = escapeshellcmd($executable)
				. ' -background none'
				. ' -density 384'
				. ' ' . escapeshellarg($svgPath)
				. ' -resize ' . escapeshellarg($width . 'x' . $height . '!')
				. ' ' . escapeshellarg($pngPath)
				. ' 2>&1';
			exec($command, $output, $exitCode);
			if ($exitCode === 0 && is_file($pngPath) && filesize($pngPath) > 0) {
				return true;
			}
			$message = $binary . ' failed with exit code ' . $exitCode . ': ' . trim(implode("\n", $output));
			$failureReasons[] = $message;
			Craft::warning('Transcoder: ' . $message, __METHOD__);
		}

		if (!$foundImageMagick) {
			$failureReasons[] = 'ImageMagick command-line tools (magick/convert) were not found in PATH';
		}

		return false;
	}

	/**
	 * Resolve an executable from PATH.
	 *
	 * @param string $binary
	 * @return string|null
	 */
	protected function findExecutable(string $binary): ?string
	{
		$output = [];
		$exitCode = 1;
		exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null', $output, $exitCode);
		if ($exitCode !== 0 || empty($output[0])) {
			return null;
		}

		return trim($output[0]);
	}

	/**
	 * Return the PNG raster dimensions for an SVG watermark.
	 *
	 * @param string $svg
	 * @param int|null $width
	 * @param int|null $height
	 * @return array
	 */
	protected function getSvgWatermarkRasterDimensions(string $svg, ?int $width, ?int $height): array
	{
		[$sourceWidth, $sourceHeight] = $this->getSvgIntrinsicDimensions($svg);
		$scale = ($width !== null || $height !== null) ? 4 : 1;

		if ($width !== null && $height !== null) {
			return [max(1, $width * $scale), max(1, $height * $scale)];
		}

		if ($width !== null) {
			return [
				max(1, $width * $scale),
				max(1, (int)round(($width * $sourceHeight / max(1, $sourceWidth)) * $scale)),
			];
		}

		if ($height !== null) {
			return [
				max(1, (int)round(($height * $sourceWidth / max(1, $sourceHeight)) * $scale)),
				max(1, $height * $scale),
			];
		}

		return [max(1, (int)round($sourceWidth)), max(1, (int)round($sourceHeight))];
	}

	/**
	 * Extract intrinsic SVG dimensions from width/height or viewBox.
	 *
	 * @param string $svg
	 * @return array
	 */
	protected function getSvgIntrinsicDimensions(string $svg): array
	{
		$width = null;
		$height = null;

		if (preg_match('/<svg\b[^>]*\swidth=(["\'])(.*?)\1/i', $svg, $match)) {
			$width = $this->parseSvgLength($match[2]);
		}
		if (preg_match('/<svg\b[^>]*\sheight=(["\'])(.*?)\1/i', $svg, $match)) {
			$height = $this->parseSvgLength($match[2]);
		}

		if (preg_match('/<svg\b[^>]*\sviewBox=(["\'])(.*?)\1/i', $svg, $match)) {
			$parts = preg_split('/[\s,]+/', trim($match[2]));
			if (count($parts) === 4) {
				$viewBoxWidth = (float)$parts[2];
				$viewBoxHeight = (float)$parts[3];
				$width ??= $viewBoxWidth > 0 ? $viewBoxWidth : null;
				$height ??= $viewBoxHeight > 0 ? $viewBoxHeight : null;
			}
		}

		return [
			$width ?? 512.0,
			$height ?? 512.0,
		];
	}

	/**
	 * Parse an SVG length into pixels.
	 *
	 * @param string $value
	 * @return float|null
	 */
	protected function parseSvgLength(string $value): ?float
	{
		$value = trim($value);
		if (!preg_match('/^([0-9.]+)\s*(px|pt|pc|in|cm|mm)?$/i', $value, $match)) {
			return null;
		}

		$number = (float)$match[1];
		$unit = strtolower($match[2] ?? 'px');

		return match ($unit) {
			'pt' => $number * 96 / 72,
			'pc' => $number * 16,
			'in' => $number * 96,
			'cm' => $number * 96 / 2.54,
			'mm' => $number * 96 / 25.4,
			default => $number,
		};
	}

	/**
	 * Normalize selected watermark positions.
	 *
	 * @param mixed $positions
	 * @param string $fallback
	 * @return array
	 */
	protected function normalizeWatermarkPositions(mixed $positions, string $fallback): array
	{
		if (is_string($positions)) {
			$positions = [$positions];
		}
		if (!is_array($positions)) {
			$positions = [];
		}

		$positions = array_values(array_filter($positions, static fn($position) => in_array($position, self::WATERMARK_POSITIONS, true)));
		if (!empty($positions)) {
			return $positions;
		}

		return in_array($fallback, self::WATERMARK_POSITIONS, true) ? [$fallback] : ['bottom-right'];
	}

	/**
	 * Return debug information for watermark source resolution.
	 *
	 * @param array $encodingOptions
	 * @return array
	 */
	protected function getVideoWatermarkStatusDebug(array $encodingOptions = []): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$requested = !(array_key_exists('watermark', $encodingOptions) && empty($encodingOptions['watermark']));
		$pathRaw = (string)$settings->videoWatermarkPath;
		$pathParsed = trim((string)App::parseEnv($pathRaw));
		$pathResolved = $pathParsed !== '' ? (Craft::getAlias($pathParsed, false) ?: $pathParsed) : '';
		$urlRaw = (string)$settings->videoWatermarkUrl;
		$urlParsed = trim((string)App::parseEnv($urlRaw));
		$assetId = $this->getVideoWatermarkAssetId($settings->videoWatermarkAsset);

		$result = [
			'enabled' => (bool)$settings->enableVideoWatermark,
			'requested' => $requested,
			'active' => false,
			'skippedReason' => null,
			'sourcePreference' => [
				'videoWatermarkPath',
				'videoWatermarkUrl',
				'videoWatermarkAsset',
			],
			'configuredPath' => [
				'raw' => $pathRaw,
				'parsed' => $pathParsed,
				'resolved' => $pathResolved,
				'configured' => $pathParsed !== '',
				'extension' => $pathResolved !== '' ? $this->getPathOrUrlExtension($pathResolved) : '',
				'exists' => $pathResolved !== '' && !$this->isUrl($pathResolved) ? file_exists($pathResolved) : null,
			],
			'configuredUrl' => [
				'raw' => $urlRaw,
				'parsed' => $urlParsed,
				'configured' => $urlParsed !== '',
				'valid' => $urlParsed !== '' ? $this->isUrl($urlParsed) : null,
				'extension' => $urlParsed !== '' ? $this->getPathOrUrlExtension($urlParsed) : '',
				'exists' => null,
				'existsNote' => $urlParsed !== '' ? 'Remote watermark URLs are not preflighted; ffmpeg/rasterization will report fetch errors.' : null,
			],
			'asset' => [
				'configuredValue' => $settings->videoWatermarkAsset,
				'assetId' => $assetId,
				'found' => null,
				'filename' => null,
				'path' => null,
				'extension' => '',
				'exists' => null,
			],
			'selectedSource' => null,
			'allowedExtensions' => ['svg', 'jpg', 'jpeg', 'png'],
		];

		if ($assetId !== null) {
			try {
				$asset = Asset::find()->id($assetId)->one();
				$result['asset']['found'] = $asset instanceof Asset;
				if ($asset instanceof Asset) {
					$normalized = $this->normalizeFilePath($asset);
					$assetPath = $normalized['path'] ?? ($normalized['url'] ?? '');
					$result['asset']['filename'] = $asset->filename;
					$result['asset']['path'] = $assetPath;
					$result['asset']['extension'] = $assetPath !== '' ? $this->getPathOrUrlExtension($assetPath) : '';
					$result['asset']['exists'] = $assetPath !== '' && !$this->isUrl($assetPath) ? file_exists($assetPath) : null;
				}
			} catch (Throwable $e) {
				$result['asset']['found'] = false;
				$result['asset']['error'] = $e->getMessage();
			}
		}

		if (!$result['enabled']) {
			$result['skippedReason'] = 'Video watermarking is disabled in plugin settings.';
			return $result;
		}

		if (!$requested) {
			$result['skippedReason'] = 'Watermarking was disabled for this encode via encoding options.';
			return $result;
		}

		$watermarkSource = $this->getConfiguredVideoWatermarkSource();
		if ($watermarkSource === null) {
			$watermarkSource = $this->getAssetVideoWatermarkSource($settings->videoWatermarkAsset);
		}

		if ($watermarkSource === null) {
			$result['skippedReason'] = 'No watermark path, URL, or asset could be resolved.';
			return $result;
		}

		$extension = $this->getPathOrUrlExtension($watermarkSource['path']);
		$result['selectedSource'] = array_merge($watermarkSource, [
			'extension' => $extension,
			'isUrl' => $this->isUrl($watermarkSource['path']),
			'exists' => !$this->isUrl($watermarkSource['path']) ? file_exists($watermarkSource['path']) : null,
		]);

		if (!in_array($extension, ['svg', 'jpg', 'jpeg', 'png'], true)) {
			$result['skippedReason'] = "Selected watermark source has unsupported extension .$extension.";
			return $result;
		}

		if (!$result['selectedSource']['isUrl'] && empty($result['selectedSource']['exists'])) {
			$result['skippedReason'] = 'Selected watermark source file does not exist on this server.';
			return $result;
		}

		$result['active'] = true;

		return $result;
	}

	/**
	 * Return a configured watermark path/URL source, or null when not configured.
	 *
	 * @return array|null
	 */
	protected function getConfiguredVideoWatermarkSource(): ?array
	{
		$settings = Transcoder::$plugin->getSettings();
		$path = trim((string)App::parseEnv((string)$settings->videoWatermarkPath));
		if ($path !== '') {
			$resolvedPath = Craft::getAlias($path, false) ?: $path;

			return [
				'assetId' => null,
				'source' => 'config:path',
				'sourceId' => 'path-' . substr(sha1($resolvedPath), 0, 12),
				'label' => $path,
				'path' => $resolvedPath,
			];
		}

		$url = trim((string)App::parseEnv((string)$settings->videoWatermarkUrl));
		if ($url !== '') {
			if (!$this->isUrl($url)) {
				Craft::warning("Transcoder: configured video watermark URL is not a valid absolute URL: $url", __METHOD__);
				return null;
			}

			return [
				'assetId' => null,
				'source' => 'config:url',
				'sourceId' => 'url-' . substr(sha1($url), 0, 12),
				'label' => $url,
				'path' => $url,
			];
		}

		return null;
	}

	/**
	 * Return the selected watermark asset source, or null when unavailable.
	 *
	 * @param mixed $value
	 * @return array|null
	 * @throws InvalidConfigException
	 */
	protected function getAssetVideoWatermarkSource(mixed $value): ?array
	{
		$assetId = $this->getVideoWatermarkAssetId($value);
		if ($assetId === null) {
			return null;
		}

		$asset = Asset::find()->id($assetId)->one();
		if (!$asset instanceof Asset) {
			Craft::warning("Transcoder: video watermark asset $assetId could not be found.", __METHOD__);
			return null;
		}

		$normalized = $this->normalizeFilePath($asset);
		$watermarkPath = $normalized['path'] ?? ($normalized['url'] ?? '');
		if ($watermarkPath === '') {
			Craft::warning("Transcoder: video watermark asset $assetId did not resolve to a path or URL.", __METHOD__);
			return null;
		}

		return [
			'assetId' => $assetId,
			'source' => 'asset',
			'sourceId' => 'asset-' . $assetId,
			'label' => 'asset ' . $assetId,
			'path' => $watermarkPath,
		];
	}

	/**
	 * Return the lowercase extension from a local path or URL.
	 *
	 * @param string $path
	 * @return string
	 */
	protected function getPathOrUrlExtension(string $path): string
	{
		$pathPart = $this->isUrl($path)
			? (parse_url($path, PHP_URL_PATH) ?: '')
			: $path;

		return strtolower(pathinfo($pathPart, PATHINFO_EXTENSION));
	}

	/**
	 * Extract the selected watermark asset ID from the settings value.
	 *
	 * @param mixed $value
	 * @return int|null
	 */
	protected function getVideoWatermarkAssetId(mixed $value): ?int
	{
		if (is_array($value)) {
			$value = reset($value);
		}

		$value = (int)$value;
		return $value > 0 ? $value : null;
	}

	/**
	 * Return video filters that should run before scaling.
	 *
	 * @param array $options
	 * @return array
	 */
	protected function getPreVideoFilters(array $options): array
	{
		$filters = $options['preVideoFilters'] ?? [];
		if (is_string($filters) && $filters !== '') {
			$filters = [$filters];
		}
		if (!is_array($filters)) {
			return [];
		}

		return array_values(array_filter($filters, static fn($filter) => is_string($filter) && $filter !== ''));
	}

	/**
	 * Join ffmpeg video filters into a single filter chain.
	 *
	 * @param array $filters
	 * @return string
	 */
	protected function joinVideoFilters(array $filters): string
	{
		return implode(',', array_values(array_filter($filters)));
	}

	/**
	 * Detect a safe crop filter for videos with black bars.
	 *
	 * @param string $filePath
	 * @return string|null
	 * @throws InvalidConfigException
	 */
	protected function detectVideoBlackBarCrop(string $filePath): ?string
	{
		$info = $this->getFileInfo($filePath, true) ?? [];
		$sourceWidth = (int)($info['width'] ?? 0);
		$sourceHeight = (int)($info['height'] ?? 0);
		$duration = (float)($info['duration'] ?? 0);
		Craft::info("Transcoder: cropdetect source dimensions for $filePath: {$sourceWidth}x{$sourceHeight}, duration {$duration}", __METHOD__);

		if ($sourceWidth <= 0 || $sourceHeight <= 0) {
			Craft::warning("Transcoder: could not detect source dimensions for auto crop: $filePath", __METHOD__);
			return null;
		}

		$crops = [];
		foreach ($this->getCropDetectSampleTimes($duration) as $sampleTime) {
			$crop = $this->detectVideoBlackBarCropAtTime($filePath, $sampleTime, $sourceWidth, $sourceHeight);
			if ($crop !== null && $this->isDetectedCropSafe($crop, $sourceWidth, $sourceHeight)) {
				$key = implode(':', $crop);
				$crops[$key] = ($crops[$key] ?? 0) + 1;
			}
		}

		if (empty($crops)) {
			Craft::info("Transcoder: no safe black-bar crop detected for $filePath", __METHOD__);
			return null;
		}

		arsort($crops);
		[$width, $height, $x, $y] = array_map('intval', explode(':', (string)array_key_first($crops)));
		Craft::info('Transcoder: selected video crop for ' . $filePath . ': crop=' . $this->formatCrop($width, $height, $x, $y) . ' from candidates ' . JsonHelper::encode($crops), __METHOD__);

		return 'crop=' . $this->formatCrop($width, $height, $x, $y);
	}

	/**
	 * Return representative sample times for ffmpeg cropdetect.
	 *
	 * @param float $duration
	 * @return array
	 */
	protected function getCropDetectSampleTimes(float $duration): array
	{
		if ($duration <= 0) {
			return [0.5, 2.0, 5.0];
		}

		$latest = max(0.5, $duration - 1.0);
		$sampleTimes = [
			1.0,
			min(3.0, $latest),
			$duration * 0.25,
			$duration * 0.5,
			$duration * 0.75,
		];

		$sampleTimes = array_map(static fn($time) => round(max(0.2, min($time, $latest)), 2), $sampleTimes);

		return array_values(array_unique($sampleTimes));
	}

	/**
	 * Run ffmpeg cropdetect at a single timestamp.
	 *
	 * @param string $filePath
	 * @param float $sampleTime
	 * @param int $sourceWidth
	 * @param int $sourceHeight
	 * @return array|null
	 */
	protected function detectVideoBlackBarCropAtTime(string $filePath, float $sampleTime, int $sourceWidth, int $sourceHeight): ?array
	{
		$settings = Transcoder::$plugin->getSettings();
		$command = $settings['ffmpegPath']
			. ' -hide_banner -nostdin'
			. ' -ss ' . escapeshellarg((string)$sampleTime)
			. $this->getFfmpegInputArgs($filePath)
			. ' -t 1 -vf cropdetect=24:16:0 -f null - 2>&1';

		$output = $this->executeShellCommand($command);
		Craft::info("Transcoder cropdetect command: $command", __METHOD__);

		if (!preg_match_all('/crop=(\d+):(\d+):(\d+):(\d+)/', $output, $matches, PREG_SET_ORDER)) {
			Craft::info('Transcoder: cropdetect produced no crop output at sample ' . $sampleTime . 's for ' . $filePath, __METHOD__);
			return null;
		}

		$lastMatch = end($matches);

		$rawCrop = [
			(int)$lastMatch[1],
			(int)$lastMatch[2],
			(int)$lastMatch[3],
			(int)$lastMatch[4],
		];
		$crop = $this->adjustDetectedCropToWideContentBand($rawCrop, $sourceWidth, $sourceHeight);
		Craft::info(
			'Transcoder: cropdetect sample '
			. $sampleTime
			. 's raw crop='
			. $this->formatCrop(...$rawCrop)
			. ', adjusted crop='
			. $this->formatCrop(...$crop),
			__METHOD__
		);

		return $crop;
	}

	/**
	 * Convert a full-width TikTok-style crop to the embedded 16:9 video band.
	 *
	 * @param array $crop
	 * @param int $sourceWidth
	 * @param int $sourceHeight
	 * @return array
	 */
	protected function adjustDetectedCropToWideContentBand(array $crop, int $sourceWidth, int $sourceHeight): array
	{
		[$width, $height, $x, $y] = $crop;
		if ($width <= 0 || $height <= 0) {
			return $crop;
		}

		$aspectRatio = $width / $height;
		if ($aspectRatio >= 1.45 && $aspectRatio <= 2.15) {
			return $crop;
		}

		$targetAspectRatio = 16 / 9;
		$targetHeight = (int)round(($width / $targetAspectRatio) / 2) * 2;
		$isPortraitSource = $sourceHeight > $sourceWidth;
		$isFullWidthCrop = abs($width - $sourceWidth) <= 4 && $x <= 4;
		$hasRoomForWideBand = $targetHeight > 0 && $targetHeight < $height;

		if ($isPortraitSource && $isFullWidthCrop && $hasRoomForWideBand) {
			$newY = (int)floor((($y + $height - $targetHeight) / 2)) * 2;
			$newY = max(0, min($newY, $sourceHeight - $targetHeight));
			return [$width, $targetHeight, $x, $newY];
		}

		return $crop;
	}

	/**
	 * Format crop values for ffmpeg.
	 *
	 * @param int $width
	 * @param int $height
	 * @param int $x
	 * @param int $y
	 * @return string
	 */
	protected function formatCrop(int $width, int $height, int $x, int $y): string
	{
		return $width . ':' . $height . ':' . $x . ':' . $y;
	}

	/**
	 * Only apply cropdetect results that look intentional and safe.
	 *
	 * @param array $crop
	 * @param int $sourceWidth
	 * @param int $sourceHeight
	 * @return bool
	 */
	protected function isDetectedCropSafe(array $crop, int $sourceWidth, int $sourceHeight): bool
	{
		if (count($crop) !== 4 || count(array_filter($crop, 'is_int')) !== 4) {
			return false;
		}
		[$width, $height, $x, $y] = array_map('intval', $crop);
		if ($width <= 0 || $height <= 0 || $x < 0 || $y < 0) {
			return false;
		}

		if ($width > $sourceWidth || $height > $sourceHeight || ($x + $width) > ($sourceWidth + 2) || ($y + $height) > ($sourceHeight + 2)) {
			return false;
		}

		$removedWidth = $sourceWidth - $width;
		$removedHeight = $sourceHeight - $height;
		$removesMeaningfulBars = $removedWidth >= max(16, $sourceWidth * 0.04)
			|| $removedHeight >= max(16, $sourceHeight * 0.04);
		if (!$removesMeaningfulBars) {
			return false;
		}

		$keepsEnoughImage = ($width / $sourceWidth) >= 0.25
			&& ($height / $sourceHeight) >= 0.25
			&& (($width * $height) / ($sourceWidth * $sourceHeight)) >= 0.2;
		if (!$keepsEnoughImage) {
			return false;
		}

		return $width % 2 === 0 && $height % 2 === 0;
	}

	// Protected Methods
	// =========================================================================

	/**
	 * Combine the options arrays
	 *
	 * @param string $defaultName
	 * @param array $options
	 *
	 * @return array
	 */
	protected function coalesceOptions(string $defaultName, array $options): array
	{
		// Default options
		$settings = Transcoder::$plugin->getSettings();
		$defaultOptions = $settings[$defaultName];

		// Coalesce the sanitized passed in $options with the $defaultOptions
		return array_merge($defaultOptions, $this->sanitizeMediaOptions($options));
	}

	/**
	 * Drop caller-supplied media options whose values are not valid for the
	 * ffmpeg argument they end up in. Options reach shell commands and ffmpeg
	 * filter graphs, so anything unexpected falls back to the configured default.
	 *
	 * @param array $options
	 * @return array
	 */
	public function sanitizeMediaOptions(array $options): array
	{
		$settings = Transcoder::$plugin->getSettings();
		$sanitized = [];

		foreach ($options as $name => $value) {
			if (!is_string($name)) {
				continue;
			}
			if ($value === null || $value === '' || is_bool($value)) {
				$sanitized[$name] = $value;
				continue;
			}
			if ($name === 'preVideoFilters') {
				$filters = is_string($value) ? [$value] : $value;
				if (is_array($filters)) {
					$sanitized[$name] = array_values(array_filter(
						$filters,
						static fn($filter) => is_string($filter) && self::isSafeFilterValue($filter)
					));
				}
				continue;
			}
			if (!is_scalar($value)) {
				Craft::warning("Transcoder: ignoring non-scalar media option `$name`.", __METHOD__);
				continue;
			}

			$value = (string)$value;
			$pattern = self::MEDIA_OPTION_PATTERNS[$name] ?? '/^[A-Za-z0-9_.:\-]{0,64}$/';
			$valid = match ($name) {
				'videoEncoder' => isset($settings['videoEncoders'][$value]),
				'audioEncoder' => isset($settings['audioEncoders'][$value]),
				default => (bool)preg_match($pattern, $value),
			};
			if (!$valid) {
				Craft::warning("Transcoder: ignoring invalid value for media option `$name`.", __METHOD__);
				continue;
			}
			$sanitized[$name] = $options[$name];
		}

		return $sanitized;
	}

	/**
	 * Whether an ffmpeg filter string is free of characters that could escape
	 * the filter graph or read local files through filter options.
	 *
	 * @param string $filter
	 * @return bool
	 */
	protected static function isSafeFilterValue(string $filter): bool
	{
		return $filter !== ''
			&& strlen($filter) <= 256
			&& (bool)preg_match('/^[A-Za-z0-9_.:=,()\/*+\-\[\] ]+$/', $filter)
			&& !preg_match('/\b(file|movie|amovie|drawtext|subtitles|ass|sendcmd|zmq)\b/i', $filter);
	}

	/**
	 * Return video status data by key, for controller polling.
	 *
	 * @param string $key
	 * @return array
	 */
	public function getVideoStatusByKey(string $key): array
	{
		$status = $this->readVideoStatus($key);
		if (empty($status)) {
			return [
				'status' => 'unknown',
				'url' => '',
				'progress' => 0,
			];
		}

		if ($this->isVideoPosterStatusActive($status)
			&& (empty($status['lockFile']) || !is_file($status['lockFile']))
		) {
			return $this->sanitizeVideoStatus($status);
		}

		if (!empty($status['encodedFile']) && is_file($status['encodedFile']) && filesize($status['encodedFile']) > 0) {
			$lockFile = $status['lockFile'] ?? null;
			$progressFile = $status['progressFile'] ?? null;
			if (!$lockFile || !is_file($lockFile) || $this->isEncodeLockStale($lockFile, $progressFile)) {
				$failure = $this->getVideoEncodeFailure($status, $status);
				if ($failure) {
					$this->removeEncodeTempFiles($lockFile, $progressFile);
					@unlink($status['encodedFile']);
					$status = array_merge($status, [
						'status' => 'error',
						'url' => '',
						'progress' => 0,
					], $failure);
					$this->writeVideoStatusByKey($key, $status);
					return $this->sanitizeVideoStatus($status);
				}
				$this->removeEncodeTempFiles($lockFile, $progressFile);
				$status['status'] = 'ok';
				$status['url'] = $status['publicUrl'] ?? ($status['url'] ?? '');
				$status['progress'] = 100;
				$this->writeVideoStatusByKey($key, $status);
				return $this->sanitizeVideoStatus($status);
			}
		}

		if (($status['status'] ?? null) === 'encoding'
			&& !empty($status['lockFile'])
			&& $this->isEncodeLockStale($status['lockFile'], $status['progressFile'] ?? null)
		) {
			$failure = $this->getVideoEncodeFailure($status, $status);
			$this->terminateEncodeProcess($status['lockFile'], $status['progressFile'] ?? null);
			$status = array_merge($status, [
				'status' => 'error',
				'url' => '',
				'progress' => 0,
				'error' => Craft::t('transcoder', 'Video encoding failed due to a server error (process crashed, ffmpeg error)'),
			], $failure ?? []);
			$this->writeVideoStatusByKey($key, $status);
			return $this->sanitizeVideoStatus($status);
		}

		if (($status['filename'] ?? null) && ($status['status'] ?? null) === 'encoding') {
			$status = array_merge($status, $this->getProgressData($status['filename']));
		}

		return $this->sanitizeVideoStatus($status);
	}

	/**
	 * Build destination and status metadata for a video encode.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @return array
	 * @throws InvalidConfigException
	 */
	protected function getVideoOutputInfo(Asset|string $filePath, array $videoOptions, bool $checkOriginalExists = true): array
	{
		$filePath = $this->resolveVideoAssetInput($filePath);
		$settings = Transcoder::$plugin->getSettings();
		$subfolder = $this->getSubfolderFromPath($filePath);
		$normalized = $this->normalizeFilePath($filePath);
		$originalExists = false;
		$filePathResolved = null;

		if (isset($normalized['url'])) {
			$filePathResolved = $normalized['url'];
			$originalExists = $checkOriginalExists && $this->doesRemoteFileExist($filePathResolved);
		} elseif (isset($normalized['path'])) {
			$filePathResolved = $normalized['path'];
			$originalExists = $checkOriginalExists && file_exists($filePathResolved);
		}

		$outputLocation = $this->getMediaOutputLocation('video', $subfolder);
		$destVideoPath = $outputLocation['path'];
		$urlBase = $outputLocation['url'];

		$videoOptions = $this->coalesceOptions('defaultVideoOptions', $videoOptions);
		$videoEncoders = $settings['videoEncoders'];
		$thisEncoder = $videoEncoders[$videoOptions['videoEncoder']];
		$videoOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
		$videoOptions['autoCropVideoBlackBars'] = (bool)$settings->autoCropVideoBlackBars;
		$canonicalVideoFile = $this->getVideoEncodedFilename(
			$filePath instanceof Asset ? $filePath : ($filePathResolved ?? ''),
			$videoOptions
		);
		$videoFilenameCandidates = $this->getVideoFilenameCandidates(
			$filePath,
			$filePathResolved,
			$videoOptions,
			$canonicalVideoFile
		);
		$destVideoFile = $this->getExistingVideoFilenameCandidate(
			$destVideoPath,
			$filePath,
			$filePathResolved,
			$videoOptions,
			$canonicalVideoFile
		);

		$videoFilenameCandidates = array_values(array_unique(array_merge([$destVideoFile], $videoFilenameCandidates)));

		return [
			'source' => $filePathResolved,
			'originalExists' => $originalExists,
			'filename' => $destVideoFile,
			'encodedFile' => $destVideoPath . $destVideoFile,
			'publicUrl' => $urlBase . '/' . $destVideoFile,
			'canonicalFilename' => $canonicalVideoFile,
			'canonicalEncodedFile' => $destVideoPath . $canonicalVideoFile,
			'canonicalPublicUrl' => $urlBase . '/' . $canonicalVideoFile,
			'lockFile' => $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destVideoFile . '.lock',
			'progressFile' => $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $destVideoFile . '.progress',
			'filenameCandidates' => $videoFilenameCandidates,
		];
	}

	/**
	 * Return the first existing encoded video filename from current and legacy candidates.
	 *
	 * @param string $destVideoPath
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $videoOptions
	 * @param string $primaryFilename
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function getExistingVideoFilenameCandidate(
		string $destVideoPath,
		Asset|string $filePath,
		?string $filePathResolved,
		array $videoOptions,
		string $primaryFilename
	): string {
		$candidates = $this->getVideoFilenameCandidates($filePath, $filePathResolved, $videoOptions, $primaryFilename);
		foreach ($candidates as $filename) {
			$encodedFile = $destVideoPath . $filename;
			if (is_file($encodedFile) && filesize($encodedFile) > 0) {
				return $filename;
			}
		}

		foreach ($candidates as $filename) {
			$lockFile = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $filename . '.lock';
			if (is_file($lockFile) && $this->isProcessRunningFromLockFile($lockFile)) {
				return $filename;
			}
		}

		return $primaryFilename;
	}

	/**
	 * Return current and legacy encoded video filename candidates.
	 *
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $videoOptions
	 * @param string $primaryFilename
	 * @return array
	 * @throws InvalidConfigException
	 */
	protected function getVideoFilenameCandidates(
		Asset|string $filePath,
		?string $filePathResolved,
		array $videoOptions,
		string $primaryFilename
	): array {
		$candidates = [$primaryFilename];
		if ($filePath instanceof Asset) {
			// Keep the 4.4.42-4.4.43 name near the front so read-only remote
			// checks find it within their deliberately small HTTP request budget.
			$candidates[] = $this->getLegacyAssetIdVideoEncodedFilename($filePath, $videoOptions);
		}
		$legacyInputs = [$filePath];

		if ($filePathResolved !== null && $filePathResolved !== '') {
			$legacyInputs[] = $filePathResolved;
		}

		if ($filePath instanceof Asset) {
			$assetUrl = $filePath->getUrl();
			if ($assetUrl) {
				$legacyInputs[] = $assetUrl;
			}
			if ($filePath->filename) {
				$legacyInputs[] = $filePath->filename;
			}
		}

		$seenInputs = [];
		foreach ($legacyInputs as $legacyInput) {
			if ($legacyInput === '') {
				continue;
			}

			$inputKey = $legacyInput instanceof Asset
				? 'asset:' . ($legacyInput->id ?: spl_object_id($legacyInput))
				: 'string:' . $legacyInput;
			if (isset($seenInputs[$inputKey])) {
				continue;
			}
			$seenInputs[$inputKey] = true;

			$candidates[] = $this->getVideoEncodedFilename($legacyInput, $videoOptions, 'source', false);
			$candidates[] = $this->getVideoEncodedFilename($legacyInput, $videoOptions, 'source', true);
			$candidates[] = $this->getVideoEncodedFilename($legacyInput, $videoOptions, 'options');
			$candidates[] = $this->getFilename(
				$legacyInput,
				$videoOptions,
				array_values(array_diff(self::EXCLUDE_PARAMS, ['videoBitRate']))
			);

			if ($legacyInput instanceof Asset) {
				$candidates[] = $this->getLegacyAssetIdVideoEncodedFilename($legacyInput, $videoOptions, 'source', false);
				$candidates[] = $this->getLegacyAssetIdVideoEncodedFilename($legacyInput, $videoOptions, 'source', true);
				$candidates[] = $this->getLegacyAssetIdVideoEncodedFilename($legacyInput, $videoOptions, 'options');
				$candidates[] = $this->getLegacyAssetIdFilename(
					$legacyInput,
					$videoOptions,
					array_values(array_diff(self::EXCLUDE_PARAMS, ['videoBitRate']))
				);
			}
		}

		$candidates = array_values(array_unique(array_filter($candidates)));
		if ($filePath instanceof Asset) {
			// Never pick up an output that another Asset with the same source name owns.
			$candidates = array_values(array_filter(
				$candidates,
				fn(string $candidate) => !$this->isVideoOutputOwnedByOtherAsset($filePath, $candidate)
			));
		}

		return $candidates;
	}

	/**
	 * Return the first existing GIF filename from current and legacy candidates.
	 *
	 * @param string $destGifPath
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $gifOptions
	 * @param string $primaryFilename
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function getExistingGifFilenameCandidate(
		string $destGifPath,
		Asset|string $filePath,
		?string $filePathResolved,
		array $gifOptions,
		string $primaryFilename
	): string {
		foreach ($this->getGifFilenameCandidates($filePath, $filePathResolved, $gifOptions, $primaryFilename) as $filename) {
			$encodedFile = $destGifPath . $filename;
			if (is_file($encodedFile) && filesize($encodedFile) > 0) {
				return $filename;
			}
		}

		return $primaryFilename;
	}

	/**
	 * Return current and legacy GIF filename candidates.
	 *
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $gifOptions
	 * @param string $primaryFilename
	 * @return array
	 * @throws InvalidConfigException
	 */
	protected function getGifFilenameCandidates(
		Asset|string $filePath,
		?string $filePathResolved,
		array $gifOptions,
		string $primaryFilename
	): array {
		$candidates = [$primaryFilename];
		$legacyInputs = [$filePath];

		if ($filePathResolved !== null && $filePathResolved !== '') {
			$legacyInputs[] = $filePathResolved;
		}

		if ($filePath instanceof Asset) {
			$assetUrl = $filePath->getUrl();
			if ($assetUrl) {
				$legacyInputs[] = $assetUrl;
			}
		}

		$seenInputs = [];
		foreach ($legacyInputs as $legacyInput) {
			if ($legacyInput === '') {
				continue;
			}

			$inputKey = $legacyInput instanceof Asset
				? 'asset:' . ($legacyInput->id ?: spl_object_id($legacyInput))
				: 'string:' . $legacyInput;
			if (isset($seenInputs[$inputKey])) {
				continue;
			}
			$seenInputs[$inputKey] = true;

			$candidates[] = $this->getFilename($legacyInput, $gifOptions);
			$candidates[] = $this->getFilename(
				$legacyInput,
				$gifOptions,
				array_values(array_diff(self::EXCLUDE_PARAMS, ['videoBitRate']))
			);

			if ($legacyInput instanceof Asset) {
				$candidates[] = $this->getLegacyAssetIdFilename($legacyInput, $gifOptions);
				$candidates[] = $this->getLegacyAssetIdFilename(
					$legacyInput,
					$gifOptions,
					array_values(array_diff(self::EXCLUDE_PARAMS, ['videoBitRate']))
				);
			}
		}

		return array_values(array_unique(array_filter($candidates)));
	}

	/**
	 * Return the first existing thumbnail/poster filename from current and legacy candidates.
	 *
	 * @param string $destThumbnailPath
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $thumbnailOptions
	 * @param string $primaryFilename
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function getExistingThumbnailFilenameCandidate(
		string $destThumbnailPath,
		Asset|string $filePath,
		?string $filePathResolved,
		array $thumbnailOptions,
		string $primaryFilename
	): string {
		foreach ($this->getThumbnailFilenameCandidates($filePath, $filePathResolved, $thumbnailOptions, $primaryFilename) as $filename) {
			$thumbnailFile = $destThumbnailPath . $filename;
			if (is_file($thumbnailFile) && filesize($thumbnailFile) > 0) {
				return $filename;
			}
		}

		return $primaryFilename;
	}

	/**
	 * Return current and legacy thumbnail/poster filename candidates.
	 *
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $thumbnailOptions
	 * @param string $primaryFilename
	 * @return array
	 * @throws InvalidConfigException
	 */
	protected function getThumbnailFilenameCandidates(
		Asset|string $filePath,
		?string $filePathResolved,
		array $thumbnailOptions,
		string $primaryFilename
	): array {
		$candidates = [$primaryFilename];
		$legacyInputs = [$filePath];
		$thumbnailFilenameExcludeParams = $this->getThumbnailFilenameExcludeParams();

		if ($filePathResolved !== null && $filePathResolved !== '') {
			$legacyInputs[] = $filePathResolved;
		}

		if ($filePath instanceof Asset) {
			$assetUrl = $filePath->getUrl();
			if ($assetUrl) {
				$legacyInputs[] = $assetUrl;
			}
			if ($filePath->filename) {
				$legacyInputs[] = $filePath->filename;
			}
		}

		$thumbnailOptionsWithoutPosterFormat = $thumbnailOptions;
		unset($thumbnailOptionsWithoutPosterFormat['posterFormat']);
		$thumbnailOptionsWithoutPreventBlackBars = $thumbnailOptions;
		unset($thumbnailOptionsWithoutPreventBlackBars['preventBlackBars']);
		$thumbnailOptionsWithoutPosterRuntimeOptions = $thumbnailOptions;
		unset($thumbnailOptionsWithoutPosterRuntimeOptions['posterFormat'], $thumbnailOptionsWithoutPosterRuntimeOptions['preventBlackBars']);

		$seenInputs = [];
		foreach ($legacyInputs as $legacyInput) {
			if ($legacyInput === '') {
				continue;
			}

			$inputKey = $legacyInput instanceof Asset
				? 'asset:' . ($legacyInput->id ?: spl_object_id($legacyInput))
				: 'string:' . $legacyInput;
			if (isset($seenInputs[$inputKey])) {
				continue;
			}
			$seenInputs[$inputKey] = true;

			$candidates[] = $this->getFilename($legacyInput, $thumbnailOptions, $thumbnailFilenameExcludeParams);
			$candidates[] = $this->getFilename($legacyInput, $thumbnailOptions);
			$candidates[] = $this->getFilename($legacyInput, $thumbnailOptionsWithoutPosterFormat);
			$candidates[] = $this->getFilename($legacyInput, $thumbnailOptionsWithoutPreventBlackBars);
			$candidates[] = $this->getFilename($legacyInput, $thumbnailOptionsWithoutPosterRuntimeOptions);
			$candidates[] = $this->getFilename(
				$legacyInput,
				$thumbnailOptions,
				array_values(array_unique(array_merge(self::EXCLUDE_PARAMS, ['posterFormat'])))
			);
			$candidates[] = $this->getFilename(
				$legacyInput,
				$thumbnailOptions,
				array_values(array_unique(array_merge(self::EXCLUDE_PARAMS, ['posterFormat', 'preventBlackBars'])))
			);

			if ($legacyInput instanceof Asset) {
				$candidates[] = $this->getLegacyAssetIdFilename($legacyInput, $thumbnailOptions, $thumbnailFilenameExcludeParams);
				$candidates[] = $this->getLegacyAssetIdFilename($legacyInput, $thumbnailOptions);
				$candidates[] = $this->getLegacyAssetIdFilename($legacyInput, $thumbnailOptionsWithoutPosterFormat);
				$candidates[] = $this->getLegacyAssetIdFilename($legacyInput, $thumbnailOptionsWithoutPreventBlackBars);
				$candidates[] = $this->getLegacyAssetIdFilename($legacyInput, $thumbnailOptionsWithoutPosterRuntimeOptions);
				$candidates[] = $this->getLegacyAssetIdFilename(
					$legacyInput,
					$thumbnailOptions,
					array_values(array_unique(array_merge(self::EXCLUDE_PARAMS, ['posterFormat'])))
				);
				$candidates[] = $this->getLegacyAssetIdFilename(
					$legacyInput,
					$thumbnailOptions,
					array_values(array_unique(array_merge(self::EXCLUDE_PARAMS, ['posterFormat', 'preventBlackBars'])))
				);
			}
		}

		return array_values(array_unique(array_filter($candidates)));
	}

	/**
	 * Return excluded option keys for poster/thumbnail filenames.
	 *
	 * @return array
	 */
	protected function getThumbnailFilenameExcludeParams(): array
	{
		return array_values(array_unique(array_merge(self::EXCLUDE_PARAMS, [
			'posterFormat',
			'preventBlackBars',
		])));
	}

	/**
	 * Return excluded filename option keys for a video filename strategy.
	 *
	 * @param array $videoOptions
	 * @param string|null $strategy
	 * @return array
	 */
	protected function getVideoFilenameExcludeParams(array $videoOptions, ?string $strategy = null): array
	{
		$strategy ??= Transcoder::$plugin->getSettings()->videoFilenameStrategy ?: 'source';

		if ($strategy === 'options') {
			return self::EXCLUDE_PARAMS;
		}

		return array_values(array_unique(array_merge(self::EXCLUDE_PARAMS, array_keys($videoOptions))));
	}

	/**
	 * Return the encoded video filename for a strategy.
	 *
	 * Source-based video filenames intentionally ignore the legacy global
	 * useHashedNames setting so the filename matches the current source asset.
	 * Hashed source filenames are still checked as legacy candidates.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param string|null $strategy
	 * @param bool|null $useHashedNames
	 * @return string
	 * @throws InvalidConfigException
	 */
	protected function getVideoEncodedFilename(
		Asset|string $filePath,
		array $videoOptions,
		?string $strategy = null,
		?bool $useHashedNames = null
	): string {
		$isPrimary = $strategy === null && $useHashedNames === null;
		$strategy ??= Transcoder::$plugin->getSettings()->videoFilenameStrategy ?: 'source';
		if ($useHashedNames === null && $strategy === 'source') {
			$useHashedNames = false;
		}

		$filename = $this->getFilename(
			$filePath,
			$videoOptions,
			$this->getVideoFilenameExcludeParams($videoOptions, $strategy),
			$useHashedNames
		);

		// Same-named sources in different volumes map to the same output path.
		// When another Asset already owns it, fall back to the Asset-ID name.
		if ($isPrimary && $filePath instanceof Asset && $this->isVideoOutputOwnedByOtherAsset($filePath, $filename)) {
			return $this->getLegacyAssetIdVideoEncodedFilename($filePath, $videoOptions, $strategy, $useHashedNames);
		}

		return $filename;
	}

	/**
	 * Return the ownership marker path for an encoded video output file.
	 *
	 * @param string $encodedFile
	 * @return string
	 */
	protected function getVideoOutputOwnerPath(string $encodedFile): string
	{
		return Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'transcoder-owners'
			. DIRECTORY_SEPARATOR . sha1(FileHelper::normalizePath($encodedFile)) . '.json';
	}

	/**
	 * Record which Asset an encoded video output belongs to, unless another
	 * existing Asset already owns it.
	 *
	 * @param Asset $asset
	 * @param string $encodedFile
	 * @return void
	 */
	protected function claimVideoOutput(Asset $asset, string $encodedFile): void
	{
		if (!$asset->id) {
			return;
		}

		$ownerPath = $this->getVideoOutputOwnerPath($encodedFile);
		$ownerId = $this->getVideoOutputOwnerId($encodedFile);
		if ($ownerId === (int)$asset->id || ($ownerId !== null && $this->doesAssetExist($ownerId))) {
			return;
		}

		try {
			FileHelper::writeToFile($ownerPath, JsonHelper::encode([
				'assetId' => (int)$asset->id,
				'path' => $encodedFile,
				'claimedAt' => time(),
			]));
		} catch (Throwable $e) {
			Craft::warning('Transcoder could not record output ownership for asset #' . $asset->id . ': ' . $e->getMessage(), __METHOD__);
		}
	}

	/**
	 * Return the Asset ID recorded as owner of an encoded video output.
	 *
	 * @param string $encodedFile
	 * @return int|null
	 */
	protected function getVideoOutputOwnerId(string $encodedFile): ?int
	{
		$ownerPath = $this->getVideoOutputOwnerPath($encodedFile);
		if (!is_file($ownerPath)) {
			return null;
		}

		$owner = JsonHelper::decodeIfJson((string)@file_get_contents($ownerPath), true);

		return is_array($owner) && isset($owner['assetId']) && is_numeric($owner['assetId'])
			? (int)$owner['assetId']
			: null;
	}

	/**
	 * Whether a canonical video output in this Asset's output folder belongs to
	 * a different, still existing Asset.
	 *
	 * @param Asset $asset
	 * @param string $filename
	 * @return bool
	 */
	protected function isVideoOutputOwnedByOtherAsset(Asset $asset, string $filename): bool
	{
		if (!$asset->id) {
			return false;
		}

		$encodedFile = $this->getMediaOutputLocation('video', $this->getSubfolderFromPath($asset))['path'] . $filename;
		$ownerId = $this->getVideoOutputOwnerId($encodedFile);

		return $ownerId !== null && $ownerId !== (int)$asset->id && $this->doesAssetExist($ownerId);
	}

	/**
	 * Whether an absolute output path belongs to a different, still existing Asset.
	 *
	 * @param Asset $asset
	 * @param string $path
	 * @return bool
	 */
	protected function isOutputOwnedByOtherAsset(Asset $asset, string $path): bool
	{
		$ownerId = $this->getVideoOutputOwnerId($path);

		return $ownerId !== null && $ownerId !== (int)$asset->id && $this->doesAssetExist($ownerId);
	}

	/**
	 * @param int $assetId
	 * @return bool
	 */
	protected function doesAssetExist(int $assetId): bool
	{
		if (!array_key_exists($assetId, $this->assetExistsCache)) {
			$this->assetExistsCache[$assetId] = Asset::find()->id($assetId)->status(null)->exists();
		}

		return $this->assetExistsCache[$assetId];
	}

	/**
	 * Reproduce the Asset-ID-qualified video filename used by 4.4.42-4.4.43.
	 */
	protected function getLegacyAssetIdVideoEncodedFilename(
		Asset $asset,
		array $videoOptions,
		?string $strategy = null,
		?bool $useHashedNames = null
	): string {
		$strategy ??= Transcoder::$plugin->getSettings()->videoFilenameStrategy ?: 'source';
		if ($useHashedNames === null && $strategy === 'source') {
			$useHashedNames = false;
		}

		return $this->getLegacyAssetIdFilename(
			$asset,
			$videoOptions,
			$this->getVideoFilenameExcludeParams($videoOptions, $strategy),
			$useHashedNames
		);
	}

	/**
	 * Return normalized server names allowed to start encode work.
	 *
	 * @return array
	 */
	protected function getAllowedEncodingServerNames(): array
	{
		$serverNames = Transcoder::$plugin->getSettings()->encodingServerNames;
		if (!is_array($serverNames)) {
			$serverNames = [$serverNames];
		}

		$result = [];

		foreach ($serverNames as $serverName) {
			foreach (explode(',', (string)App::parseEnv((string)$serverName)) as $part) {
				$part = strtolower(trim($part));
				if ($part !== '') {
					$result[] = $part;
				}
			}
		}

		return array_values(array_unique($result));
	}

	/**
	 * Return whether a current server name matches an allowed pattern.
	 *
	 * @param string $serverName
	 * @param string $allowedServerName
	 * @return bool
	 */
	protected function serverNameMatches(string $serverName, string $allowedServerName): bool
	{
		if ($serverName === $allowedServerName) {
			return true;
		}

		if (!str_contains($allowedServerName, '*')) {
			return false;
		}

		$pattern = '/^' . str_replace('\\*', '.*', preg_quote($allowedServerName, '/')) . '$/';

		return (bool)preg_match($pattern, $serverName);
	}

	/**
	 * Return the internal status storage metadata for a video output.
	 *
	 * @param array $outputInfo
	 * @return array
	 */
	protected function getVideoStatusStorageInfo(array $outputInfo): array
	{
		return [
			'filename' => $outputInfo['filename'],
			'publicUrl' => $outputInfo['publicUrl'],
			'encodedFile' => $outputInfo['encodedFile'],
			'lockFile' => $outputInfo['lockFile'],
			'progressFile' => $outputInfo['progressFile'],
		];
	}

	/**
	 * Return a completed video status from output info, preserving related status fields.
	 *
	 * @param array $outputInfo
	 * @param array $storedStatus
	 * @param bool $remoteDetected
	 * @return array
	 */
	protected function buildCompletedVideoStatus(array $outputInfo, array $storedStatus = [], bool $remoteDetected = false): array
	{
		$status = [
			'status' => 'ok',
			'url' => $outputInfo['publicUrl'],
			'progress' => 100,
		];
		if ($remoteDetected) {
			$status['detectedBy'] = 'publicUrl';
		}

		$status = array_merge($status, $this->getVideoPosterStatusFields($storedStatus));
		if (!$outputInfo['originalExists']) {
			$status['warning'] = 'Original video missing, serving encoded version';
		}
		if (!empty($storedStatus['watermarkWarning'])) {
			$status['warning'] = !empty($status['warning'])
				? $status['warning'] . ' ' . $storedStatus['watermarkWarning']
				: $storedStatus['watermarkWarning'];
			$status['watermarkWarning'] = $storedStatus['watermarkWarning'];
		}

		return $status;
	}

	/**
	 * Return video status for servers that may not start or track encoding.
	 *
	 * @param array $outputInfo
	 * @return array
	 */
	protected function getReadOnlyVideoStatus(array $outputInfo): array
	{
		$localOutputInfo = $this->findLocalEncodedVideoOutputInfo($outputInfo, false);
		if ($localOutputInfo !== null) {
			$localOutputInfo['originalExists'] = true;
			$status = $this->buildCompletedVideoStatus($localOutputInfo);
			$status['detectedBy'] = 'localFile';

			return $status;
		}

		$remoteOutputInfo = $this->findRemoteEncodedVideoOutputInfo($outputInfo, 4, false);
		if ($remoteOutputInfo !== null) {
			$remoteOutputInfo['originalExists'] = true;
			return $this->buildCompletedVideoStatus($remoteOutputInfo, [], true);
		}

		return [
			'status' => 'pending',
			'url' => '',
			'progress' => 0,
			'info' => Craft::t('transcoder', 'Encoded video is not available yet; this server is not allowed to encode.'),
		];
	}

	/**
	 * Return output info for an encoded video that exists locally.
	 *
	 * @param array $outputInfo
	 * @param bool $respectLocks
	 * @return array|null
	 */
	protected function findLocalEncodedVideoOutputInfo(array $outputInfo, bool $respectLocks = true): ?array
	{
		foreach ($this->getVideoOutputInfoCandidates($outputInfo) as $candidate) {
			if ($respectLocks && is_file($candidate['lockFile']) && $this->isProcessRunningFromLockFile($candidate['lockFile'])) {
				continue;
			}

			if (is_file($candidate['encodedFile']) && filesize($candidate['encodedFile']) >= self::MIN_VALID_VIDEO_FILE_SIZE) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Return output info for an encoded video that exists at a public URL.
	 *
	 * This lets frontend/load-balanced servers recover when local runtime status
	 * is not shared but the encoded files are available through the public asset URL.
	 *
	 * @param array $outputInfo
	 * @param int $maxCandidates
	 * @return array|null
	 */
	protected function findRemoteEncodedVideoOutputInfo(array $outputInfo, int $maxCandidates = 4, bool $respectLocks = true): ?array
	{
		$checked = 0;
		foreach ($this->getVideoOutputInfoCandidates($outputInfo) as $candidate) {
			if ($respectLocks && is_file($candidate['lockFile']) && $this->isProcessRunningFromLockFile($candidate['lockFile'])) {
				continue;
			}

			$publicUrl = (string)($candidate['publicUrl'] ?? '');
			if ($publicUrl === '') {
				continue;
			}

			$checked++;
			if ($this->doesRemoteFileExist($publicUrl, 1, 0)) {
				return $candidate;
			}

			if ($checked >= $maxCandidates) {
				break;
			}
		}

		return null;
	}

	/**
	 * Return output info variants for the primary and legacy video filename candidates.
	 *
	 * @param array $outputInfo
	 * @return array
	 */
	protected function getVideoOutputInfoCandidates(array $outputInfo): array
	{
		$filenames = array_values(array_unique(array_filter(array_merge(
			[(string)($outputInfo['filename'] ?? '')],
			$outputInfo['filenameCandidates'] ?? []
		))));

		$encodedDir = rtrim(dirname((string)$outputInfo['encodedFile']), DIRECTORY_SEPARATOR);
		$urlBase = rtrim(dirname((string)$outputInfo['publicUrl']), '/');
		$candidates = [];
		foreach ($filenames as $filename) {
			$candidate = $outputInfo;
			$candidate['filename'] = $filename;
			$candidate['encodedFile'] = $encodedDir . DIRECTORY_SEPARATOR . $filename;
			$candidate['publicUrl'] = $urlBase . '/' . $filename;
			$candidate['lockFile'] = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $filename . '.lock';
			$candidate['progressFile'] = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $filename . '.progress';
			$candidates[] = $candidate;
		}

		return $candidates;
	}

	/**
	 * Reduce status data to fields that are safe to return to untrusted
	 * clients. ffmpeg commands, logs, paths and raw error messages are only
	 * included when `$includeDetails` is true.
	 *
	 * @param array $status
	 * @param bool $includeDetails
	 * @return array
	 */
	public function getPublicStatus(array $status, bool $includeDetails = false): array
	{
		if ($includeDetails) {
			return $status;
		}

		$public = array_intersect_key($status, array_flip(self::PUBLIC_STATUS_FIELDS));
		if (!empty($status['error'])) {
			$public['error'] = 'Transcoding failed. Contact an administrator for details.';
		}
		if (!empty($status['posterError'])) {
			$public['posterError'] = 'Poster generation failed. Contact an administrator for details.';
		}

		return $public;
	}

	/**
	 * Remove internal file locations from status data.
	 *
	 * @param array $status
	 * @return array
	 */
	protected function sanitizeVideoStatus(array $status): array
	{
		unset($status['encodedFile'], $status['lockFile'], $status['progressFile'], $status['publicUrl']);

		return $status;
	}

	/**
	 * Add the asset id to stored status data when the source is a Craft asset.
	 *
	 * @param Asset|string $filePath
	 * @param array $status
	 * @return array
	 */
	protected function addAssetStatusInfo(Asset|string $filePath, array $status): array
	{
		if ($filePath instanceof Asset && $filePath->id) {
			$status['assetId'] = (int)$filePath->id;
		}

		return $status;
	}

	/**
	 * Find a recent queued/running encode for any equivalent source/options filename candidate.
	 *
	 * @param array $filenames
	 * @param string|null $excludeKey
	 * @return array
	 */
	protected function findActiveVideoStatusForFilenames(array $filenames, ?string $excludeKey = null): array
	{
		$filenames = array_flip(array_filter(array_unique($filenames)));
		if (empty($filenames)) {
			return [];
		}

		foreach ($this->getActiveVideoStatuses() as $status) {
			if ($excludeKey !== null && ($status['key'] ?? null) === $excludeKey) {
				continue;
			}

			$state = $status['status'] ?? null;
			if (!in_array($state, ['queued', 'encoding'], true)) {
				continue;
			}

			$filename = $status['filename'] ?? null;
			if (!$filename && !empty($status['encodedFile'])) {
				$filename = basename((string)$status['encodedFile']);
			}
			if (!$filename || !isset($filenames[$filename])) {
				continue;
			}

			$lockFile = $status['lockFile'] ?? null;
			$progressFile = $status['progressFile'] ?? null;
			if ($lockFile && is_file($lockFile) && $this->isProcessRunningFromLockFile($lockFile)) {
				return array_merge($status, $this->getProgressData($filename));
			}

			if ($this->isRecentVideoStatus($status, $state === 'queued' ? 1800 : 60)) {
				return $status;
			}

			$this->removeEncodeTempFiles($lockFile, $progressFile);
		}

		return [];
	}

	/**
	 * Return the encoded filename recorded in a status payload.
	 *
	 * @param array $status
	 * @return string
	 */
	protected function getStatusFilename(array $status): string
	{
		if (!empty($status['filename'])) {
			return basename((string)$status['filename']);
		}

		foreach (['encodedFile', 'url', 'publicUrl'] as $key) {
			if (empty($status[$key])) {
				continue;
			}
			$path = parse_url((string)$status[$key], PHP_URL_PATH) ?: (string)$status[$key];
			$filename = basename($path);
			if ($filename !== '') {
				return $filename;
			}
		}

		return '';
	}

	/**
	 * Find a recent queued/running video or poster status for the same Craft asset.
	 *
	 * GraphQL/CP saves can touch the same asset through multiple code paths. Those paths
	 * may carry different options or owner-title context, so the status key/filename check
	 * alone is not enough to stop duplicate queue jobs.
	 *
	 * @param Asset $asset
	 * @param string|null $excludeKey
	 * @param bool $includeVideo
	 * @param bool $includePosters
	 * @param array $filenameCandidates
	 * @param bool $cleanupStale
	 * @return array
	 */
	protected function findActiveVideoStatusForAsset(
		Asset $asset,
		?string $excludeKey = null,
		bool $includeVideo = true,
		bool $includePosters = true,
		array $filenameCandidates = [],
		bool $cleanupStale = true
	): array
	{
		if (!$asset->id) {
			return [];
		}

		$allowedFilenames = array_flip(array_filter(array_unique($filenameCandidates)));
		$filterByFilename = !empty($allowedFilenames);

		foreach ($this->getActiveVideoStatuses() as $status) {
			if ($excludeKey !== null && ($status['key'] ?? null) === $excludeKey) {
				continue;
			}

			if ((int)($status['assetId'] ?? 0) !== (int)$asset->id) {
				continue;
			}

			$filename = $status['filename'] ?? null;
			if (!$filename && !empty($status['encodedFile'])) {
				$filename = basename((string)$status['encodedFile']);
			}

			$videoState = $status['status'] ?? null;
			$posterState = $status['posterStatus'] ?? null;
			$videoActive = $includeVideo && in_array($videoState, ['queued', 'encoding'], true);
			$posterActive = $includePosters && in_array($posterState, ['queued', 'generating'], true);
			if (!$videoActive && !$posterActive) {
				continue;
			}
			if ($filterByFilename && $videoActive && (!$filename || !isset($allowedFilenames[$filename]))) {
				Craft::info(
					'Transcoder: ignoring active video status for asset #' . $asset->id . ' because filename ' . ($filename ?: 'unknown') . ' no longer matches the current source filename.',
					__METHOD__
				);
				continue;
			}

			$lockFile = $status['lockFile'] ?? null;
			$progressFile = $status['progressFile'] ?? null;
			if ($videoActive && $lockFile && is_file($lockFile) && $this->isProcessRunningFromLockFile($lockFile)) {
				return $filename ? array_merge($status, $this->getProgressData($filename)) : $status;
			}

			$maxAgeSeconds = $videoActive && $videoState === 'encoding' ? 60 : 1800;
			if ($this->isRecentVideoStatus($status, $maxAgeSeconds)) {
				return $status;
			}

			if ($videoActive && $cleanupStale) {
				$this->removeEncodeTempFiles($lockFile, $progressFile);
			}
		}

		return [];
	}

	/**
	 * Return whether a stored video status was updated recently enough to treat as active.
	 *
	 * @param array $status
	 * @param int $maxAgeSeconds
	 * @return bool
	 */
	protected function isRecentVideoStatus(array $status, int $maxAgeSeconds): bool
	{
		if (empty($status['updatedAt'])) {
			return false;
		}

		return time() - (int)$status['updatedAt'] <= $maxAgeSeconds;
	}

	/**
	 * Return admin-only debug data for queue-aware video status.
	 *
	 * @param Asset|string $filePath
	 * @param array $videoOptions
	 * @param array $encodingOptions
	 * @return array
	 */
	protected function getVideoStatusDebug(Asset|string $filePath, array $videoOptions = [], array $encodingOptions = []): array
	{
		try {
			$outputInfo = $this->getVideoOutputInfo($filePath, $videoOptions);
			$statusKey = $this->getVideoStatusKey($filePath, $videoOptions, $encodingOptions);
			$storedStatus = $this->readVideoStatus($statusKey);
			$storedStatusForDebug = $storedStatus;
			unset($storedStatusForDebug['debug']);

			$settings = Transcoder::$plugin->getSettings();
			$resolvedVideoOptions = $this->coalesceOptions('defaultVideoOptions', $videoOptions);
			$videoEncoders = $settings['videoEncoders'];
			if (isset($videoEncoders[$resolvedVideoOptions['videoEncoder']])) {
				$thisEncoder = $videoEncoders[$resolvedVideoOptions['videoEncoder']];
				$resolvedVideoOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
			}
			$resolvedVideoOptions['autoCropVideoBlackBars'] = (bool)$settings->autoCropVideoBlackBars;

			$destVideoPath = rtrim(dirname($outputInfo['encodedFile']), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			$candidateFiles = [];
			foreach ($this->getVideoFilenameCandidates($filePath, $outputInfo['source'] ?? null, $resolvedVideoOptions, $outputInfo['filename']) as $filename) {
				$candidateFiles[] = array_merge(
					['filename' => $filename],
					$this->getFileDebugInfo($destVideoPath . $filename)
				);
			}
			$publicUrlCandidates = [];
			foreach (array_slice($this->getVideoOutputInfoCandidates($outputInfo), 0, 4) as $candidate) {
				$publicUrlCandidates[] = [
					'filename' => $candidate['filename'],
					'url' => $candidate['publicUrl'],
					'exists' => $this->doesRemoteFileExist($candidate['publicUrl'], 1, 0),
				];
			}

			return [
				'hostname' => gethostname() ?: '',
				'schemaVersion' => Transcoder::$plugin->schemaVersion,
				'runtimeEncodingEnabled' => $this->isRuntimeEncodingEnabled(),
				'canStartEncoding' => $this->canStartEncodingFromCurrentRequest(),
				'currentServerName' => Craft::$app->getRequest()->getIsConsoleRequest() ? 'console' : Craft::$app->getRequest()->getServerName(),
				'allowedEncodingServerNames' => $this->getAllowedEncodingServerNames(),
				'videoEncodingEnabled' => (bool)$settings->enableVideoEncoding,
				'videoPostersEnabled' => (bool)$settings->enableVideoPosters,
				'videoQueueEnabled' => $this->isVideoQueueEnabled(),
				'statusKey' => $statusKey,
				'source' => $outputInfo['source'] ?? null,
				'originalExists' => $outputInfo['originalExists'],
				'filename' => $outputInfo['filename'],
				'encodedFile' => $this->getFileDebugInfo($outputInfo['encodedFile']),
				'publicUrl' => [
					'url' => $outputInfo['publicUrl'],
					'exists' => $this->doesRemoteFileExist($outputInfo['publicUrl'], 1, 1),
				],
				'publicUrlCandidates' => $publicUrlCandidates,
				'lockFile' => array_merge(
					$this->getFileDebugInfo($outputInfo['lockFile']),
					['processRunning' => is_file($outputInfo['lockFile']) && $this->isProcessRunningFromLockFile($outputInfo['lockFile'])]
				),
				'progressFile' => $this->getFileDebugInfo($outputInfo['progressFile']),
				'candidateFiles' => $candidateFiles,
				'videoPosters' => $this->getVideoPosterStatusDebug($filePath),
				'watermark' => $this->getVideoWatermarkStatusDebug($encodingOptions),
				'storedStatusAgeSeconds' => isset($storedStatus['updatedAt']) ? max(0, time() - (int)$storedStatus['updatedAt']) : null,
				'storedStatus' => $storedStatusForDebug,
				'sysTempDir' => sys_get_temp_dir(),
				'documentRoot' => $_SERVER['DOCUMENT_ROOT'] ?? null,
			];
		} catch (Throwable $e) {
			return [
				'error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Return admin-only debug data for queue-aware GIF status.
	 *
	 * @param Asset|string $filePath
	 * @param array $gifOptions
	 * @return array
	 */
	protected function getGifStatusDebug(Asset|string $filePath, array $gifOptions = []): array
	{
		try {
			$outputInfo = $this->getGifOutputInfo($filePath, $gifOptions);
			$statusKey = $this->getGifStatusKey($filePath, $gifOptions);
			$storedStatus = $this->readVideoStatus($statusKey);
			$storedStatusForDebug = $storedStatus;
			unset($storedStatusForDebug['debug']);

			$settings = Transcoder::$plugin->getSettings();
			$resolvedGifOptions = $this->coalesceOptions('defaultGifOptions', $gifOptions);
			$videoEncoders = $settings['videoEncoders'];
			if (isset($videoEncoders[$resolvedGifOptions['videoEncoder']])) {
				$thisEncoder = $videoEncoders[$resolvedGifOptions['videoEncoder']];
				$resolvedGifOptions['fileSuffix'] = $thisEncoder['fileSuffix'];
			}

			$destGifPath = rtrim(dirname($outputInfo['encodedFile']), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
			$candidateFiles = [];
			foreach ($this->getGifFilenameCandidates($filePath, $outputInfo['source'] ?? null, $resolvedGifOptions, $outputInfo['filename']) as $filename) {
				$candidateFiles[] = array_merge(
					['filename' => $filename],
					$this->getFileDebugInfo($destGifPath . $filename)
				);
			}

			return [
				'hostname' => gethostname() ?: '',
				'schemaVersion' => Transcoder::$plugin->schemaVersion,
				'runtimeEncodingEnabled' => $this->isRuntimeEncodingEnabled(),
				'canStartEncoding' => $this->canStartEncodingFromCurrentRequest(),
				'currentServerName' => Craft::$app->getRequest()->getIsConsoleRequest() ? 'console' : Craft::$app->getRequest()->getServerName(),
				'allowedEncodingServerNames' => $this->getAllowedEncodingServerNames(),
				'gifEncodingEnabled' => (bool)$settings->enableGifEncoding,
				'gifQueueEnabled' => $this->isGifQueueEnabled(),
				'statusKey' => $statusKey,
				'source' => $outputInfo['source'] ?? null,
				'originalExists' => $outputInfo['originalExists'],
				'filename' => $outputInfo['filename'],
				'encodedFile' => $this->getFileDebugInfo($outputInfo['encodedFile']),
				'publicUrl' => [
					'url' => $outputInfo['publicUrl'],
					'exists' => $this->doesRemoteFileExist($outputInfo['publicUrl'], 1, 1),
				],
				'lockFile' => array_merge(
					$this->getFileDebugInfo($outputInfo['lockFile']),
					['processRunning' => is_file($outputInfo['lockFile']) && $this->isProcessRunningFromLockFile($outputInfo['lockFile'])]
				),
				'progressFile' => $this->getFileDebugInfo($outputInfo['progressFile']),
				'candidateFiles' => $candidateFiles,
				'storedStatusAgeSeconds' => isset($storedStatus['updatedAt']) ? max(0, time() - (int)$storedStatus['updatedAt']) : null,
				'storedStatus' => $storedStatusForDebug,
				'sysTempDir' => sys_get_temp_dir(),
				'documentRoot' => $_SERVER['DOCUMENT_ROOT'] ?? null,
			];
		} catch (Throwable $e) {
			return [
				'error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Return debug data for configured video poster files.
	 *
	 * @param Asset|string $filePath
	 * @return array
	 */
	protected function getVideoPosterStatusDebug(Asset|string $filePath): array
	{
		$result = [];
		$settings = Transcoder::$plugin->getSettings();
		$subfolder = $this->getSubfolderFromPath($filePath);
		$normalized = $this->normalizeFilePath($filePath);
		$filePathResolved = $normalized['url'] ?? ($normalized['path'] ?? null);

		if (($filePathResolved === null || $filePathResolved === '') && !($filePath instanceof Asset)) {
			return [
				'error' => 'Unable to resolve poster source path or URL.',
			];
		}

		$outputLocation = $this->getMediaOutputLocation('thumbnail', $subfolder);
		$destThumbnailPath = $outputLocation['path'];
		$urlBase = $outputLocation['url'];

		foreach ($this->getVideoPosterFormats() as $formatHandle => $format) {
			$options = $this->coalesceOptions('defaultThumbnailOptions', $format);
			$options['posterFormat'] = $formatHandle;
			$options['preventBlackBars'] = (bool)$settings->preventVideoPosterBlackBars;
			$primaryFilename = $this->getFilename(
				$filePath instanceof Asset ? $filePath : $filePathResolved,
				$options,
				$this->getThumbnailFilenameExcludeParams()
			);

			$result[$formatHandle] = [
				'options' => $options,
				'primaryFilename' => $primaryFilename,
				'destinationPath' => $destThumbnailPath,
				'urlBase' => $urlBase,
				'candidates' => $this->getThumbnailCandidateDebug($filePath, $filePathResolved, $options, $destThumbnailPath, $primaryFilename),
			];
		}

		return $result;
	}

	/**
	 * Return candidate poster/thumbnail filenames with filesystem checks.
	 *
	 * @param Asset|string $filePath
	 * @param string|null $filePathResolved
	 * @param array $thumbnailOptions
	 * @param string $destThumbnailPath
	 * @param string|null $primaryFilename
	 * @return array
	 */
	protected function getThumbnailCandidateDebug(
		Asset|string $filePath,
		?string $filePathResolved,
		array $thumbnailOptions,
		string $destThumbnailPath,
		?string $primaryFilename = null
	): array {
		$primaryFilename ??= $filePathResolved !== null
			? $this->getFilename($filePathResolved, $thumbnailOptions, $this->getThumbnailFilenameExcludeParams())
			: '';

		$candidates = [];
		foreach ($this->getThumbnailFilenameCandidates($filePath, $filePathResolved, $thumbnailOptions, $primaryFilename) as $filename) {
			$candidates[] = array_merge(
				['filename' => $filename],
				$this->getFileDebugInfo($destThumbnailPath . $filename)
			);
		}

		return $candidates;
	}

	/**
	 * Return filesystem checks for a path.
	 *
	 * @param string|null $path
	 * @return array
	 */
	protected function getFileDebugInfo(?string $path): array
	{
		$exists = $path !== null && is_file($path);
		$directory = $path !== null ? dirname($path) : null;

		return [
			'path' => $path,
			'exists' => $exists,
			'size' => $exists ? @filesize($path) : null,
			'isReadable' => $exists && is_readable($path),
			'directoryExists' => $directory !== null && is_dir($directory),
			'directoryWritable' => $directory !== null && is_dir($directory) && is_writable($directory),
		];
	}

	/**
	 * Return whether poster generation is currently queued or running.
	 *
	 * @param array $status
	 * @return bool
	 */
	protected function isVideoPosterStatusActive(array $status): bool
	{
		return in_array($status['posterStatus'] ?? null, ['queued', 'generating'], true);
	}

	/**
	 * Return whether a queued status is only waiting for a previously missing source.
	 *
	 * @param array $status
	 * @return bool
	 */
	protected function isOriginalVideoSourceRetryStatus(array $status): bool
	{
		$message = strtolower(implode(' ', array_filter(array_map(
			static fn(mixed $value): string => is_scalar($value) ? (string)$value : '',
			[
				$status['info'] ?? '',
				$status['error'] ?? '',
				$status['retryLastError'] ?? '',
				$status['posterMessage'] ?? '',
				$status['posterError'] ?? '',
				$status['posterLastError'] ?? '',
			]
		))));

		return str_contains($message, 'original video source is not reachable yet')
			|| str_contains($message, 'original video not found at');
	}

	/**
	 * Return poster status fields that should survive video status writes.
	 *
	 * @param array $status
	 * @return array
	 */
	protected function getVideoPosterStatusFields(array $status): array
	{
		return array_intersect_key($status, array_flip([
			'posterStatus',
			'posterProgress',
			'posterMessage',
			'posterJobId',
			'posterError',
			'posterUrls',
		]));
	}

	/**
	 * Collect video assets from an element's field layout.
	 *
	 * @param ElementInterface $element
	 * @param array $assets
	 * @param array $visitedElements
	 */
	protected function collectVideoAssetsFromElement(ElementInterface $element, array &$assets, array &$visitedElements): void
	{
		$elementId = $element->id ?? null;
		$elementKey = get_class($element) . ':' . ($elementId ?: spl_object_id($element));
		if (isset($visitedElements[$elementKey])) {
			return;
		}
		$visitedElements[$elementKey] = true;

		$fieldLayout = $element->getFieldLayout();
		if ($fieldLayout === null) {
			return;
		}

		foreach ($fieldLayout->getCustomFields() as $field) {
			try {
				$this->collectVideoAssets($element->getFieldValue($field->handle), $assets, $visitedElements);
			} catch (Throwable $e) {
				Craft::warning('Unable to inspect Transcoder field handle "' . $field->handle . '": ' . $e->getMessage(), __METHOD__);
			}
		}
	}

	/**
	 * Collect video assets recursively from field values.
	 *
	 * @param mixed $value
	 * @param array $assets
	 * @param array $visitedElements
	 */
	protected function collectVideoAssets(mixed $value, array &$assets, array &$visitedElements): void
	{
		if ($value instanceof Asset) {
			if ($this->isVideoAsset($value)) {
				$assets[$value->id] = $value;
			}
			return;
		}

		if ($value instanceof ElementQueryInterface) {
			foreach ($value->all() as $element) {
				$this->collectVideoAssets($element, $assets, $visitedElements);
			}
			return;
		}

		if ($value instanceof ElementInterface) {
			$this->collectVideoAssetsFromElement($value, $assets, $visitedElements);
			return;
		}

		if (is_iterable($value)) {
			foreach ($value as $item) {
				$this->collectVideoAssets($item, $assets, $visitedElements);
			}
		}
	}

	/**
	 * Collect GIF assets from an element's field layout.
	 *
	 * @param ElementInterface $element
	 * @param array $assets
	 */
	protected function collectGifAssetsFromElement(ElementInterface $element, array &$assets): void
	{
		$fieldLayout = $element->getFieldLayout();
		if ($fieldLayout === null) {
			return;
		}

		foreach ($fieldLayout->getCustomFields() as $field) {
			try {
				$this->collectGifAssets($element->getFieldValue($field->handle), $assets);
			} catch (Throwable $e) {
				Craft::warning('Unable to inspect Transcoder GIF field handle "' . $field->handle . '": ' . $e->getMessage(), __METHOD__);
			}
		}
	}

	/**
	 * Collect GIF assets recursively from field values.
	 *
	 * @param mixed $value
	 * @param array $assets
	 */
	protected function collectGifAssets(mixed $value, array &$assets): void
	{
		if ($value instanceof Asset) {
			if ($this->isGifAsset($value)) {
				$assets[$value->id] = $value;
			}
			return;
		}

		if ($value instanceof ElementQueryInterface) {
			foreach ($value->all() as $element) {
				$this->collectGifAssets($element, $assets);
			}
			return;
		}

		if ($value instanceof ElementInterface) {
			$this->collectGifAssetsFromElement($value, $assets);
			return;
		}

		if (is_iterable($value)) {
			foreach ($value as $item) {
				$this->collectGifAssets($item, $assets);
			}
		}
	}

	/**
	 * Returns whether the asset is safe to queue as a video.
	 *
	 * @param Asset $asset
	 * @return bool
	 */
	public function isVideoAsset(Asset $asset): bool
	{
		if (!$asset->id) {
			return false;
		}

		$mimeType = strtolower((string)$asset->mimeType);
		if ($mimeType !== '') {
			return str_starts_with($mimeType, 'video/');
		}

		return AssetsHelper::getFileKindByExtension($asset->filename) === Asset::KIND_VIDEO;
	}

	/**
	 * Returns whether the asset is safe to queue as a GIF.
	 *
	 * @param Asset $asset
	 * @return bool
	 */
	protected function isGifAsset(Asset $asset): bool
	{
		if (!$asset->id) {
			return false;
		}

		$mimeType = strtolower((string)$asset->mimeType);
		if ($mimeType !== '') {
			return $mimeType === 'image/gif';
		}

		return strtolower(pathinfo($asset->filename, PATHINFO_EXTENSION)) === 'gif';
	}

	/**
	 * Parse the current ffmpeg progress file.
	 *
	 * @param string $filename
	 * @return array
	 */
	protected function getProgressData(string $filename): array
	{
		$result = [
			'filename' => $filename,
			'progress' => 0,
		];
		$progressFile = $this->getWorkDirectory() . DIRECTORY_SEPARATOR . $filename . '.progress';
		if (!file_exists($progressFile)) {
			return $result;
		}

		$content = @file_get_contents($progressFile);
		if (!$content) {
			return $result;
		}

		preg_match('/Duration: (.*?), start:/', $content, $matches);
		if (count($matches) === 0) {
			$result['duration'] = 'unknown';
			$result['progress'] = 'unknown';
			return $result;
		}

		$duration = $this->durationToSeconds($matches[1]);
		preg_match_all('/time=(.*?) bitrate/', $content, $matches);
		$timeMatches = $matches[1];
		$time = $this->durationToSeconds((string)(end($timeMatches) ?: ''));

		$result['duration'] = $duration;
		$result['time'] = $time;
		$result['progress'] = $duration > 0 ? min(99, round(($time / $duration) * 100)) : 0;

		return $result;
	}

	/**
	 * Convert a ffmpeg duration string to seconds.
	 *
	 * @param string $duration
	 * @return float
	 */
	protected function durationToSeconds(string $duration): float
	{
		$parts = array_reverse(explode(':', $duration));
		$seconds = (float)$parts[0];
		if (!empty($parts[1])) {
			$seconds += (int)$parts[1] * 60;
		}
		if (!empty($parts[2])) {
			$seconds += (int)$parts[2] * 60 * 60;
		}

		return $seconds;
	}

	/**
	 * Read status metadata from runtime storage.
	 *
	 * @param string $key
	 * @return array
	 */
	protected function readVideoStatus(string $key): array
	{
		$path = $this->getVideoStatusPath($key);
		if (!is_file($path)) {
			return [];
		}

		$status = JsonHelper::decodeIfJson((string)@file_get_contents($path), true);

		return is_array($status) ? $status : [];
	}

	/**
	 * Write status metadata to runtime storage.
	 *
	 * @param string $key
	 * @param array $status
	 */
	protected function writeVideoStatusByKey(string $key, array $status): void
	{
		$status['key'] = $key;
		$status['updatedAt'] = time();
		$path = $this->getVideoStatusPath($key);
		$tempPath = $path . '.tmp-' . bin2hex(random_bytes(8));

		try {
			FileHelper::createDirectory($this->getVideoStatusDirectory());
			if (file_put_contents($tempPath, JsonHelper::encode($status)) === false || !@rename($tempPath, $path)) {
				throw new RuntimeException('Unable to atomically write Transcoder status file.');
			}
			$this->updateActiveVideoStatusIndex($key, $status);
			if (random_int(1, self::STATUS_PRUNE_CHANCE) === 1) {
				$this->pruneVideoStatusFiles();
			}
		} catch (Throwable $e) {
			Craft::error($e->getMessage(), __METHOD__);
		} finally {
			if (is_file($tempPath)) {
				@unlink($tempPath);
			}
		}
	}

	/**
	 * Whether a status still represents queued or running video/poster work.
	 *
	 * @param array $status
	 * @return bool
	 */
	protected function isActiveVideoStatus(array $status): bool
	{
		return in_array($status['status'] ?? null, ['queued', 'encoding'], true)
			|| in_array($status['posterStatus'] ?? null, ['queued', 'generating'], true);
	}

	/**
	 * Return the directory holding one marker per active status key.
	 *
	 * @return string
	 */
	protected function getActiveVideoStatusIndexDirectory(): string
	{
		return $this->getVideoStatusDirectory() . DIRECTORY_SEPARATOR . 'active';
	}

	/**
	 * Keep the active-status index in step with a status write.
	 *
	 * @param string $key
	 * @param array $status
	 * @return void
	 */
	protected function updateActiveVideoStatusIndex(string $key, array $status): void
	{
		$key = preg_replace('/[^a-zA-Z0-9\\-]/', '', $key);
		$directory = $this->getActiveVideoStatusIndexDirectory();
		if (!is_dir($directory)) {
			// Built from a full scan on first read.
			return;
		}

		$marker = $directory . DIRECTORY_SEPARATOR . $key;
		if ($this->isActiveVideoStatus($status)) {
			@touch($marker);
		} elseif (is_file($marker)) {
			@unlink($marker);
		}
	}

	/**
	 * Return decoded statuses that may still be active, without scanning every
	 * status file ever written.
	 *
	 * @return array[]
	 */
	protected function getActiveVideoStatuses(): array
	{
		$directory = $this->getActiveVideoStatusIndexDirectory();
		if (!is_dir($directory)) {
			$this->rebuildActiveVideoStatusIndex();
		}

		$statuses = [];
		foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $marker) {
			$status = $this->readVideoStatus(basename($marker));
			if (empty($status) || !$this->isActiveVideoStatus($status)) {
				@unlink($marker);
				continue;
			}
			$statuses[] = $status;
		}

		return $statuses;
	}

	/**
	 * Build the active-status index from all status files (runs once after upgrade).
	 *
	 * @return void
	 */
	protected function rebuildActiveVideoStatusIndex(): void
	{
		$directory = $this->getActiveVideoStatusIndexDirectory();
		try {
			FileHelper::createDirectory($directory);
		} catch (Throwable $e) {
			Craft::warning('Transcoder could not create its active status index: ' . $e->getMessage(), __METHOD__);
			return;
		}

		foreach (glob($this->getVideoStatusDirectory() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $statusFile) {
			$status = JsonHelper::decodeIfJson((string)@file_get_contents($statusFile), true);
			if (is_array($status) && $this->isActiveVideoStatus($status)) {
				@touch($directory . DIRECTORY_SEPARATOR . basename($statusFile, '.json'));
			}
		}
	}

	/**
	 * Remove old inactive status files and unused queue lock files so the status
	 * directory does not grow without bound. Completed (`ok`) statuses are kept.
	 *
	 * @return void
	 */
	protected function pruneVideoStatusFiles(): void
	{
		$cutoff = time() - self::STATUS_RETENTION_SECONDS;
		$directory = $this->getVideoStatusDirectory();

		foreach (glob($directory . DIRECTORY_SEPARATOR . '*.json') ?: [] as $statusFile) {
			$modified = @filemtime($statusFile);
			if ($modified === false || $modified >= $cutoff) {
				continue;
			}
			$status = JsonHelper::decodeIfJson((string)@file_get_contents($statusFile), true);
			if (!is_array($status) || (($status['status'] ?? null) !== 'ok' && !$this->isActiveVideoStatus($status))) {
				@unlink($statusFile);
			}
		}

		foreach (glob($directory . DIRECTORY_SEPARATOR . '*.queue.lock') ?: [] as $lockFile) {
			$modified = @filemtime($lockFile);
			if ($modified === false || $modified >= $cutoff) {
				continue;
			}
			$handle = @fopen($lockFile, 'c');
			if ($handle === false) {
				continue;
			}
			if (flock($handle, LOCK_EX | LOCK_NB)) {
				@unlink($lockFile);
				flock($handle, LOCK_UN);
			}
			fclose($handle);
		}
	}

	/**
	 * Acquire a short-lived filesystem lock around queue decisions for a status key.
	 *
	 * @param string $key
	 * @return mixed
	 */
	protected function acquireVideoQueueLock(string $key): mixed
	{
		try {
			FileHelper::createDirectory($this->getVideoStatusDirectory());
		} catch (Throwable $e) {
			Craft::warning('Unable to create Transcoder status directory for queue lock: ' . $e->getMessage(), __METHOD__);
		}

		$lockPath = $this->getVideoStatusPath($key) . '.queue.lock';
		$handle = @fopen($lockPath, 'c');
		if ($handle === false) {
			Craft::warning('Unable to open Transcoder queue lock: ' . $lockPath, __METHOD__);
			return null;
		}

		if (!flock($handle, LOCK_EX)) {
			fclose($handle);
			Craft::warning('Unable to acquire Transcoder queue lock: ' . $lockPath, __METHOD__);
			return null;
		}

		return $handle;
	}

	/**
	 * Release a queue decision lock.
	 *
	 * @param mixed $handle
	 * @return void
	 */
	protected function releaseVideoQueueLock(mixed $handle): void
	{
		if (!is_resource($handle)) {
			return;
		}

		flock($handle, LOCK_UN);
		fclose($handle);
	}

	/**
	 * Return the directory that stores queue-aware status files.
	 *
	 * @return string
	 */
	protected function getVideoStatusDirectory(): string
	{
		return Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'transcoder-status';
	}

	/**
	 * Return the path to a status file.
	 *
	 * @param string $key
	 * @return string
	 */
	protected function getVideoStatusPath(string $key): string
	{
		$key = preg_replace('/[^a-zA-Z0-9\\-]/', '', $key);

		return $this->getVideoStatusDirectory() . DIRECTORY_SEPARATOR . $key . '.json';
	}

	/**
	 * Return whether a process stored in a lock file is still running.
	 *
	 * @phpstan-impure
	 * @param string $lockFile
	 * @return bool
	 */
	protected function isProcessRunningFromLockFile(string $lockFile): bool
	{
		$pid = trim((string)@file_get_contents($lockFile));
		if ($pid === '' || !ctype_digit($pid)) {
			return false;
		}

		return $this->isPidRunning((int)$pid);
	}

	/**
	 * Return whether a process exists. A process owned by another user (for
	 * example php-fpm vs. the queue worker) still counts as running.
	 *
	 * @phpstan-impure
	 * @param int $pid
	 * @return bool
	 */
	protected function isPidRunning(int $pid): bool
	{
		if ($pid <= 1) {
			return false;
		}

		if (function_exists('posix_kill')) {
			if (posix_kill($pid, 0)) {
				return true;
			}

			// EPERM: the process exists but belongs to another user.
			return function_exists('posix_get_last_error') && posix_get_last_error() === 1;
		}

		exec('kill -0 ' . $pid . ' 2>&1', $processState);
		if (count($processState) === 0) {
			return true;
		}

		return stripos(implode(' ', $processState), 'not permitted') !== false;
	}

	/**
	 * Stop the ffmpeg worker recorded in a lock file and remove its temp files.
	 *
	 * The worker wrapper traps TERM, stops ffmpeg and removes its staged output.
	 *
	 * @param string|null $lockFile
	 * @param string|null $progressFile
	 * @return void
	 */
	public function terminateEncodeProcess(?string $lockFile, ?string $progressFile = null): void
	{
		if ($lockFile && is_file($lockFile)) {
			$pid = trim((string)@file_get_contents($lockFile));
			if ($pid !== '' && ctype_digit($pid) && $this->isPidRunning((int)$pid) && $this->isTranscoderProcess((int)$pid)) {
				if (function_exists('posix_kill')) {
					@posix_kill((int)$pid, 15);
				} else {
					exec('kill -TERM ' . (int)$pid . ' 2>&1');
				}
			}
		}

		$this->removeEncodeTempFiles($lockFile, $progressFile);
	}

	/**
	 * Return the private working directory for ffmpeg lock and progress files.
	 *
	 * Kept under Craft's runtime path instead of the shared system temp
	 * directory so other local users cannot pre-create or replace the files.
	 *
	 * @return string
	 */
	public function getWorkDirectory(): string
	{
		$directory = Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'transcoder-work';
		if (!is_dir($directory)) {
			try {
				FileHelper::createDirectory($directory);
			} catch (\Throwable $e) {
				Craft::error('Transcoder: unable to create work directory ' . $directory . ': ' . $e->getMessage(), __METHOD__);
			}
		}

		return $directory;
	}

	/**
	 * Return whether a lock/progress pair no longer belongs to an active encode.
	 *
	 * @param string|null $lockFile
	 * @param string|null $progressFile
	 * @return bool
	 */
	protected function isEncodeLockStale(?string $lockFile, ?string $progressFile = null): bool
	{
		if (!$lockFile || !is_file($lockFile)) {
			return false;
		}

		if (!$this->isProcessRunningFromLockFile($lockFile)) {
			return true;
		}

		$timestampFile = $progressFile && is_file($progressFile) ? $progressFile : $lockFile;
		$lastUpdated = filemtime($timestampFile);

		return $lastUpdated !== false && (time() - $lastUpdated) > self::ENCODE_STALL_SECONDS;
	}

	/**
	 * Return an error payload when ffmpeg produced an unusable video file.
	 *
	 * @param array $outputInfo
	 * @param array $storedStatus
	 * @return array|null
	 */
	protected function getVideoEncodeFailure(array $outputInfo, array $storedStatus = []): ?array
	{
		$encodedFile = $outputInfo['encodedFile'] ?? null;
		if (!$encodedFile || !is_file($encodedFile)) {
			return null;
		}

		$fileSize = filesize($encodedFile);
		$logExcerpt = $this->getFfmpegLogExcerpt($outputInfo['progressFile'] ?? null);
		$hasFailureLog = (bool)preg_match(
			'/conversion failed|error while|invalid data|unknown encoder|encoder .* not found|could not|failed/i',
			$logExcerpt
		);

		// Output is staged and only published after ffmpeg exits successfully, so
		// the log is used for context only: benign warnings must not discard a
		// completed encode.
		if ($fileSize >= self::MIN_VALID_VIDEO_FILE_SIZE) {
			return null;
		}

		$message = Craft::t(
			'transcoder',
			'Video encoding failed: ffmpeg produced an invalid output file ({size} bytes).',
			['size' => $fileSize]
		);

		if ($hasFailureLog) {
			$message .= ' ' . Craft::t('transcoder', 'The ffmpeg log contains errors.');
		}

		return array_filter([
			'error' => $message,
			'fileSize' => $fileSize,
			'ffmpegCommand' => $storedStatus['ffmpegCommand'] ?? null,
			'ffmpegLog' => $logExcerpt ?: null,
		], static fn($value) => $value !== null && $value !== '');
	}

	/**
	 * Return an error payload when ffmpeg died or stalled before a usable video was produced.
	 *
	 * @param array $outputInfo
	 * @param array $storedStatus
	 * @return array
	 */
	protected function getVideoProcessCrashedFailure(array $outputInfo, array $storedStatus = []): array
	{
		$encodedFile = $outputInfo['encodedFile'] ?? null;
		$fileSize = $encodedFile && is_file($encodedFile) ? filesize($encodedFile) : 0;
		$logExcerpt = $this->getFfmpegLogExcerpt($outputInfo['progressFile'] ?? null);
		$message = Craft::t('transcoder', 'Encoding failed due to a server error (process crashed, ffmpeg error)');

		if ($fileSize > 0) {
			$message .= ' ' . Craft::t(
				'transcoder',
				'ffmpeg produced a suspicious output file ({size} bytes).',
				['size' => $fileSize]
			);
		} else {
			$message .= ' ' . Craft::t('transcoder', 'No encoded output file was produced.');
		}

		if ($logExcerpt !== '') {
			$message .= ' ' . Craft::t('transcoder', 'The ffmpeg log excerpt is included below.');
		} else {
			$message .= ' ' . Craft::t('transcoder', 'No ffmpeg log output was available.');
		}

		return array_filter([
			'error' => $message,
			'source' => $outputInfo['source'] ?? null,
			'fileSize' => $fileSize,
			'ffmpegCommand' => $storedStatus['ffmpegCommand'] ?? null,
			'ffmpegLog' => $logExcerpt ?: null,
		], static fn($value) => $value !== null && $value !== '');
	}

	/**
	 * Return an error payload when ffmpeg failed to produce a usable GIF mp4 file.
	 *
	 * @param array $outputInfo
	 * @param array $storedStatus
	 * @return array|null
	 */
	protected function getGifEncodeFailure(array $outputInfo, array $storedStatus = []): ?array
	{
		$encodedFile = $outputInfo['encodedFile'] ?? null;
		$fileSize = $encodedFile && is_file($encodedFile) ? filesize($encodedFile) : 0;
		$logExcerpt = $this->getFfmpegLogExcerpt($outputInfo['progressFile'] ?? null);
		$hasFailureLog = (bool)preg_match(
			'/conversion failed|error while|invalid data|unknown encoder|encoder .* not found|could not|failed|no such file|permission denied/i',
			$logExcerpt
		);

		if ($fileSize > 0) {
			return null;
		}

		$message = Craft::t('transcoder', 'GIF encoding failed due to a server error (process crashed, ffmpeg error)');
		if ($hasFailureLog) {
			$message .= ' ' . Craft::t('transcoder', 'The ffmpeg log contains errors.');
		}

		return array_filter([
			'error' => $message,
			'fileSize' => $fileSize,
			'ffmpegCommand' => $storedStatus['ffmpegCommand'] ?? null,
			'ffmpegLog' => $logExcerpt ?: null,
		], static fn($value) => $value !== null && $value !== '');
	}

	/**
	 * Return a compact ffmpeg log excerpt for admin/debug output.
	 *
	 * @param string|null $progressFile
	 * @return string
	 */
	protected function getFfmpegLogExcerpt(?string $progressFile): string
	{
		if (!$progressFile || !is_file($progressFile)) {
			return '';
		}

		$contents = trim((string)@file_get_contents($progressFile));
		if ($contents === '') {
			return '';
		}

		return substr($contents, -4000);
	}

	/**
	 * Remove temporary ffmpeg lock/progress files.
	 *
	 * @param string|null $lockFile
	 * @param string|null $progressFile
	 * @return void
	 */
	protected function removeEncodeTempFiles(?string $lockFile, ?string $progressFile = null): void
	{
		if ($lockFile) {
			@unlink($lockFile);
		}
		if ($progressFile) {
			@unlink($progressFile);
		}
	}

	/**
	 * Push a queue job, applying a delay when the active queue supports it.
	 *
	 * @param object $job
	 * @param int $delay
	 * @return mixed
	 */
	protected function pushQueueJob(object $job, int $delay = 0, ?int $ttr = null): mixed
	{
		$queue = Craft::$app->getQueue();
		if ($ttr !== null && $ttr > 0) {
			$queue->ttr($ttr);
		}
		if ($delay > 0) {
			$queue->delay($delay);
		}

		return $queue->push($job);
	}

	/**
	 * Return `-i` arguments for a source, restricting the protocols ffmpeg may
	 * open while reading it. A crafted playlist or concat file uploaded as a
	 * local asset can then not make ffmpeg fetch URLs or other local files.
	 *
	 * @param string $source
	 * @return string
	 */
	protected function getFfmpegInputArgs(string $source): string
	{
		return ' -protocol_whitelist ' . $this->getFfmpegInputProtocols($source) . ' -i ' . escapeshellarg($source);
	}

	/**
	 * @param string $source
	 * @return string
	 */
	protected function getFfmpegInputProtocols(string $source): string
	{
		return $this->isUrl($source) ? 'http,https,tcp,tls,crypto' : 'file';
	}

	/**
	 * Whether a PID still belongs to an ffmpeg worker started by Transcoder, so
	 * a recycled PID of an unrelated process is never signalled.
	 *
	 * @param int $pid
	 * @return bool
	 */
	protected function isTranscoderProcess(int $pid): bool
	{
		$output = [];
		@exec('ps -o args= -p ' . $pid . ' 2>/dev/null', $output, $exitCode);
		if ($exitCode !== 0 && empty($output)) {
			// `ps` is unavailable or the process is gone; the caller already checked liveness.
			return $exitCode === 127;
		}

		return str_contains(implode(' ', $output), 'ffmpeg');
	}

	/**
	 * Wrap an ffmpeg command so it writes to a staged file that is only moved
	 * to its final name after a successful encode, runs in the background and
	 * echoes the worker PID. Terminating the worker also stops ffmpeg and
	 * removes the staged file.
	 *
	 * @param string $ffmpegCommand
	 * @param string $stagedFile
	 * @param string $finalFile
	 * @param string $progressFile
	 * @return string
	 */
	protected function buildStagedFfmpegWorkerCommand(string $ffmpegCommand, string $stagedFile, string $finalFile, string $progressFile): string
	{
		$workerCommand = 'staged_file=' . escapeshellarg($stagedFile)
			. '; ffmpeg_pid=; '
			. 'trap \'trap - HUP INT TERM; if [ -n "$ffmpeg_pid" ]; then kill -TERM "$ffmpeg_pid" 2>/dev/null; wait "$ffmpeg_pid" 2>/dev/null; fi; rm -f "$staged_file"; exit 143\' HUP INT TERM; '
			. $ffmpegCommand
			. ' & ffmpeg_pid=$!; wait "$ffmpeg_pid"; result=$?; trap - HUP INT TERM; '
			. 'if [ "$result" -eq 0 ]; then mv -f "$staged_file" ' . escapeshellarg($finalFile)
			. '; result=$?; fi; if [ "$result" -ne 0 ]; then rm -f "$staged_file"; fi; exit "$result"';

		return '( ' . $workerCommand . ' ) 1> ' . escapeshellarg($progressFile) . ' 2>&1 & echo $!';
	}

	/**
	 * Execute a shell command
	 *
	 * @param string $command
	 *
	 * @return string
	 */
	protected function executeShellCommand(string $command): string
	{
		// Create the shell command
		$shellCommand = new ShellCommand();
		$shellCommand->setCommand($command);

		// If we don't have proc_open, maybe we've got exec
		if (!function_exists('proc_open') && function_exists('exec')) {
			$shellCommand->useExec = true;
		}

		// Return the result of the command's output or error
		if ($shellCommand->execute()) {
			$result = $shellCommand->getOutput();
		} else {
			$result = $shellCommand->getError();
		}

		return $result;
	}
}
