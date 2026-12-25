<?php

namespace App\Console\Commands;

use App\Services\New\Language\LanguageService;
use Illuminate\Console\Command;

class LanguageBaseBuild extends Command
{
    protected $signature = 'lang:build-base';

    protected $description = 'Write resources/lang/base/messages.php, the master key file new languages copy and missing keys fall back to';

    public function handle(LanguageService $languageService): int
    {
        $count = $languageService->buildBaseMessages();

        $this->info("resources/lang/base/messages.php holds {$count} keys.");

        return self::SUCCESS;
    }
}
