<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class ExcelQuotationEngine
{
    public function inspect(string $bytes, string $extension): array
    {
        return $this->run('inspect', [], $bytes, $extension);
    }

    public function calculate(array $blueprint, array $plan): array
    {
        return [...$plan, ...$this->run('calculate', ['workbook_blueprint' => $blueprint, 'fill_plan' => $plan])];
    }

    /** @return array{bytes:string,format_verified:bool,written_cells:int,merged_count:int} */
    public function fill(string $bytes, string $extension, array $blueprint, array $plan): array
    {
        return $this->run('fill', ['format_fingerprint' => $blueprint['format_fingerprint'], 'cell_writes' => $plan['cell_writes']], $bytes, $extension);
    }

    private function run(string $action, array $payload, ?string $bytes = null, ?string $extension = null): array
    {
        $config = config('quotation.excel_assistant');
        $args = [$config['python_bin'], base_path('scripts/excel_quotation_engine.py'), $action];
        $dir = sys_get_temp_dir().'/excel-'.Str::uuid();
        try {
            if ($bytes !== null) {
                if (! in_array($extension, ['xls', 'xlsx'], true) || strlen($bytes) > $config['max_file_bytes']) {
                    throw ValidationException::withMessages(['file' => '文件类型或大小不符合要求。']);
                }
                File::makeDirectory($dir, 0700);
                $path = $dir.'/input.'.$extension;
                File::put($path, $bytes);
                array_push($args, '--template', $path, '--soffice', $config['soffice_bin'], '--output', $dir.'/result.xlsx');
            }
            $process = new Process($args, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 60);
            $process->run();
            $result = json_decode($process->getOutput(), true);
            if (! $process->isSuccessful() || ! is_array($result)) {
                throw ValidationException::withMessages(['file' => $result['error'] ?? 'Excel 处理失败，请检查模板或稍后重试。']);
            }
            if ($action === 'fill') {
                if (($result['format_verified'] ?? false) !== true) {
                    throw ValidationException::withMessages(['file' => '原表格式校验失败，已停止生成。']);
                }
                $result['bytes'] = File::get($dir.'/result.xlsx');
            }

            return $result;
        } finally {
            if ($bytes !== null) {
                File::deleteDirectory($dir);
            }
        }
    }
}
