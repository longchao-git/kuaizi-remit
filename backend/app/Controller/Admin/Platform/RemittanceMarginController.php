<?php

namespace App\Controller\Admin\Platform;

use App\Common\ResponseResult;
use App\Controller\AbstractController;
use App\Service\Remittance\MemberQuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RemittanceMarginController extends AbstractController
{
    public function __invoke(Request $request, MemberQuoteService $quotes): JsonResponse
    {
        $input = $request->validate([
            'record_no' => ['required', 'uuid'],
            'fx_income_minor' => ['required', 'integer:strict', 'between:-99999999900,99999999900'],
            'use_channel_cost' => ['sometimes', 'boolean:strict'],
            'cost_minor' => ['required_unless:use_channel_cost,true', 'prohibited_if:use_channel_cost,true', 'integer:strict', 'between:0,99999999900'],
        ]);
        $result = $quotes->margin($input['record_no'], $input['fx_income_minor'], $input['cost_minor'] ?? null);

        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, $result->getCode());
    }

    /** 获取一个渠道当前保存的试算成本。 */
    public function costs(string $method, MemberQuoteService $quotes): JsonResponse
    {
        return $this->success(['settings' => $quotes->marginCosts($method)]);
    }

    /** 费率以基点保存，固定成本与单笔毛利红线以欧分保存。 */
    public function saveCosts(Request $request, string $method, MemberQuoteService $quotes): JsonResponse
    {
        $settings = $request->validate([
            'fixed_cost_minor' => ['required', 'integer:strict', 'between:0,99999999900'],
            'cost_basis_points' => ['required', 'integer:strict', 'between:0,10000'],
            'minimum_margin_minor' => ['required', 'integer:strict', 'between:-99999999900,99999999900'],
        ]);

        return $this->success(['settings' => $quotes->saveMarginCosts($method, $settings)]);
    }
}
