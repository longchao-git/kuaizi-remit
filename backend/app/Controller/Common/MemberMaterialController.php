<?php

namespace App\Controller\Common;

use App\Common\ResponseResult;
use App\Common\Result;
use App\Controller\AbstractController;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\Yaband\MemberMaterialService;
use App\Service\System\TestSmsLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberMaterialController extends AbstractController
{
    public function __construct(private MemberMaterialService $materials, private TestSmsLogin $testLogin) {}

    public function memberIndex(Request $request): JsonResponse
    {
        return $this->index($request, (int) $request->user()->getKey());
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'member_id' => ['sometimes', 'integer', 'min:1'],
            'question_id' => ['sometimes', 'string', 'max:200'],
            'status' => ['sometimes', 'in:6001,6002,6003'],
        ]);

        return $this->respond($this->materials->page((int) ($filters['page'] ?? 1), null, $filters));
    }

    public function adminShow(string $reference): JsonResponse
    {
        return $this->respond($this->materials->staffShow(strtolower($reference)));
    }

    /** 按当前会员读取消息关联任务，避免目标不在第一页时无法打开。 */
    public function show(Request $request, string $reference): JsonResponse
    {
        return $this->respond($this->materials->show((int) $request->user()->getKey(), strtolower($reference), $this->simulationScope($request)));
    }

    public function register(Request $request): JsonResponse
    {
        $input = $request->validate([
            'member_id' => ['required', 'integer', 'min:1'],
            'order_reference' => ['nullable', 'uuid'],
            'question_id' => ['required', 'string', 'max:200'],
            'instruction' => ['required', 'string', 'max:500'],
            'deadline_at' => ['required', 'integer:strict', 'between:1,2147483647'],
        ]);

        return $this->respond($this->materials->register($input));
    }

    public function submit(Request $request, string $reference): JsonResponse
    {
        $input = $request->validate(['reply' => ['required', 'string', 'max:6000'], 'document' => ['nullable', 'file', 'max:2048']]);

        $scope = $this->simulationScope($request);
        if ($scope !== null && ! $this->testLogin->allowsSimulation($request->user())) {
            return $this->fail(403, '测试账号的模拟补件尚未开放');
        }

        return $this->respond($this->materials->submit((int) $request->user()->getKey(), $reference, $input['reply'], $request->file('document'), $scope));
    }

    private function index(Request $request, ?int $member): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'between:1,1000000']]);

        return $this->respond($this->materials->page((int) ($input['page'] ?? 1), $member, ['simulation_scope' => $this->simulationScope($request)]));
    }

    /** 专用测试账号只读取自己的模拟补件。 */
    private function simulationScope(Request $request): ?string
    {
        return $this->testLogin->isDedicatedMember($request->user()) ? RemittanceChannels::TEST_SMS : null;
    }

    private function respond(Result $result): JsonResponse
    {
        return $result->isSuccess() ? $this->success($result->getData()) : ResponseResult::json($result, $result->getCode());
    }
}
