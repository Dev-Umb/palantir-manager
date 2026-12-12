<?php

namespace App\Support;

use App\Ai\Agents\ExcelQuotationAgent;
use App\Models\ExcelQuotationMessage;
use App\Models\ExcelQuotationSession;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExcelQuotationPlanner
{
    public function __construct(private ExcelQuotationEngine $engine, private ExcelQuotationWebSearch $web, private ExcelQuotationAgent $agent) {}

    /** @return array{array, array, array, bool} */
    private function context(ExcelQuotationSession $session): array
    {
        $items = [];
        $columns = [];
        $targets = [];
        $foreign = false;
        foreach ($session->workbook_blueprint['sheets'] as $index => $sheet) {
            if (! $sheet['item_rows'] || ! $sheet['targets']) {
                continue;
            }
            foreach ($sheet['item_rows'] as $row) {
                $id = $index.':'.$row['row'];
                $items[$id] = [...$row, 'id' => $id, 'sheet' => $sheet['name'],
                    'fixed_column' => count($sheet['quantity_columns']) === 1 ? $sheet['quantity_columns'][0] : null];
            }
            foreach ($sheet['headers'] as $header) {
                if (in_array($header['column'], $sheet['quantity_columns'], true)) {
                    $columns[$header['column']] = $header['label'];
                }
            }
            $targets += $sheet['targets'];
            $foreign = $foreign || collect($sheet['targets'])->contains(fn (string $kind): bool => str_starts_with($kind, 'usd'));
        }
        if (collect($items)->every(fn (array $item): bool => $item['fixed_column'] !== null)) {
            $columns = array_slice($columns, 0, 1, true);
        }

        return [$items, $columns, $targets, $foreign];
    }

    /** Rebuild pre-inline cards for display and validation without rewriting past messages. */
    public function activeCard(ExcelQuotationSession $session): ?array
    {
        $ledger = $session->parameter_ledger;
        $card = $ledger['clarification_card'] ?? null;
        foreach ($card['questions'] ?? [] as $question) {
            if (in_array('manual', array_column($question['options'], 'value'), true)) {
                $card['questions'] = $this->clarify($ledger, ...$this->context($session));
                break;
            }
        }

        return $card;
    }

    /** @return array{array, array, ?array} */
    public function turn(ExcelQuotationSession $session, ExcelQuotationMessage $message): array
    {
        [$items, $columns, $targets, $foreign] = $this->context($session);
        $ledger = $session->parameter_ledger ?? ['active_rules' => [], 'revoked' => [], 'web_evidence' => [], 'quantities' => [], 'currency' => 'CNY'];
        $text = $message->answers ? $this->confirm($ledger, $items, $message->answers) : $message->content;
        if ($text !== '') {
            $history = $session->messages()->reorder('id', 'desc')->where('role', 'user')->where('status', 'completed')
                ->limit(12)->pluck('content')->reverse()->values();
            $delta = $this->agent->extract(['items' => array_values($items), 'columns' => $columns, 'targets' => $targets,
                'history' => $history, 'current' => Arr::except($ledger, ['web_evidence', 'clarification_card', 'pending']), 'input' => $text]);
            $choices = $message->answers['choices'] ?? [];
            if (isset($choices['columns'])) {
                unset($delta['target_columns'], $delta['fx_rate'], $delta['lookup_fx']);
            }
            if (isset($choices['quantity'])) {
                unset($delta['quantity_column']);
            }
            $this->applyDelta($ledger, $items, $delta, $text, $message->answers ?? []);
            if (! empty($delta['lookup_fx']) && empty($delta['fx_rate'])) {
                unset($ledger['fx_rate']);
            }
            if (($delta['lookup_fx'] ?? false) || ($foreign && empty($ledger['fx_rate']) && ($ledger['target_columns'] ?? '') !== 'cny'
                && empty($ledger['web_evidence']['fx']['available']))) {
                $ledger['web_evidence']['fx'] = $this->web->lookupExchangeRate();
            }
        }
        unset($ledger['clarification_card']);
        $ledger['revoked'] = array_values(array_unique($ledger['revoked']));
        $cards = [['type' => 'parameter_ledger', 'revoked' => $ledger['revoked'], 'active_rules' => array_values($ledger['active_rules']), 'currency' => 'CNY']];
        if ($ledger['web_evidence']) {
            $cards[] = ['type' => 'web_search_evidence', 'items' => array_values($ledger['web_evidence'])];
        }
        $questions = $this->clarify($ledger, $items, $columns, $targets, $foreign);
        if ($questions) {
            $cards[] = $ledger['clarification_card'] = ['type' => 'clarification_card', 'id' => (string) Str::uuid(), 'questions' => $questions];

            return [$ledger, $cards, null];
        }
        $rows = [];
        foreach ($items as $id => $item) {
            $rule = $ledger['active_rules'][$id] ?? null;
            if (! $rule) {
                continue;
            }
            $column = $item['fixed_column'] ?? $ledger['quantity_column'];
            $rows[] = ['id' => $id, 'sheet' => $item['sheet'], 'row' => $item['row'], 'quantity_column' => $column,
                'qty' => $ledger['quantities'][$id] ?? $item['quantities'][$column],
                'unit_price_cny' => $rule['value'], 'source_label' => $rule['source_label']];
        }

        return [$ledger, $cards, $this->calculate($session, $ledger, $rows)];
    }

    private function isLarge(array $item, array $ledger): bool
    {
        return $item['large'] || ($ledger['quantities'][$item['id']] ?? 0) >= 1000;
    }

    /** @return array<string, true> */
    private function confirmedPriceRows(array $ledger, array $items, array $submission): array
    {
        $choices = $submission['choices'] ?? [];
        $confirmed = [];
        if (isset($choices['remaining']) && ! isset($submission['inputs']['remaining']['bulk_note'])) {
            $confirmed = array_fill_keys(array_column($ledger['pending'], 'id'), true);
        }
        if (isset($choices['large'])) {
            foreach ($items as $id => $item) {
                if ($this->isLarge($item, $ledger) && isset($ledger['active_rules'][$id])) {
                    $confirmed[$id] = true;
                }
            }
        }

        return $confirmed;
    }

    private function applyDelta(array &$ledger, array $items, array $delta, string $content, array $submission): void
    {
        $confirmedPrices = $this->confirmedPriceRows($ledger, $items, $submission);
        $terms = $submission['choices']['terms'] ?? null;
        $text = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $content);
        $deferred = $terms === 'fill_quantities' ? ($ledger['clarification'] ?? '') : '';
        $ledger['clarification'] = implode(' ', array_unique(array_filter([$deferred, trim($delta['clarification'] ?? '')])));
        $included = preg_match('/已含|不另加|无需运费|(?<!不)(?<!未)含运费/u', $text);
        $ledger['freight'] = $terms !== 'included' && (($delta['freight'] ?? false) || (! $included && (! empty($ledger['freight'])
            || (str_contains($text, '公里') && str_contains($text, '运费')))));
        foreach ($delta['revoked'] ?? [] as $old) {
            if (! $this->mentioned($text, $old) && ! (preg_match('/作废|不用参考|不按前面|撤销/u', $text)
                && in_array($old, array_column($ledger['active_rules'], 'value'), true))) {
                continue;
            }
            foreach ($ledger['active_rules'] as $id => $rule) {
                if ($rule['value'] === $old && ! isset($confirmedPrices[$id])) {
                    unset($ledger['active_rules'][$id]);
                }
            }
            $ledger['revoked'][] = $old;
        }
        foreach ($delta['prices'] ?? [] as $rule) {
            $value = $rule['value'];
            if (! $this->mentioned($text, $value) || in_array($value, $delta['revoked'] ?? [], true)) {
                continue;
            }
            $blanket = $rule['id'] === '*';
            foreach ($items as $id => $item) {
                if (isset($confirmedPrices[$id]) || (! $blanket && $id !== $rule['id'])) {
                    continue;
                }
                $previous = $ledger['active_rules'][$id] ?? null;
                if ($blanket && ($item['exceptional'] || ($previous && ! $previous['blanket']))) {
                    continue;
                }
                if ($item['exceptional'] && ! $this->specificPrice($item, $text, $value)) {
                    continue;
                }
                $this->price($ledger, $item, $value, $blanket ? '其余同类' : '业务员报价', $blanket);
            }
        }
        foreach ($delta['quantities'] ?? [] as $rule) {
            if (! isset($submission['inputs']['terms'][$rule['id']]) && isset($items[$rule['id']]) && $this->mentioned($text, $rule['value'])) {
                $ledger['quantities'][$rule['id']] = $rule['value'];
                unset($ledger['reviewed_large']);
            }
        }
        $fx = $delta['fx_rate'] ?? '';
        if ($this->mentioned($text, $fx) && preg_match('/汇率|美元|USD|换算/i', $text)) {
            $ledger['fx_rate'] = $fx;
            unset($ledger['web_evidence']['fx']);
        }
        if (in_array($delta['target_columns'] ?? '', ['core', 'cny'], true)
            && preg_match('/只填|仅填|只要|只算|不填|不算|核心列|全部列|填.*列|填.*美元/u', $text)) {
            $ledger['target_columns'] = $delta['target_columns'];
        }
        if (! empty($delta['quantity_column']) && preg_match('/\b'.preg_quote($delta['quantity_column'], '/').'\s*列/i', $text)) {
            $ledger['quantity_column'] = $delta['quantity_column'];
        }
        foreach (array_slice(array_unique($delta['search'] ?? []), 0, 2) as $id) {
            if (isset($items[$id]) && ! isset($confirmedPrices[$id])) {
                $item = $items[$id];
                $reference = $this->web->searchMaterialPrice($item['name'], $item['unit']);
                $ledger['web_evidence'][$id] = [...$reference, 'id' => $id, 'item_name' => $item['name'], 'unit' => $item['unit']];
                unset($ledger['active_rules'][$id],$ledger['skip'][$id]);
            }
        }
    }

    private function specificPrice(array $item, string $text, string $value): bool
    {
        foreach (preg_split('/[，,。；;\\n]|其他|其余/u', $text) as $phrase) {
            if ((str_contains($phrase, $item['name']) || str_contains($phrase, $item['row'].'行'))
                && $this->mentioned($phrase, $value)) {
                return true;
            }
        }

        return false;
    }

    private function mentioned(string $text, string $value): bool
    {
        return preg_match('/^\d{1,12}(?:\.\d{1,8})?$/D', $value) && (float) $value > 0
            && preg_match('/(?<![\d.])'.preg_quote($value, '/').'(?![\d.])/', $text);
    }

    private function price(array &$ledger, array $item, string $value, string $label, bool $blanket = false): void
    {
        $id = $item['id'];
        $previous = $ledger['active_rules'][$id] ?? null;
        if ($previous && $previous['value'] !== $value) {
            $ledger['revoked'][] = $previous['value'];
        }
        $ledger['active_rules'][$id] = ['id' => $id, 'name' => $item['name'], 'unit' => $item['unit'], 'value' => $value,
            'source_label' => $label, 'blanket' => $blanket];
        unset($ledger['skip'][$id],$ledger['reviewed_large']);
    }

    /** @param array<string, array> $items */
    private function confirm(array &$ledger, array $items, array $submission): string
    {
        $answers = $submission['choices'] ?? $submission;
        $inputs = $submission['inputs'] ?? [];
        if (isset($answers['quantity'])) {
            $ledger['quantity_column'] = $answers['quantity'];
        }
        if (isset($answers['columns'])) {
            $ledger['target_columns'] = $answers['columns'] === 'cny' ? 'cny' : 'core';
            if ($answers['columns'] === 'core_fx') {
                $ledger['fx_rate'] = $ledger['web_evidence']['fx']['rate'];
                $ledger['web_evidence']['fx']['confirmed'] = true;
            } elseif ($answers['columns'] === 'custom_fx') {
                $ledger['fx_rate'] = $inputs['columns']['fx_rate'];
                unset($ledger['web_evidence']['fx']);
            }
        }

        $remaining = $answers['remaining'] ?? null;
        if ($remaining && ! isset($inputs['remaining']['bulk_note'])) {
            foreach ($ledger['pending'] as $item) {
                $id = $item['id'];
                $reference = $this->referencePrice($ledger, $id);
                if ($remaining === 'web' && $reference !== null) {
                    $this->price($ledger, $item, $reference, '网价已确认');
                    $ledger['web_evidence'][$id]['confirmed'] = true;
                } elseif (isset($inputs['remaining'][$id])) {
                    $this->price($ledger, $item, $inputs['remaining'][$id], '卡片手填单价');
                } elseif (in_array($remaining, ['blank', 'custom_prices'], true)) {
                    $ledger['skip'][$id] = true;
                }
            }
        }

        if (($answers['large'] ?? '') === 'custom_prices') {
            foreach ($inputs['large'] as $id => $value) {
                $this->price($ledger, $items[$id], $value, '卡片手填单价');
            }
        }
        if (isset($answers['large'])) {
            $ledger['reviewed_large'] = true;
        }
        foreach (Arr::except($inputs['terms'] ?? [], ['note']) as $id => $quantity) {
            $ledger['quantities'][$id] = $quantity;
        }
        if (($answers['terms'] ?? '') === 'included') {
            $ledger['freight'] = false;
        }
        if (($answers['terms'] ?? '') === 'custom_note') {
            unset($ledger['clarification']);
        }

        return implode("\n", array_filter([$inputs['remaining']['bulk_note'] ?? null, $inputs['terms']['note'] ?? null], 'is_string'));
    }

    private function referencePrice(array $ledger, string $id): ?string
    {
        return $ledger['web_evidence'][$id]['candidates'][0]['suggested_price'] ?? null;
    }

    /** @return array{key:string, label:string, input_type:string, placeholder:string, unit:string, required:bool, suggested_value:?string} */
    private function field(string $key, string $label, string $placeholder, string $unit = '', bool $required = true, ?string $suggestion = null, string $type = 'digit'): array
    {
        return compact('key', 'label', 'placeholder', 'unit', 'required') + ['input_type' => $type, 'suggested_value' => $suggestion];
    }

    private function priceField(array $item, ?string $quantity, ?string $current = null, ?string $suggestion = null): array
    {
        $name = trim("R{$item['row']} {$item['name']} ".($item['spec'] ?? ''));
        if ($quantity === null && count($item['quantities']) > 1) {
            $name .= '（'.implode(' / ', Arr::map($item['quantities'], fn (string $qty, string $col): string => "$col 列 $qty")).'）';
        }
        $label = $name.($quantity ? "（{$quantity} {$item['unit']}）" : '').'单价';

        return $this->field($item['id'], $label, $current ? "当前单价 $current" : '输入人民币单价', '元/'.$item['unit'],
            required: $current !== null, suggestion: $suggestion);
    }

    private function clarify(array &$ledger, array $items, array $columns, array $targets, bool $foreign): array
    {
        $questions = [];
        $ask = function (string $key, string $title, array $choices, array $inputs = []) use (&$questions): void {
            $options = [];
            foreach ($choices as $value => $label) {
                $option = compact('value', 'label');
                if (! empty($inputs[$value])) {
                    $option['fields'] = $inputs[$value];
                }
                $options[] = $option;
            }
            $questions[] = compact('key', 'title', 'options');
        };
        if (! $columns) {
            throw ValidationException::withMessages(['file' => '未识别到数量或重量列，请检查模板表头后新建报价并重新上传。']);
        }
        if (count($columns) === 1) {
            $ledger['quantity_column'] = array_key_first($columns);
        }
        $column = $ledger['quantity_column'] ?? '';
        if (! isset($columns[$column])) {
            $column = '';
            uasort($columns, fn (string $a, string $b): int => (int) str_contains($b, '总数量') <=> (int) str_contains($a, '总数量'));
            $choices = [];
            foreach ($columns as $c => $label) {
                $choices[$c] = "乘 $c 列 $label";
            }
            $ask('quantity', '按哪一列的数量计价？', $choices);
        }
        if (! $foreign) {
            $ledger['target_columns'] = 'cny';
        }
        $mode = $ledger['target_columns'] ?? '';
        $fx = $ledger['web_evidence']['fx']['rate'] ?? null;
        if (! $mode || ($mode === 'core' && empty($ledger['fx_rate']))) {
            $all = implode(' / ', array_keys($targets));
            $domestic = array_filter($targets, fn (string $k): bool => ! str_starts_with($k, 'usd'));
            $choices = [];
            if (! empty($ledger['fx_rate'])) {
                $choices['core'] = "填 $all 和合计，汇率 ".$ledger['fx_rate'];
            } elseif ($fx) {
                $choices['core_fx'] = "确认汇率 {$fx}，填 $all 和合计";
            }
            if (array_diff($domestic, ['ton'])) {
                $choices['cny'] = '只填人民币相关列 '.implode(' / ', array_keys($domestic));
            }
            $choices['custom_fx'] = '自定义结算汇率，填全部核心列';
            $ask('columns', '填写哪些列？未提供的海运、税费留空', $choices, ['custom_fx' => [
                $this->field('fx_rate', '自定义汇率（1 USD 等于多少 CNY）', '如 7.20', 'CNY/USD', suggestion: $fx),
            ]]);
        }
        $pending = $large = $largeFields = $missing = [];
        foreach ($items as $id => $item) {
            $rule = $ledger['active_rules'][$id] ?? null;
            if (! $rule && ! isset($ledger['skip'][$id])) {
                $pending[] = $item;
            }
            $boundColumn = $item['fixed_column'] ?? $column;
            $quantity = $ledger['quantities'][$id] ?? $item['quantities'][$boundColumn] ?? null;
            if ($rule && $this->isLarge($item, $ledger)) {
                $display = $quantity ?? max($item['quantities'] ?: [0]);
                $large[] = $item['name'].' '.$display.$item['unit'].' × ¥'.$rule['value'];
                $largeFields[] = $this->priceField($item, $display, $rule['value']);
            }
            if ($rule && $boundColumn && $quantity === null) {
                if (in_array($boundColumn, $item['non_empty'] ?? [], true)) {
                    throw ValidationException::withMessages(['file' => $boundColumn.$item['row'].' 已有公式或文字，不能覆盖，请选择其他数量列或检查模板。']);
                }
                $missing[] = $this->field($id, "R{$item['row']} {$item['name']} 数量", '输入数量或重量', $item['unit']);
            }
        }
        if ($large && empty($ledger['reviewed_large'])) {
            $ask('large', '大额项请复核 · '.implode('、', $large), ['ok' => '按以上单价计入', 'custom_prices' => '在下方修改以上大额项单价'],
                ['custom_prices' => $largeFields]);
        }
        $terms = array_filter([! empty($ledger['freight']) ? '里程和运费是否已计入单价？' : '', $ledger['clarification'] ?? '']);
        if ($missing || $terms) {
            $choices = $fields = [];
            if ($missing) {
                $choices['fill_quantities'] = $terms ? '先补数量或重量，其他口径稍后确认' : '补齐缺失的数量或重量';
                $fields['fill_quantities'] = $missing;
            }
            if ($terms) {
                if (! empty($ledger['freight']) && empty($ledger['clarification'])) {
                    $choices['included'] = '已含运费，不另加'.($missing ? '，并补齐数量' : '');
                    $fields['included'] = $missing;
                }
                $choices['custom_note'] = $missing ? '补齐数量并填写说明' : '填写补充说明';
                $hint = ! empty($ledger['freight']) ? '如：450 公里运费已含在单价中' : '请填写补充说明';
                $fields['custom_note'] = [...$missing, $this->field('note', '补充说明', $hint, type: 'text')];
            }
            if ($missing) {
                $terms[] = '请补充缺失的数量或重量。';
            }
            $ask('terms', implode(' ', $terms), $choices, $fields);
        }
        $ledger['pending'] = $pending;
        if ($pending) {
            $names = implode('、', array_column(array_slice($pending, 0, 6), 'name'));
            if (count($pending) > 6) {
                $names .= '等 '.count($pending).' 项';
            }
            $choices = $fields = $prices = $unpriced = [];
            foreach ($pending as $item) {
                $id = $item['id'];
                $suggestion = $this->referencePrice($ledger, $id);
                $quantity = $ledger['quantities'][$id] ?? $item['quantities'][$item['fixed_column'] ?? $column] ?? null;
                $price = $this->priceField($item, $quantity, suggestion: $suggestion);
                $prices[] = $price;
                if ($suggestion === null) {
                    $unpriced[] = $price;
                }
            }
            if (count($unpriced) < count($pending)) {
                $choices['web'] = '采用已列明的同单位参考价'.($unpriced ? '，其余可补填，留空待确认' : '');
                $fields['web'] = $unpriced;
            }
            if (count($pending) <= 6) {
                $choices['custom_prices'] = '逐行填写单价';
                $fields['custom_prices'] = $prices;
            } else {
                $choices['custom_prices'] = '批量填写单价与重量';
                $fields['custom_prices'] = [$this->field('bulk_note', '各品类单价与重量', '直接粘贴或输入各品类单价与重量，如：承台5850，T梁6000，其他5900', type: 'text')];
            }
            if ($ledger['active_rules']) {
                $choices['blank'] = '以上未报价行全部留空';
            }
            $ask('remaining', '请单独确认未报价或异类项 · '.$names, $choices, $fields);
        }

        return $questions;
    }

    private function calculate(ExcelQuotationSession $session, array $ledger, array $rows): array
    {
        return $this->engine->calculate($session->workbook_blueprint, ['plan_version' => $session->plan_version + 1,
            'target_columns' => $ledger['target_columns'], 'fx_rate' => $ledger['fx_rate'] ?? null, 'rows' => $rows]);
    }

    /** @return array{array,array} */
    public function adjust(ExcelQuotationSession $session, array $input): array
    {
        $rows = $session->fill_plan['rows'];
        $ledger = $session->parameter_ledger;
        $changed = false;
        if (isset($input['unit_price_cny']) || isset($input['qty'])) {
            foreach ($rows as $index => $row) {
                if ($row['sheet'] !== $input['sheet'] || $row['row'] !== (int) $input['row']) {
                    continue;
                }
                $changed = true;
                $id = $row['id'];
                if (isset($input['unit_price_cny'])) {
                    $this->price($ledger, $ledger['active_rules'][$id], (string) $input['unit_price_cny'], '人工微调确认');
                    $rows[$index]['unit_price_cny'] = (string) $input['unit_price_cny'];
                }
                if (isset($input['qty'])) {
                    $rows[$index]['qty'] = $ledger['quantities'][$id] = (string) $input['qty'];
                }
                $rows[$index]['source_label'] = '人工微调确认';
                break;
            }
            if (! $changed) {
                throw ValidationException::withMessages(['row' => '所选行不在核对表中。']);
            }
        }
        foreach (['fx_rate', 'target_columns'] as $key) {
            if (isset($input[$key])) {
                $ledger[$key] = (string) $input[$key];
                $changed = true;
            }
        }
        if (! $changed) {
            throw ValidationException::withMessages(['row' => '请选择要修改的参数。']);
        }

        return [$this->calculate($session, $ledger, $rows), $ledger];
    }
}
