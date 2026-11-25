<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * A few still pictures from a video, so a screen recording of a post or a shared reel can be matched like a photo.
 * Uses ffmpeg (config businessos.assistant.ffmpeg); without it, or for a video it cannot read, there are no frames.
 */
class VideoFrames
{
    /** One frame per second from the start: a recording of a post shows it right away. */
    private const MAX_FRAMES = 8;

    /**
     * JPEG frames of the video, at most one per second of its first seconds.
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

            $result = Process::timeout(30)->run([
                (string) config('businessos.assistant.ffmpeg'), '-hide_banner', '-loglevel', 'error', '-nostdin',
                '-i', $directory.'/video',
                '-vf', 'fps=1,scale=480:-2',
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
}
