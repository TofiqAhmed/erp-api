<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Order documents (invoices, bills of lading…) lay on the public disk, where
 * anyone with a file's web address could open it without signing in.
 */
return new class extends Migration
{
    private const FOLDER = 'purchase-order-documents';

    public function up(): void
    {
        $this->move('public', 'local');
    }

    public function down(): void
    {
        $this->move('local', 'public');
    }

    /**
     * A file is only taken away once its copy is complete, so this can be run
     * again after a failure.
     */
    private function move(string $from, string $to): void
    {
        // Tests must not touch the real files.
        if (app()->runningUnitTests()) {
            return;
        }

        $source = Storage::disk($from);
        $target = Storage::disk($to);

        foreach ($source->allFiles(self::FOLDER) as $path) {
            if (! $target->exists($path) || $target->size($path) !== $source->size($path)) {
                $target->writeStream($path, $source->readStream($path));
            }

            if (! $target->exists($path) || $target->size($path) !== $source->size($path)) {
                throw new RuntimeException("Could not copy {$path}; it was left where it is.");
            }

            $source->delete($path);
        }
    }
};
