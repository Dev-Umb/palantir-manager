<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;

class InvoiceMemoryWorkspace
{
    public function run(callable $callback, int $bytes = 0): mixed
    {
        $root = realpath(config('reimbursements.batch_memory_path'));
        if (! $root || ! is_writable($root)) {
            throw new RuntimeException('invoice_memory_unavailable');
        }
        $mount = null;
        foreach (file('/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $parts = explode(' ', $line);
            $path = str_replace('\\040', ' ', $parts[1] ?? '');
            if (($root === $path || str_starts_with($root, $path.'/')) && (! $mount || strlen($path) > strlen($mount[0]))) {
                $mount = [$path, $parts[2] ?? '', $parts[3] ?? ''];
            }
        }
        if ((($mount[1] ?? null) !== 'tmpfs' || ! in_array('noswap', explode(',', $mount[2] ?? ''), true)) || disk_free_space($root) < 100 * 1024 * 1024) {
            throw new RuntimeException('invoice_memory_capacity');
        }
        $lock = null;
        $deadline = hrtime(true) + 15_000_000_000;
        do {
            for ($i = 0; $i < config('reimbursements.render_slots'); $i++) {
                $candidate = fopen($root.'/.slot-'.$i, 'c');
                if ($candidate && flock($candidate, LOCK_EX | LOCK_NB)) {
                    $lock = $candidate;
                    break 2;
                }
                if ($candidate) {
                    fclose($candidate);
                }
            }
            usleep(100_000);
        } while (hrtime(true) < $deadline);
        if (! $lock) {
            throw new RuntimeException('invoice_memory_busy');
        }
        try {
            if ($bytes > 32 * 1024 * 1024) {
                $root = storage_path('app/private/tmp-invoices');
                if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
                    throw new RuntimeException('invoice_private_directory');
                }
            }

            return $this->withDirectory($root, $callback);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function withDirectory(string $root, callable $callback): mixed
    {
        $directory = $root.'/job-'.Str::uuid();
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('invoice_memory_directory');
        }
        try {
            return $callback($directory);
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
