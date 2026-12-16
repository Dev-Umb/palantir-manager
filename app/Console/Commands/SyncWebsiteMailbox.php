<?php

namespace App\Console\Commands;

use App\Integrations\Feishu\SalesMailbox;
use App\Models\WebsiteMailbox;
use Illuminate\Console\Command;

class SyncWebsiteMailbox extends Command
{
    protected $signature = 'xyc:sync-website-mail {--self-test : Send one diagnostic message to the sales mailbox itself}';

    protected $description = 'Read new website sales mail from the dedicated Feishu inbox';

    public function handle(SalesMailbox $sales): int
    {
        if (! WebsiteMailbox::sales()) {
            $this->info('Sales mailbox not connected.');

            return $this->option('self-test') ? self::FAILURE : self::SUCCESS;
        }
        if ($this->option('self-test')) {
            $accepted = $sales->sendSelfTest();
            $this->info($accepted ? 'Test accepted by SMTP.' : 'Test delivery not confirmed.');

            return $accepted ? self::SUCCESS : self::FAILURE;
        }

        $result = $sales->sync();
        $this->info($result['ok'] ? 'Imported '.$result['imported'].' message(s).' : 'Sales mailbox temporarily unavailable.');

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
