<?php

namespace App\Controller\Common;

use App\Common\ResponseResult;
use App\Common\Result;
use App\Controller\AbstractController;
use App\Service\Remittance\MemberSimulatedRecipientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** 登录会员管理模拟银行卡或微信收款人。 */
final class MemberSimulatedRecipientController extends AbstractController
{
    public function index(Request $request, MemberSimulatedRecipientService $recipients): JsonResponse
    {
        return $this->respond($recipients->list($request->user()));
    }

    public function save(Request $request, MemberSimulatedRecipientService $recipients, string $reference): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:64', 'not_regex:/[\x00-\x1f\x7f]/'],
            'payout_method' => ['required', 'in:bank,wechat'],
            'relationship' => ['required', 'string', Rule::in(array_map('strval', array_keys(MemberSimulatedRecipientService::RELATIONSHIPS)))],
            'account_hint' => ['required', 'string', 'regex:/^[0-9]{4}$/D'],
            'revision' => ['nullable', 'uuid'],
        ]);

        return $this->respond($recipients->save($request->user(), strtolower($reference), $input));
    }

    private function respond(Result $result): JsonResponse
    {
        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, $result->getCode());
    }
}
