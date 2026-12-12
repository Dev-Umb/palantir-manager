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

    /** @return array{array, array, ?array} */
    public function turn(ExcelQuotationSession $session, ExcelQuotationMessage $message): array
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
        $ledger = $session->parameter_ledger ?? ['active_rules' => [], 'revoked' => [], 'web_evidence' => [], 'quantities' => [], 'currency' => 'CNY'];
        if (collect($items)->every(fn (array $item): bool => $item['fixed_column'] !== null)) {
            $columns = array_slice($columns, 0, 1, true);
        }
        if ($message->answers) {
            $this->confirm($ledger, $message->answers);
        } else {
            $history = $session->messages()->reorder('id', 'desc')->where('role', 'user')->where('status', 'completed')
                ->limit(12)->pluck('content')->reverse()->values();
            $delta = $this->agent->extract(['items' => array_values($items), 'columns' => $columns, 'targets' => $targets,
                'history' => $history, 'current' => Arr::except($ledger, ['web_evidence', 'clarification_card']), 'input' => $message->content]);
            $this->applyDelta($ledger, $items, $delta, $message->content);
            if (! empty($delta['lookup_fx']) && empty($delta['fx_rate'])) {
                unset($ledger['fx_rate']);
            }
            if (($delta['lookup_fx'] ?? false) || ($foreign && empty($ledger['fx_rate']) && ($ledger['target_columns'] ?? '') !== 'cny'
                && empty($ledger['web_evidence']['fx']['available']))) {
                $ledger['web_evidence']['fx'] = $this->web->lookupExchangeRate();
            }
        }
        unset($ledger['clarification_card']);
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

    private function applyDelta(array &$ledger, array $items, array $delta, string $content): void
    {
        $text = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $content);
        $ledger['clarification'] = trim($delta['clarification'] ?? '');
        $ledger['freight'] = (! empty($ledger['freight']) && ! preg_match('/已含|不另加|无需运费|含运费/u', $text))
            || ($delta['freight'] ?? false) || (preg_match('/公里/u', $text) && str_contains($text, '运费')
            && ! preg_match('/已含|不另加/u', $text));
        foreach ($delta['revoked'] ?? [] as $old) {
            if (! $this->mentioned($text, $old) && ! (preg_match('/作废|不用参考|不按前面|撤销/u', $text)
                && in_array($old, array_column($ledger['active_rules'], 'value'), true))) {
                continue;
            }
            foreach ($ledger['active_rules'] as $id => $rule) {
                if ($rule['value'] === $old) {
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
                if (! $blanket && $id !== $rule['id']) {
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
            if (isset($items[$rule['id']]) && $this->mentioned($text, $rule['value'])) {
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
            if (isset($items[$id])) {
                $item = $items[$id];
                $reference = $this->web->searchMaterialPrice($item['name'], $item['unit']);
                $ledger['web_evidence'][$id] = [...$reference, 'id' => $id, 'item_name' => $item['name'], 'unit' => $item['unit']];
                unset($ledger['active_rules'][$id],$ledger['skip'][$id]);
            }
        }
        $ledger['revoked'] = array_values(array_unique($ledger['revoked']));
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

    private function confirm(array &$ledger, array $answers): void
    {
        if (isset($answers['quantity'])) {
            $ledger['quantity_column'] = $answers['quantity'];
        }
        if (isset($answers['columns'])) {
            $ledger['target_columns'] = $answers['columns'] === 'cny' ? 'cny' : 'core';
            if ($answers['columns'] === 'core_fx') {
                $ledger['fx_rate'] = $ledger['web_evidence']['fx']['rate'];
                $ledger['web_evidence']['fx']['confirmed'] = true;
            }
        }
        if (isset($answers['remaining'])) {
            foreach ($ledger['pending'] as $item) {
                $id = $item['id'];
                $price = $ledger['web_evidence'][$id]['candidates'][0]['suggested_price'] ?? null;
                if ($answers['remaining'] === 'web' && $price) {
                    $this->price($ledger, $item, $price, '网价已确认');
                    $ledger['web_evidence'][$id]['confirmed'] = true;
                } elseif ($answers['remaining'] === 'blank') {
                    $ledger['skip'][$id] = true;
                }
            }
        }
        if (($answers['large'] ?? '') === 'ok') {
            $ledger['reviewed_large'] = true;
        }
        if (($answers['terms'] ?? '') === 'included') {
            $ledger['freight'] = false;
        }
    }

    private function clarify(array &$ledger, array $items, array $columns, array $targets, bool $foreign): array
    {
        $questions = [];
        $ask = function (string $key, string $title, array $choices) use (&$questions): void {
            $options = [];
            foreach ($choices as $value => $label) {
                $options[] = compact('value', 'label');
            }
            $questions[] = compact('key', 'title', 'options');
        };
        if (count($columns) === 1) {
            $ledger['quantity_column'] = array_key_first($columns);
        }
        $column = $ledger['quantity_column'] ?? '';
        if (! isset($columns[$column])) {
            uasort($columns, fn (string $a, string $b): int => (int) str_contains($b, '总数量') <=> (int) str_contains($a, '总数量'));
            $choices = [];
            foreach ($columns as $c => $label) {
                $choices[$c] = "乘 $c 列 $label";
            }
            $ask('quantity', '按哪一列的数量计价？', $choices ?: ['manual' => '请检查模板数量列']);
        }
        if (! $foreign) {
            $ledger['target_columns'] = 'cny';
        }
        $mode = $ledger['target_columns'] ?? '';
        $fx = $ledger['web_evidence']['fx']['rate'] ?? null;
        if (! $mode || ($mode === 'core' && empty($ledger['fx_rate']))) {
            $all = implode(' / ', array_keys($targets));
            $domestic = implode(' / ', array_keys(array_filter($targets, fn (string $k): bool => ! str_starts_with($k, 'usd'))));
            $choices = [];
            if (! empty($ledger['fx_rate'])) {
                $choices['core'] = "填 $all 和合计，汇率 ".$ledger['fx_rate'];
            } elseif ($fx) {
                $choices['core_fx'] = "确认汇率 {$fx}，填 $all 和合计";
            }
            if ($domestic) {
                $choices['cny'] = "只填人民币相关列 $domestic";
            }
            $ask('columns', '填写哪些列？未提供的海运、税费留空', $choices ?: ['manual' => '请在输入框补充结算汇率']);
        }
        $pending = $large = $missing = [];
        foreach ($items as $id => $item) {
            $rule = $ledger['active_rules'][$id] ?? null;
            if (! $rule && ! isset($ledger['skip'][$id])) {
                $pending[] = $item;
            }
            $boundColumn = $item['fixed_column'] ?? $column;
            if ($rule && ($item['large'] || ($ledger['quantities'][$id] ?? 0) >= 1000)) {
                $large[] = $item['name'].' '.($ledger['quantities'][$id] ?? $item['quantities'][$boundColumn] ?? max($item['quantities'] ?: [0])).$item['unit'].' × ¥'.$rule['value'];
            }
            if ($rule && $boundColumn && ! isset($item['quantities'][$boundColumn])) {
                $missing[] = $item['name'];
            }
        }
        if ($missing) {
            unset($ledger['quantity_column']);
        }
        if ($large && empty($ledger['reviewed_large'])) {
            $ask('large', '大额项请复核 · '.implode('、', $large), ['ok' => '按以上单价计入', 'manual' => '单独发消息改价']);
        }
        $terms = array_filter([! empty($ledger['freight']) ? '里程和运费是否已计入单价？' : '', $ledger['clarification'] ?? '',
            $missing ? implode('、', $missing).' 缺少数量，请换列或检查模板。' : '']);
        if ($terms) {
            $choices = ['manual' => '我会在输入框补充说明'];
            if (count($terms) === 1 && ! empty($ledger['freight'])) {
                $choices = ['included' => '已含运费，不另加', ...$choices];
            }
            $ask('terms', implode(' ', $terms), $choices);
        }
        $ledger['pending'] = $pending;
        if ($pending || ! $ledger['active_rules']) {
            $names = implode('、', array_column($pending, 'name'));
            $choices = [];
            $priced = array_filter($pending, fn (array $i): bool => ! empty($ledger['web_evidence'][$i['id']]['candidates'][0]['suggested_price']));
            if ($priced) {
                $choices['web'] = '采用已列明的同单位参考价，其他待补充';
            }
            if ($ledger['active_rules']) {
                $choices['blank'] = '以上未报价行全部留空';
            }
            $choices['manual'] = '我会单独发消息补充';
            $ask('remaining', '请单独确认未报价或异类项 · '.$names, $choices);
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
