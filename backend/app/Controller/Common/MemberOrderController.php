<?php

namespace App\Controller\Common;

use App\Common\ResponseResult;
use App\Common\Result;
use App\Controller\AbstractController;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\RemittanceOrderReceiptPdf;
use App\Service\Remittance\RemittanceOrderService;
use App\Service\Remittance\Yaband\MemberCheckoutService;
use App\Service\Remittance\Yaband\YabandApplePayToken;
use App\Service\Remittance\Yaband\YabandBankCheckout;
use App\Service\System\TestSmsLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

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

    public function receipt(Request $request, string $reference): JsonResponse
    {
        $result = $this->orders->receipt($reference, (int) $request->user()->getKey(), $this->simulationScope($request));

        return ResponseResult::json($result, $result->isSuccess() ? 200 : $result->getCode())
            ->header('Cache-Control', 'private, no-store');
    }

    public function downloadReceipt(Request $request, string $reference, RemittanceOrderReceiptPdf $pdf): Response|JsonResponse
    {
        $result = $this->orders->receipt($reference, (int) $request->user()->getKey(), $this->simulationScope($request));
        if ($result->isFail()) {
            return ResponseResult::json($result, $result->getCode())->header('Cache-Control', 'private, no-store');
        }

        $receipt = $result->getData();

        return response($pdf->render($receipt), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="kuaizi-remit-'.$receipt['reference'].'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function checkout(Request $request, MemberCheckoutService $checkout): JsonResponse
    {
        $newBankCard = Rule::requiredIf(fn () => $request->has('bank_recipient') && ! $request->filled('bank_recipient.reference'));
        $input = $request->validate([
            'quote_reference' => ['required', 'uuid'],
            'payout_account' => ['required_without:bank_recipient', 'prohibits:bank_recipient', 'uuid'],
            'declaration' => ['sometimes', 'array'],
            'simulation_recipient_revision' => ['sometimes', 'uuid'],
            'bank_recipient' => ['sometimes', 'required', 'array:first_name,last_name,account,phone,platform,reference,revision,relationship'],
            'bank_recipient.reference' => ['sometimes', 'required', 'uuid', 'prohibits:bank_recipient.first_name,bank_recipient.last_name,bank_recipient.account,bank_recipient.phone,bank_recipient.relationship'],
            'bank_recipient.revision' => ['required_with:bank_recipient.reference', 'uuid', Rule::prohibitedIf(! $request->filled('bank_recipient.reference'))],
            'bank_recipient.first_name' => [$newBankCard, 'string', 'max:64'],
            'bank_recipient.last_name' => [$newBankCard, 'string', 'max:64'],
            // 银联卡号 12-25 位；微信到账填 11 位手机号，具体规则在下单服务按报价校验。
            'bank_recipient.account' => [$newBankCard, 'string', 'regex:/\A[0-9]{11,25}\z/'],
            'bank_recipient.phone' => [$newBankCard, 'string', 'regex:/\A1[0-9]{10}\z/'],
            'bank_recipient.relationship' => ['sometimes', 'required', 'string', Rule::in(YabandBankCheckout::RECIPIENT_RELATIONSHIPS)],
            'bank_recipient.platform' => ['required_with:bank_recipient', 'in:android,ios,web'],
            'funding_card' => ['sometimes', 'required', 'prohibits:apple_pay_token', 'array:card_holder,card_number,expiration_month,expiration_year,cvc'],
            'funding_card.card_holder' => ['required_with:funding_card', 'string', 'max:64'],
            'funding_card.card_number' => ['required_with:funding_card', 'string', 'regex:/\A[0-9]{12,19}\z/'],
            'funding_card.expiration_month' => ['required_with:funding_card', 'string', 'regex:/\A(?:0[1-9]|1[0-2])\z/'],
            'funding_card.expiration_year' => ['required_with:funding_card', 'string', 'regex:/\A[0-9]{4}\z/'],
            'funding_card.cvc' => ['required_with:funding_card', 'string', 'regex:/\A[0-9]{3}\z/'],
            'apple_pay_token' => ['sometimes', 'required', 'string', 'max:'.YabandApplePayToken::MAX_INPUT_BYTES],
        ]);
        $result = $checkout->submit(
            $request->user(), $input['quote_reference'], strtolower($input['payout_account'] ?? ''), $request->ip() ?? '',
            $input['declaration'] ?? null, $input['simulation_recipient_revision'] ?? null,
            $input['bank_recipient'] ?? null, $input['funding_card'] ?? null, $input['apple_pay_token'] ?? null,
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
