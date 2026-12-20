<?php

namespace Tests;

use App\Models\Permission;
use App\Models\ReimbursementUpload;
use App\Models\Role;
use App\Support\BusinessFileStorage;
use App\Support\InvoiceMemoryWorkspace;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait ReimbursementVoucherFixtures
{
    private function role(string $name, string $action): Role
    {
        $role = Role::firstOrCreate(['name' => $name], ['label' => $name]);
        $permission = Permission::firstOrCreate(['key' => 'reimbursements.'.$action],
            ['module' => 'reimbursements', 'action' => $action, 'label' => $action]);
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        return $role;
    }

    private function upload(string $bytes = '%PDF-test', string $mime = 'application/pdf'): ReimbursementUpload
    {
        $name = match ($mime) {
            'image/png' => '凭证.png', 'image/jpeg' => '凭证.jpg', default => '同名原件.pdf',
        };
        $stored = app(BusinessFileStorage::class)->storeBytes('attachments/'.Str::uuid(), $bytes, $name, $mime);

        return ReimbursementUpload::factory()->create(['user_id' => $this->owner->id, 'stored_attachment_id' => $stored->id]);
    }

    private function useTemporaryWorkspace(): void
    {
        $this->mock(InvoiceMemoryWorkspace::class)->shouldReceive('run')->andReturnUsing(function (callable $callback): mixed {
            $dir = Storage::disk('local')->path('job-'.Str::uuid());
            File::makeDirectory($dir, 0700);
            try {
                return $callback($dir);
            } finally {
                File::deleteDirectory($dir);
            }
        });
    }

    private function prepareDocuments(): void
    {
        $this->useTemporaryWorkspace();
        $disk = Storage::disk('local');
        $fixtures = Process::path($disk->path(''))->run(['python3', '-c', <<<'PYTHON'
from importlib.util import find_spec
from shutil import which
if not find_spec('PIL') or not all(which(tool) for tool in ('pdfinfo', 'pdfunite', 'pdftoppm')):
    raise SystemExit(77)
from PIL import Image
red = Image.new('RGB', (80, 50), 'red')
red.save('two.pdf', save_all=True, append_images=[Image.new('RGB', (80, 50), 'green')])
photo = Image.new('RGB', (80, 50), 'blue')
orientation = photo.getexif()
orientation[274] = 6
photo.save('photo.jpg', exif=orientation)
Image.new('RGBA', (60, 80), (0, 0, 0, 0)).save('transparent.png')
PYTHON]);
        if (in_array($fixtures->exitCode(), [77, 127], true)) {
            $this->markTestSkipped('Local PDF integration requires Poppler and Python Pillow.');
        }
        $this->assertTrue($fixtures->successful(), $fixtures->errorOutput());
    }
}
