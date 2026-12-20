<?php

namespace App\Support;

class ReimbursementExpenseCategory
{
    /** Match the mini program's expense summary for clients that omit category. */
    private const PATTERNS = [
        '加油费' => '/成品油|汽油|柴油|燃油费|车用(?:天然气|乙醇)|加油(?!站)|充电服务|充电费|新能源充电/u',
        '高速过路费' => '/高速(?:公路)?(?:通行|费)|过路|过桥费|路桥费|通行费|通行服务|(?<![a-z0-9_])ETC(?![a-z0-9_])/iu',
        '住宿费' => '/住宿|房费|客房费/u',
        '交通费' => '/差旅交通费?$|交通费|^(?:航空|高德)$|客运|旅客运输|铁路(?:电子)?(?:客票|车票|票价|退票|改签|乘车)|(?:一等|二等|商务)座|高铁|动车|火车票|机票|飞机票|航空(?:电子客票|运输客票|行程单|旅客|退票|改签|票价)|航空运输电子客票|出租车|网约车|滴滴|高德打车|打车|公交|地铁/u',
        '停车维保费' => '/停车|洗车|车辆(?:维修|保养|维保)|汽车(?:修理|维修|保养)|修车|维修保养|养车费/u',
        '餐饮招待费' => '/餐饮|餐费|工作餐|用餐|宴请|招待|烟酒|茶水|礼品|土特产/u',
        '邮寄物流费' => '/邮寄|邮费|邮政|收派|物流|货物运输|货运|运输服务[*＊]货物|顺丰|快递|寄件|寄标书|快运/u',
        '通信话费' => '/通信|通讯费|话费|电信服务|流量费|宽带/u',
        '办公打印费' => '/办公打印|办公用品|文具|印刷|打字|复印|打印|装订|晒图|名片/u',
    ];

    private const OTHER = '其他费用';

    /** @param array{category?: ?string, description?: ?string, recognized_expense?: array{description: string, type: string}} $item */
    public function resolve(array $item): string
    {
        $category = $item['category'] ?? '';
        if (isset(self::PATTERNS[$category]) || $category === self::OTHER) {
            return $category;
        }

        $firstLine = trim(explode("\n", $item['description'] ?? '', 2)[0]);
        $text = trim(preg_split('/(?:[，,；;]\s*)?(?:收款单位|收款方|销售方|购买方|商户名称)[为：:]/u', $firstLine, 2)[0]);
        if ($text === '' || (str_ends_with($text, '有限公司') || str_ends_with($text, '有限责任公司')) && ! preg_match('/[*＊]/u', $text)) {
            return self::OTHER;
        }

        preg_match_all('/[*＊]([^*＊\s]+)[*＊]\s*([^\s*＊，,；;]+)/u', $text, $lines, PREG_SET_ORDER);
        $matches = [];
        foreach ($lines as [, $tag, $charge]) {
            $matches += $this->match($charge) ?: $this->match($tag);
        }
        $matches = $matches ?: $this->match($text);
        if ($matches) {
            return count($matches) === 1 ? array_key_first($matches) : self::OTHER;
        }

        $candidate = $item['recognized_expense'] ?? null;
        if (! $candidate || $firstLine !== trim($candidate['description'])) {
            return self::OTHER;
        }

        return match ($candidate['type']) {
            '加油费', '住宿费' => $candidate['type'],
            '高速费' => '高速过路费',
            '话费' => '通信话费',
            '客户招待' => '餐饮招待费',
            default => self::OTHER,
        };
    }

    /** @return array<string, string> */
    private function match(string $text): array
    {
        return array_filter(self::PATTERNS, fn (string $pattern): bool => preg_match($pattern, $text) === 1);
    }
}
