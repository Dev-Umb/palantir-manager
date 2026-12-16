<?php

namespace App\Console\Commands;

use App\Integrations\Feishu\SalesMailbox;
use App\Models\WebsiteMailbox;
use Illuminate\Console\Command;
use Throwable;

class SyncWebsiteMailbox extends Command
{
    protected $signature = 'xyc:sync-website-mail {--connect : Configure the dedicated mailbox from a private terminal} {--self-test : Send one diagnostic message to the sales mailbox itself}';

    protected $description = 'Read new website sales mail from the dedicated Feishu inbox';

    public function handle(SalesMailbox $sales): int
    {
        if ($this->option('connect')) {
            return $this->connect($sales);
        }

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

    private function connect(SalesMailbox $sales): int
    {
        if (! $this->input->isInteractive() || $this->option('no-interaction') || $this->option('self-test')) {
            $this->error('Use --connect alone in an interactive terminal.');

            return self::FAILURE;
        }

        try {
            $password = $this->secret('Feishu sales mailbox app password', false);
            $connected = is_string($password) && trim($password) !== '' && strlen($password) <= 256
                && $sales->connect($password);
        } catch (Throwable) {
            $connected = false;
        } finally {
            unset($password);
        }

        if (! $connected) {
            $this->error('Mailbox connection could not be verified. No credential was displayed.');

            return self::FAILURE;
        }

        $this->info('Sales mailbox connected.');

        return self::SUCCESS;
    }
}
