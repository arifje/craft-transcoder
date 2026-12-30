<?php

declare(strict_types=1);

namespace craft\base {
    class Component
    {
    }
}

namespace {
    require dirname(__DIR__) . '/src/services/Transcode.php';

    $service = new class extends \nystudio107\transcoder\services\Transcode {
        public function graph(array $video, ?int $width, ?int $height, string $animation): string
        {
            return $this->buildVideoWatermarkFilterComplex($video, [
                'width' => $width, 'height' => $height, 'opacity' => 100,
                'animation' => $animation, 'position' => 'top-left',
                'paddingTop' => 0, 'paddingLeft' => 0, 'paddingRight' => 0, 'paddingBottom' => 0,
            ]);
        }
    };

    // Measure white logo bounds on black after the actual overlay filter.
    foreach ([
        ['320x180', '1024x1024', 38, 38, 17, 17],
        ['320x180', '152x152', 38, 38, 17, 17],
        ['720x1280', '1024x512', 38, null, 38, 19],
        ['1080x1920', '128x128', 38, 38, 57, 57],
        ['1920x1080', '512x512', 38, 38, 101, 101],
        ['720x406', '512x256', null, 20, 40, 20],
        ['720x406', '512x256', null, null, 54, 27],
        ['720x406', '32x16', null, null, 32, 16],
        ['1280x720', '512x512', 38, 38, 17, 17, ['width' => 320, 'height' => 180]],
        ['720x1280', '512x512', 38, 38, 19, 19, ['preVideoFilters' => ['crop=360:640']], 'pulse'],
    ] as $case) {
        [$frame, $logo, $width, $height, $w, $h] = $case;
        $graph = $service->graph($case[6] ?? [], $width, $height, $case[7] ?? 'none');
        $graph .= ';[vout]bbox=min_val=100[measured]';
        $output = [];
        exec("ffmpeg -hide_banner -f lavfi -i color=black:s=$frame -f lavfi -i color=white:s=$logo"
            . ' -filter_complex ' . escapeshellarg($graph) . " -map '[measured]' -frames:v 1 -f null - 2>&1", $output, $code);
        $log = implode("\n", $output);
        if ($code || !str_contains($log, " w:$w h:$h ")) {
            throw new RuntimeException("Expected {$w}x{$h} on $frame\n$log");
        }
    }
    echo "Watermark FFmpeg checks passed\n";
}
