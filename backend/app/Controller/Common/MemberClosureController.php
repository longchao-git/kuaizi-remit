<?php

namespace App\Controller\Common;

use App\Common\ResponseResult;
use App\Controller\AbstractController;
use App\Service\Remittance\MemberClosureExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberClosureController extends AbstractController
{
    public function __construct(private MemberClosureExecutionService $closures) {}

    public function store(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'accepted']], [
            'confirm.required' => '请先确认账号注销',
            'confirm.accepted' => '请先确认账号注销',
        ]);
        $result = $this->closures->close((int) $request->user()->getKey());

        return ResponseResult::json($result, $result->isSuccess() ? 200 : $result->getCode());
    }
}
