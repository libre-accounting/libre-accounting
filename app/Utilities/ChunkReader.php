<?php

namespace App\Utilities;

use Maatwebsite\Excel\ChunkReader as BaseChunkReader;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Files\TemporaryFile;
use Maatwebsite\Excel\Reader;
use Throwable;

class ChunkReader extends BaseChunkReader
{
    /**
     * Delete the working copy of a file that fails to import too, as the library only does it after the last row.
     */
    public function read(WithChunkReading $import, Reader $reader, TemporaryFile $temporaryFile)
    {
        try {
            return parent::read($import, $reader, $temporaryFile);
        } catch (Throwable $e) {
            $temporaryFile->delete();

            throw $e;
        }
    }
}
