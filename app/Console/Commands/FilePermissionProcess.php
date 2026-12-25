<?php

namespace App\Console\Commands;

use ErrorException;
use Illuminate\Console\Command;

class FilePermissionProcess extends Command
{
    protected $signature = 'file:permission';

    protected $description = 'Open up the sitemap and robots file permissions and rebuild the storage file index';

    public function handle(): void
    {
        foreach ([public_path('sitemap.xml'), base_path('sitemap.xml'), public_path('robots.txt'), base_path('robots.txt')] as $path) {
            $this->openFilePermission(path: $path);
        }

        $this->call('storage:index');
    }

    private function openFilePermission(string $path): void
    {
        if (! is_file($path)) {
            return;
        }

        try {
            chmod($path, 0777);
        } catch (ErrorException $exception) {
            $this->warn('Could not change the permission of '.$path.': '.$exception->getMessage());
        }
    }
}
