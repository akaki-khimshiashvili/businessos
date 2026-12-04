<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * A few still pictures from a video, spread over its whole length, so a screen recording of a post, a shared reel or a
 * video going through several items can be matched like photos and looked at by Claude (ProductPhotoReader).
 * Uses ffmpeg (config businessos.assistant.ffmpeg); without it, or for a video it cannot read, there are no frames.
 */
class VideoFrames
{
    /** Frames taken from one video: enough to see every item a short video goes through. */
    private const MAX_FRAMES = 8;

    /** At most this many frames a second (a very short video), so they are not all the same picture. */
    private const MAX_FPS = 2;

    /** Width of each frame: plenty for matching against the product photos. */
    private const WIDTH = 480;

    /**
     * JPEG frames of the video, in order, spread evenly over its length.
     *
     * @return list<string>
     */
    public function of(string $bytes): array
    {
        if ($bytes === '') {
            return [];
        }

        $directory = storage_path('framework/cache/video-frames/'.Str::uuid()->toString());
        File::ensureDirectoryExists($directory);

        try {
            File::put($directory.'/video', $bytes);
            $fps = $this->framesPerSecond($directory.'/video');

            $result = Process::timeout(30)->run([
                (string) config('businessos.assistant.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-nostdin',
                '-i', $directory.'/video',
                '-vf', "fps={$fps},scale=".self::WIDTH.':-2',
                '-frames:v', (string) self::MAX_FRAMES,
                $directory.'/frame_%02d.jpg',
            ]);

            if ($result->failed()) {
                return [];
            }

            return collect(File::glob($directory.'/frame_*.jpg'))
                ->sort()
                ->map(fn (string $path): string => (string) File::get($path))
                ->filter(fn (string $frame): bool => $frame !== '')
                ->values()
                ->all();
        } catch (\Throwable) {
            // No ffmpeg on this server (or it could not run): the video is kept, just not looked at.
            return [];
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * How often to take a frame so MAX_FRAMES cover the whole video. ffmpeg prints the length when asked about a file
     * (it then exits with an error, since no output was given); unknown length: one a second, from the start.
     */
    private function framesPerSecond(string $path): string
    {
        $probe = Process::timeout(15)->run([(string) config('businessos.assistant.ffmpeg'), '-hide_banner', '-nostdin', '-i', $path]);

        if (preg_match('/Duration:\s*(\d+):(\d+):(\d+(?:\.\d+)?)/', $probe->errorOutput().$probe->output(), $match) !== 1) {
            return '1';
        }

        $seconds = (int) $match[1] * 3600 + (int) $match[2] * 60 + (float) $match[3];

        if ($seconds <= 0) {
            return '1';
        }

        return number_format(min(self::MAX_FPS, self::MAX_FRAMES / $seconds), 4, '.', '');
    }
}
