<?php

namespace App\Enums;

/**
 * Lifecycle of a product spreadsheet import: uploaded → (columns mapped) queued → processing → finished/failed.
 */
enum ImportStatus: string
{
    case Uploaded = 'uploaded';
    case Queued = 'queued';
    case Processing = 'processing';
    case Finished = 'finished';
    case Failed = 'failed';

    public function isRunning(): bool
    {
        return $this === self::Queued || $this === self::Processing;
    }
}
