<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['user_id', 'title', 'status', 'template_file_id', 'latest_output_file_id',
    'workbook_blueprint', 'parameter_ledger', 'fill_plan', 'plan_version', 'active_run_status', 'active_run_error'])]
class ExcelQuotationSession extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return ['workbook_blueprint' => 'array', 'parameter_ledger' => 'array', 'fill_plan' => 'array', 'plan_version' => 'integer'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ExcelQuotationMessage::class, 'session_id')->orderBy('id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(ExcelQuotationFile::class, 'session_id')->orderBy('revision');
    }

    public function busy(): bool
    {
        return in_array($this->active_run_status, ['queued', 'running'], true);
    }

    public function publishPlan(array $plan, array $ledger): void
    {
        $this->update(['fill_plan' => $plan, 'plan_version' => $plan['plan_version'], 'parameter_ledger' => $ledger, 'status' => 'ready_to_generate']);
        $this->messages()->create(['role' => 'assistant', 'cards' => [['type' => 'fill_plan_preview', ...collect($plan)->except(['cell_writes', 'rows'])->all()]]]);
    }
}
