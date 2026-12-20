<?php

namespace Tests\Unit;

use App\Support\ReimbursementExpenseCategory;
use PHPUnit\Framework\TestCase;

class ReimbursementExpenseCategoryTest extends TestCase
{
    public function test_existing_summary_order_and_labels_and_ambiguous_fallback(): void
    {
        $classifier = new ReimbursementExpenseCategory;
        foreach ([
            '加油费' => ['成品油', '*乙醇汽油*95号', '燃油费', '车用天然气', '充电服务'],
            '高速过路费' => ['过桥费', '*交通运输服务*通行费', 'ETC通行', 'etc'],
            '住宿费' => ['*住宿服务*房费', '民宿房费', '住宿，收款方：快递公司'],
            '交通费' => ['铁路电子客票', '机票', '航空退票费', '高德打车', '地铁'],
            '停车维保费' => ['路边停车', '车辆维保', '汽车维修'],
            '餐饮招待费' => ['*住宿服务*餐费', '客户招待', '土特产'],
            '邮寄物流费' => ['*收派服务*揽收', '运输服务*货物', '快递'],
            '通信话费' => ['*电信服务*流量', '话费', '宽带费'],
            '办公打印费' => ['名片制作', '办公用品', '复印纸'],
            '其他费用' => ['住宿和快递', '*住宿*房费 *餐饮*餐费', '某加油站有限公司', '电瓶', "杂项\n来源：住宿费.pdf", ''],
        ] as $category => $examples) {
            foreach ($examples as $description) {
                $this->assertSame($category, $classifier->resolve(['description' => $description]), $description);
            }
        }
    }

    public function test_manual_category_wins_and_candidate_can_only_clarify_an_unchanged_first_line(): void
    {
        $classifier = new ReimbursementExpenseCategory;
        $row = ['recognized_expense' => ['description' => '95号', 'type' => '加油费']];
        $this->assertSame('加油费', $classifier->resolve($row + ['description' => "95号\n来源：其他.pdf"]));
        $this->assertSame('其他费用', $classifier->resolve($row + ['description' => '更正后']));
        $this->assertSame('住宿费', $classifier->resolve($row + ['description' => '房费']));
        $this->assertSame('其他费用', $classifier->resolve(['category' => '其他费用', 'description' => '汽油']));
        $this->assertSame('交通费', $classifier->resolve(['category' => '交通费', 'description' => '住宿']));
    }
}
