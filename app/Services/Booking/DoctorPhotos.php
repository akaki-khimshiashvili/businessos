<?php

namespace App\Services\Booking;

use App\Services\Website\HeroPhotos;
use App\Services\Website\ProductPhotos;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A doctor's photo: re-encoded as an upright JPEG (so only a real picture is ever kept) under a name made here, on the
 * private disk. Replacing or removing it deletes the old file.
 */
class DoctorPhotos
{
    public const FOLDER = 'doctor-photos';

    public function __construct(private HeroPhotos $images, private ProductPhotos $sizes) {}

    /**
     * Keeps the uploaded bytes and returns the path.
     *
     * @throws RuntimeException when the file is not a photo GD can read
     */
    public function store(int $shopId, string $bytes): string
    {
        $path = self::FOLDER."/{$shopId}/".Str::uuid()->toString().'.jpg';
        $jpeg = $this->images->cut($bytes, ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1]);
        Storage::disk(config('filesystems.default'))->put($path, $jpeg, ['visibility' => 'private']);

        return $path;
    }

    public function forget(?string $path): void
    {
        if ($path === null || ! str_starts_with($path, self::FOLDER.'/')) {
            return;
        }

        $this->sizes->forget($path);
        Storage::disk(config('filesystems.default'))->delete($path);
    }
}
