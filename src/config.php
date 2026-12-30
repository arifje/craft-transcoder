<?php

/**
 * Transcoder plugin for Craft CMS
 *
 * Transcode videos to various formats, and provide thumbnails of the video
 *
 * @link      https://nystudio107.com
 * @copyright Copyright (c) 2017 nystudio107
 */

/**
 * Transcoder config.php
 *
 * This file exists only as a template for the Transcoder settings.
 * It does nothing on its own.
 *
 * Don't edit this file, instead copy it to 'craft/config' as 'transcoder.php'
 * and make your changes there to override default settings.
 *
 * Once copied to 'craft/config', this file will be multi-environment aware as
 * well, so you can have different settings groups for each environment, just as
 * you do for 'general.php'
 *
 * The values below mirror the defaults in models/Settings.php.
 *
 * Shell- and filesystem-bound settings (ffmpegPath, ffprobePath,
 * ffprobeOptions, transcoderPaths, transcoderUrls, videoEncoders,
 * audioEncoders, and the default*Options / autoEncode*Options arrays) can
 * only be changed here; the Control Panel settings form never saves them.
 */

use craft\helpers\App;

return [

    // The path to the ffmpeg binary
    'ffmpegPath' => '/usr/bin/ffmpeg',

    // The path to the ffprobe binary
    'ffprobePath' => '/usr/bin/ffprobe',

    // The options to use for ffprobe
    'ffprobeOptions' => '-v quiet -print_format json -show_format -show_streams',

    // The path where the transcoded videos are stored; must have a trailing /
    // Yii2 aliases are supported here
    'transcoderPaths' => [
        'default' => '@webroot/transcoder/',
        'video' => '@webroot/transcoder/',
        'audio' => '@webroot/transcoder/',
        'thumbnail' => '@webroot/transcoder/',
        'gif' => '@webroot/transcoder/',
    ],

    // The URL where the transcoded videos are stored; must have a trailing /
    // Yii2 aliases are supported here
    'transcoderUrls' => [
        'default' => '@web/transcoder/',
        'video' => '@web/transcoder/',
        'audio' => '@web/transcoder/',
        'thumbnail' => '@web/transcoder/',
        'gif' => '@web/transcoder/',
    ],

    // Determines whether the download file endpoint should be enabled for anonymous frontend access
    'enableDownloadFileEndpoint' => false,

    // Determines whether video encoding should be enabled
    'enableVideoEncoding' => true,

    // Detect and crop black bars from uploaded videos before encoding
    'autoCropVideoBlackBars' => false,

    // Add a watermark image to encoded videos
    'enableVideoWatermark' => false,

    // Legacy Craft Asset ID fallback for the video watermark image
    'videoWatermarkAsset' => null,

    // Optional environment/config overrides for the watermark source.
    // These are checked before the legacy Craft Asset ID and are safer across environments.
    // For a quick test, a free MIT-licensed Bootstrap Icons SVG placeholder works as the URL:
    // https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/icons/play-circle.svg
    'videoWatermarkPath' => App::env('TRANSCODER_WATERMARK_PATH') ?: '',
    'videoWatermarkUrl' => App::env('TRANSCODER_WATERMARK_URL') ?: '',

    // Pixels at 720px video width. Both empty: original size capped at 7.5% width.
    'videoWatermarkWidth' => '',
    'videoWatermarkHeight' => '',

    // Watermark position: top-left, top-center, top-right, center-left, center, center-right, bottom-left, bottom-center, bottom-right
    'videoWatermarkPosition' => 'bottom-right',

    // Watermark padding in pixels
    'videoWatermarkPaddingTop' => 24,
    'videoWatermarkPaddingRight' => 24,
    'videoWatermarkPaddingBottom' => 24,
    'videoWatermarkPaddingLeft' => 24,

    // Watermark opacity percentage
    'videoWatermarkOpacity' => 100,

    // Watermark animation: none, fade-in, fade-out, fade-in-out, rotate, pulse
    'videoWatermarkAnimation' => 'none',

    // Move the watermark between positions while the video plays
    'videoWatermarkReposition' => false,
    'videoWatermarkRepositionInterval' => 10,
    'videoWatermarkRepositionPositions' => [
        'top-left',
        'top-right',
        'bottom-right',
        'bottom-left',
    ],

    // Determines whether video poster generation should be enabled
    'enableVideoPosters' => true,

    // Adds a blurred cover background behind fitted video posters to avoid black bars
    'preventVideoPosterBlackBars' => false,

    // Determines whether GIF to mp4 encoding should be enabled
    'enableGifEncoding' => true,

    // Server names that are allowed to start new encode work from web requests.
    // Leave empty to allow all servers. Console queue workers are always allowed.
    'encodingServerNames' => [],

    // Use a md5 hash for the filenames instead of parameterized naming
    'useHashedNames' => false,

    // How encoded video filenames are generated: source or options
    'videoFilenameStrategy' => 'source',

    // if a upload location has a subfolder defined, add this to the transcoder paths too
    'createSubfolders' => true,

    // When a URL (video.url) instead of an Asset is passed to getVideoUrl() there is
    // no folderPath, so use this 1-based URL path segment (often an entry or element
    // ID) as the output subfolder. Set to false to disable
    'subfolderUrlSegment' => false,

    // Add the Clear Caches utility to the CP?
    'clearCaches' => false,

    // Enqueue one asynchronous inspection job when a new video asset is uploaded.
    // Entry saves, existing asset metadata saves, and Craft bulk resaves/upgrades
    // are never inspected automatically.
    'queueVideosOnSave' => false,

    // Retry asynchronous upload inspection this many times if the Asset or its source is not ready yet
    'mediaInspectionMaxRetries' => 5,

    // Seconds to wait between asynchronous upload inspection attempts
    'mediaInspectionRetryDelaySeconds' => 10,

    // Seconds Craft should reserve for video-related queue jobs before timing them out
    'videoQueueTtrSeconds' => 1800,

    // Seconds to delay video encode jobs created by the asynchronous upload inspection job
    'videoQueueDelaySeconds' => 10,

    // Maximum active video encoding/poster FFmpeg jobs on each encoding server
    'videoMaxConcurrentJobs' => 1,

    // Seconds before a job deferred by an occupied FFmpeg pool tries again
    'encodingConcurrencyRetryDelaySeconds' => 15,

    // Stop capacity deferrals after this many elapsed seconds; fail for manual recovery
    'encodingConcurrencyMaxWaitSeconds' => 3600,

    // Retry failed video encode jobs this many times before marking the queue job as failed
    'videoEncodeMaxRetries' => 2,

    // Seconds to wait before retrying a failed video encode job
    'videoEncodeRetryDelaySeconds' => 120,

    // Field handles used only when public element-scanning methods are called explicitly
    'autoEncodeVideoFieldHandles' => [],

    // Default video options used when an asset upload queues encoding
    'autoEncodeVideoOptions' => [],

    // Extra options recorded with queued encodes, for example ['watermark' => true]
    'autoEncodeEncodingOptions' => [],

    // Enqueue one asynchronous inspection job when a new GIF asset is uploaded.
    // Entry saves, existing asset metadata saves, and Craft bulk resaves/upgrades
    // are never inspected automatically.
    'queueGifsOnSave' => false,

    // Field handles used only when public element-scanning methods are called explicitly
    'autoEncodeGifFieldHandles' => [],

    // Default GIF options used when an asset upload queues encoding
    'autoEncodeGifOptions' => [],

    // Seconds to delay each queued GIF job after the previous one
    'gifQueueDelaySeconds' => 15,

    // Maximum active GIF FFmpeg jobs on each encoding server
    'gifMaxConcurrentJobs' => 4,

    // Retry failed video poster jobs this many times before marking the queue job as failed
    'videoPosterMaxRetries' => 2,

    // Seconds to wait before retrying a failed video poster job
    'videoPosterRetryDelaySeconds' => 120,

    // Seconds to wait before starting newly queued video poster jobs
    'videoPosterQueueDelaySeconds' => 5,

    // Poster formats generated when videos are queued
    'videoPosterFormats' => [
        '16_9' => [
            'width' => 800,
            'height' => 450,
            'timeInSecs' => 3,
        ],
        'original_3s' => [
            'timeInSecs' => 3,
        ],
        'original_1s' => [
            'timeInSecs' => 1,
        ],
    ],

    // Preset video encoders
    'videoEncoders' => [
        'h264' => [
            'fileSuffix' => '.mp4',
            'fileFormat' => 'mp4',
            'videoCodec' => 'libx264',
            'videoCodecOptions' => '-vprofile high -preset slow -crf 22',
            'audioCodec' => 'libfdk_aac',
            'audioCodecOptions' => '-async 1000',
            'threads' => '0',
        ],
        'webm' => [
            'fileSuffix' => '.webm',
            'fileFormat' => 'webm',
            'videoCodec' => 'libvpx',
            'videoCodecOptions' => '-quality good -cpu-used 0',
            'audioCodec' => 'libvorbis',
            'audioCodecOptions' => '-async 1000',
            'threads' => '0',
        ],
        'gif' => [
            'fileSuffix' => '.mp4',
            'fileFormat' => 'mp4',
            'videoCodec' => 'libx264',
            'videoCodecOptions' => '-pix_fmt yuv420p -movflags +faststart -filter:v crop=\'floor(in_w/2)*2:floor(in_h/2)*2\' ',
            'threads' => '0',
        ],
    ],

    // Preset audio encoders
    'audioEncoders' => [
        'mp3' => [
            'fileSuffix' => '.mp3',
            'fileFormat' => 'mp3',
            'audioCodec' => 'libmp3lame',
            'audioCodecOptions' => '',
            'threads' => '0',
        ],
        'aac' => [
            'fileSuffix' => '.m4a',
            'fileFormat' => 'aac',
            'audioCodec' => 'libfdk_aac',
            'audioCodecOptions' => '',
            'threads' => '0',

        ],
        'ogg' => [
            'fileSuffix' => '.ogg',
            'fileFormat' => 'ogg',
            'audioCodec' => 'libvorbis',
            'audioCodecOptions' => '',
            'threads' => '0',
        ],
    ],

    // Default options for encoded videos
    'defaultVideoOptions' => [
        // Video settings
        'videoEncoder' => 'h264',
        'videoBitRate' => '800k',
        'videoFrameRate' => 15,
        // Audio settings
        'audioBitRate' => '',
        'audioSampleRate' => '',
        'audioChannels' => '',
        // Spatial settings
        'width' => '',
        'height' => '',
        'sharpen' => true,
        // Can be 'none', 'crop', or 'letterbox'
        'aspectRatio' => 'letterbox',
        'letterboxColor' => '',
    ],

    // Default options for video thumbnails
    'defaultThumbnailOptions' => [
        'fileSuffix' => '.jpg',
        'timeInSecs' => 10,
        'width' => '',
        'height' => '',
        'sharpen' => true,
        // Can be 'none', 'crop', or 'letterbox'
        'aspectRatio' => 'letterbox',
        'letterboxColor' => '',
    ],

    // Default options for encoded audio
    'defaultAudioOptions' => [
        'audioEncoder' => 'mp3',
        'audioBitRate' => '128k',
        'audioSampleRate' => '44100',
        'audioChannels' => '2',
        // Per-call options 'timeInSecs' and 'seekInSecs' are also supported
        'synchronous' => false,
        'stripMetadata' => false,
    ],

    // Default options for Gif encoding
    'defaultGifOptions' => [
        'videoEncoder' => 'gif',
        'fileSuffix' => '',
        'fileFormat' => '',
        'videoCodec' => '',
        'videoCodecOptions' => '',
    ],
];
