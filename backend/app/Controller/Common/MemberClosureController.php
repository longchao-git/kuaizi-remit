<?php

namespace App\Controller\Common;

use App\Common\ResponseResult;
use App\Common\Result;
use App\Controller\AbstractController;
use App\Repository\System\UserRepository;
use App\Service\Remittance\MemberClosureExecutionService;
use App\Service\System\TestSmsLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberClosureController extends AbstractController
{
    public function __construct(private MemberClosureExecutionService $closures) {}

    public function store(Request $request, TestSmsLogin $testLogin, UserRepository $users): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'accepted']], [
            'confirm.required' => '请先确认账号注销',
            'confirm.accepted' => '请先确认账号注销',
        ]);
        $member = $request->user();
        if ($testLogin->isDedicatedMember($member) || $testLogin->fullLocalSimulationEnabled()) {
            if (! $testLogin->allowsSimulation($member)) {
                return ResponseResult::json(Result::fail('测试账号暂不支持注销', 403), 403);
            }
            // 模拟注销仅撤销当前测试令牌，允许该账号再次进入测试流程。
            $users->revokeSession($member->currentAccessToken());

            return $this->success(['execution_status' => 'completed', 'simulated' => true]);
        }
        $result = $this->closures->close((int) $member->getKey());

        return ResponseResult::json($result, $result->isSuccess() ? 200 : $result->getCode());
    }
}
