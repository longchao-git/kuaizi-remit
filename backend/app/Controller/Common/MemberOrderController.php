<?php

namespace App\Controller\Common;

use App\Common\ResponseResult;
use App\Common\Result;
use App\Controller\AbstractController;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\RemittanceOrderService;
use App\Service\Remittance\Yaband\MemberCheckoutService;
use App\Service\System\TestSmsLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberOrderController extends AbstractController
{
    public function __construct(private RemittanceOrderService $orders, private TestSmsLogin $testLogin) {}

    /** 按本人订单状态分页，省略筛选时兼容原列表。 */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'status' => ['sometimes', 'in:processing,completed,refund'],
        ]);
        $status = $input['status'] ?? null;
        $result = $this->orders->page((int) ($input['page'] ?? 1), (int) $request->user()->getKey(), filters: [
            'member_status' => $status, 'simulation_scope' => $this->simulationScope($request),
        ]);
        $payload = $result->getData();
        if ($status !== null) {
            $payload['status_filter'] = $status;
        }

        return $this->success($payload);
    }

    /** 读取个人中心汇款金额，统计范围仅包括当前会员。 */
    public function summary(Request $request): JsonResponse
    {
        return $this->success($this->orders->memberSummary((int) $request->user()->getKey(), $this->simulationScope($request)));
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $result = $this->orders->details($reference, (int) $request->user()->getKey(), $this->simulationScope($request));

        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, 404);
    }

    public function checkout(Request $request, MemberCheckoutService $checkout): JsonResponse
    {
        $input = $request->validate([
            'quote_reference' => ['required', 'uuid'], 'payout_account' => ['required', 'uuid'], 'declaration' => ['sometimes', 'array'],
            'simulation_recipient_revision' => ['sometimes', 'uuid'],
        ]);
        $result = $checkout->submit(
            $request->user(), $input['quote_reference'], strtolower($input['payout_account']), $request->ip() ?? '',
            $input['declaration'] ?? null, $input['simulation_recipient_revision'] ?? null,
        );

        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, $result->getCode());
    }

    /** 本人主动查单；路由限频，状态更新复用已有核对逻辑。 */
    public function refresh(Request $request, string $reference): JsonResponse
    {
        $input = $request->validate(['simulation_step' => ['sometimes', 'required', 'in:review,paid,delivered,materials,refunding,refunded,failed']]);
        $step = $input['simulation_step'] ?? null;
        if ($step !== null && ! $this->testLogin->allowsSimulation($request->user())) {
            return ResponseResult::json(Result::fail('模拟订单状态仅对已开通的测试账号开放', 403), 403);
        }
        $result = $this->orders->refreshForMember($reference, (int) $request->user()->getKey(), $this->simulationScope($request), $step);

        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, $result->getCode());
    }

    public function accounts(Request $request, MemberCheckoutService $checkout): JsonResponse
    {
        $input = $request->validate(['payout_method' => ['required', 'in:wechat,bank']]);
        $result = $checkout->accounts($request->user(), $input['payout_method']);

        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, $result->getCode());
    }

    /** 专用账号只读取自己的模拟订单，即使关闭模拟操作。 */
    private function simulationScope(Request $request): ?string
    {
        return $this->testLogin->isDedicatedMember($request->user()) ? RemittanceChannels::TEST_SMS : null;
    }
}
