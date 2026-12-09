<?php

namespace Database\Seeders;

use App\Models\RiskRule;
use Illuminate\Database\Seeder;

/**
 * Seed platform built-in risk rules (tenant_id=NULL, source=1).
 * 平台内置风险规则种子。updateOrCreate 保证可重复执行不重复插入。
 *
 * All rules are version 'v1', enabled, tenant_id=NULL so they apply to every tenant.
 * 全部规则 version=v1、启用、tenant_id=NULL，对所有租户生效。
 */
class RiskRuleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rules = [
            // 1) 金额为负
            [
                'code'        => 'INV_AMOUNT_NEGATIVE',
                'name'        => '金额为负',
                'category'    => 'amount',
                'scope'       => 1,
                'match_type'  => 4,
                'match_field' => 'amount',
                'match_value' => ['check' => 'threshold', 'op' => '<', 'value' => 0],
                'severity'    => 3,
                'action'      => 1,
                'priority'    => 10,
            ],

            // 1b) OCR 置信度偏低
            [
                'code'        => 'INV_LOW_CONFIDENCE',
                'name'        => '识别置信度偏低',
                'category'    => 'confidence',
                'scope'       => 1,
                'match_type'  => 4,
                'match_field' => 'ocr_confidence',
                'match_value' => ['check' => 'threshold', 'op' => '<', 'value' => 0.9],
                'severity'    => 2,
                'action'      => 1,
                'priority'    => 15,
            ],

            // 2) 税额与金额税率不勾稽
            [
                'code'        => 'INV_TAX_MISMATCH',
                'name'        => '税额与金额税率不勾稽',
                'category'    => 'amount',
                'scope'       => 1,
                'match_type'  => 3,
                'match_field' => null,
                'match_value' => ['check' => 'tax_mismatch', 'tolerance' => 0.01],
                'severity'    => 3,
                'action'      => 1,
                'priority'    => 20,
            ],

            // 3) 同租户发票号重复
            [
                'code'        => 'INV_DUP_INVOICE',
                'name'        => '同租户发票号重复',
                'category'    => 'duplicate',
                'scope'       => 2,
                'match_type'  => 3,
                'match_field' => 'invoice_no',
                'match_value' => ['check' => 'duplicate_invoice_no'],
                'severity'    => 3,
                'action'      => 2,
                'priority'    => 30,
            ],

            // 4) 开票日期晚于今天
            [
                'code'        => 'INV_DATE_FUTURE',
                'name'        => '开票日期晚于今天',
                'category'    => 'invoice',
                'scope'       => 1,
                'match_type'  => 3,
                'match_field' => 'invoice_date',
                'match_value' => ['check' => 'date_future'],
                'severity'    => 3,
                'action'      => 1,
                'priority'    => 40,
            ],

            // 5) 发票号格式异常
            [
                'code'        => 'INV_NO_FORMAT',
                'name'        => '发票号格式异常',
                'category'    => 'invoice',
                'scope'       => 1,
                'match_type'  => 2,
                'match_field' => 'invoice_no',
                'match_value' => ['check' => 'regex', 'pattern' => '^(\d{8}|\d{20})$'],
                'severity'    => 2,
                'action'      => 1,
                'priority'    => 50,
            ],

            // 6) 开票日期与所属期相差超 90 天
            [
                'code'        => 'INV_DATE_OUT_OF_PERIOD',
                'name'        => '开票日期与所属期相差超90天',
                'category'    => 'invoice',
                'scope'       => 1,
                'match_type'  => 3,
                'match_field' => 'invoice_date',
                'match_value' => ['check' => 'date_out_of_period', 'max_days' => 90],
                'severity'    => 2,
                'action'      => 1,
                'priority'    => 60,
            ],

            // 7) 税率不在常用档位
            [
                'code'        => 'INV_TAXRATE_INVALID',
                'name'        => '税率不在常用档位',
                'category'    => 'invoice',
                'scope'       => 1,
                'match_type'  => 4,
                'match_field' => 'tax_rate',
                // 10/11/16/17 是 2018 年 5 月前及税率过渡期的历史档位，
                // 库中存在真实历史票据，缺失这些档位会产生误报。
                'match_value' => ['check' => 'not_in', 'values' => [0, 1, 3, 5, 6, 9, 10, 11, 13, 16, 17]],
                'severity'    => 2,
                'action'      => 1,
                'priority'    => 70,
            ],

            // 8) 销售方名称含可疑词
            [
                'code'        => 'PARTY_KEYWORD_SUSPECT',
                'name'        => '销售方名称含可疑词',
                'category'    => 'related_party',
                'scope'       => 1,
                'match_type'  => 1,
                'match_field' => 'counterparty',
                'match_value' => ['check' => 'keyword', 'keywords' => ['作废', '测试', '冲红'], 'mode' => 'contains'],
                'severity'    => 1,
                'action'      => 1,
                'priority'    => 80,
            ],

        ];

        foreach ($rules as $rule) {
            RiskRule::updateOrCreate(
                ['code' => $rule['code']],
                array_merge($rule, [
                    'tenant_id'  => null,       // platform built-in
                    'source'     => 1,          // source = 1 = platform
                    'version'    => 'v1',
                    'is_enabled' => true,
                ]),
            );
        }

        // INV_FIELD_MISSING is retired as a risk rule — missing data is a to-do, not a risk.
        // Keep the row (historical risk_flags still reference its rule_id) but disable it.
        // 缺字段不再作为风险规则：保留规则行（历史 flag 仍引用 rule_id），只置为禁用。
        RiskRule::where('code', 'INV_FIELD_MISSING')->update(['is_enabled' => false]);
    }
}
