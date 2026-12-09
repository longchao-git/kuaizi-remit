<?php

namespace App\Service\Remittance\Yaband;

use App\Common\PaginationPayload;
use App\Common\Result;
use App\Model\Remittance\YabandMaterialRequest;
use App\Repository\Remittance\RemittanceOrderRepository;
use App\Repository\Remittance\YabandMaterialRequestRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Repository\System\UserRepository;
use App\Service\Notification\MemberNotificationService;
use App\Service\Remittance\RemittanceChannels;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

#[Singleton]
final class MemberMaterialService
{
    private const APP_ATTACHMENT_LIMIT = 2_097_152;

    public function __construct(
        private YabandMaterialRequestRepository $tasks,
        private RemittanceOrderRepository $orders,
        private YabandRemitMemberRepository $members,
        private RemittanceChannels $channels,
        private UserRepository $users,
        private DatabaseManager $database,
        private MemberMaterialReminder $reminder,
        private MemberNotificationService $notices,
    ) {}

    public function page(int $page, ?int $member, array $filters = []): Result
    {
        $rows = $this->tasks->page($page, $member, $filters);
        $items = array_map(fn (YabandMaterialRequest $task) => $this->present($task, $member === null), $rows->items());

        return Result::success(PaginationPayload::from($items, $rows->total(), $page, $rows->perPage())->toArray());
    }

    /** 仅由具备补件管理权限的控制器调用。 */
    public function staffShow(string $reference): Result
    {
        $task = $this->tasks->findForStaff($reference);

        return $task === null ? Result::fail('补件任务不存在', 404) : Result::success($this->present($task, true));
    }

    /** 只返回当前会员的任务，不向会员暴露上游qno或其他会员资料。 */
    public function show(int $member, string $reference, ?string $simulationScope = null): Result
    {
        $task = $this->tasks->find($reference, $member, $simulationScope);

        return $task === null ? Result::fail('补件任务不存在', 404) : Result::success($this->present($task));
    }

    /** 运营按已确认的雅本问题编号登记任务，会员端不能指定 qno。 */
    public function register(array $input): Result
    {
        $member = (int) $input['member_id'];
        $lock = Cache::lock('yaband-remit:kyc:'.$member, 75);
        if (! $lock->get()) {
            return Result::fail('会员身份或补件正在处理，请稍后重试', 409);
        }
        try {
            $result = $this->database->transaction(function () use ($input, $member): Result {
                $user = $this->users->lockMember($member);
                if ($user === null || $user->member_closed_at !== null) {
                    return Result::fail('找不到可接收补件的会员', 404);
                }

                return $this->record($input);
            });
            if ($result->isSuccess()) {
                $this->notices->refreshInbox($member);
            }

            return $result;
        } catch (YabandException) {
            return Result::fail('补件任务与提醒尚未保存成功，请重试', 503);
        } finally {
            $lock->release();
        }
    }

    /** 会员锁内保存任务及提醒，相同问题编号不能覆盖其他任务。 */
    private function record(array $input): Result
    {
        $member = (int) $input['member_id'];
        $order = isset($input['order_reference']) ? strtolower($input['order_reference']) : null;
        $link = $this->members->findFor($member);
        $linkedOrder = $order === null ? null : $this->orders->find($order, $member);
        if ($link?->uid === null || ($order !== null && $linkedOrder === null)) {
            return Result::fail('找不到已关联雅本的会员或本人订单', 404);
        }
        $scope = $this->channels->storedScope($link->channel_scope);
        if ($scope === RemittanceChannels::TEST_SMS) {
            return Result::fail('模拟补件由测试订单发起', 409);
        }
        if ($linkedOrder !== null && $this->channels->storedScope($linkedOrder->channel_scope) !== $scope) {
            return Result::fail('补件订单与会员身份所属渠道不一致', 409);
        }

        $deadline = Carbon::createFromTimestampUTC($input['deadline_at']);
        if ($deadline->lte(now()) || $deadline->timestamp > 2147483647) {
            return Result::fail('补件截止时间必须晚于当前时间', 422);
        }
        $task = $this->tasks->register($input['question_id'], [
            'member_id' => $member, 'order_reference' => $order, 'instruction' => $input['instruction'], 'deadline_at' => $deadline,
            'channel_scope' => $scope,
        ]);
        if ($task->member_id !== $member || $task->order_reference !== $order
            || $task->instruction !== $input['instruction'] || $task->deadline_at->timestamp !== $deadline->timestamp
            || $this->channels->storedScope($task->channel_scope) !== $scope) {
            return Result::fail('雅本问题编号已用于其他补件任务', 409);
        }

        $this->reminder->send($task, $scope === RemittanceChannels::LOCAL ? 'local' : (string) config('yaband_remit.mid'));

        return Result::success($this->present($task, true));
    }

    /** 附件直传雅本，业务数据库仅保留请求编号、摘要和结果。 */
    public function submit(int $member, string $reference, string $reply, ?UploadedFile $file, ?string $simulationScope = null): Result
    {
        $reference = strtolower($reference);
        $lock = Cache::lock('yaband-remit:materials:'.$reference, 45);
        if (! $lock->get()) {
            return Result::fail('补件正在处理，请稍后查询', 409);
        }

        try {
            $task = $this->tasks->find($reference, $member, $simulationScope);
            if ($task === null) {
                return Result::fail('补件任务不存在', 404);
            }
            $limit = $this->attachmentLimit($task);
            $size = $file?->getSize();
            $media = match ($file?->getMimeType()) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'application/pdf' => 'pdf',
                default => null,
            };
            if ($file !== null && ($media === null || ! is_int($size) || $size < 1 || $size > $limit)) {
                $label = $limit === self::APP_ATTACHMENT_LIMIT ? '2 MB' : number_format($limit).' 字节';

                return Result::fail('请选择不超过 '.$label.'的 PDF、JPG 或 PNG 文件', 422);
            }
            $encoded = $file === null ? '' : base64_encode($file->get());
            $hash = hash_hmac('sha256', json_encode([$reply, $media, $encoded], JSON_THROW_ON_ERROR), (string) config('app.key'));
            if ($task->status === '6002' && hash_equals($task->submission_hash ?? '', $hash)) {
                return Result::success($this->present($task));
            }
            if ($task->status !== '6001' || $task->deadline_at->lte(now())) {
                return Result::fail('补件任务已关闭或过期', 409);
            }
            try {
                $channel = $this->channels->resolve($this->channels->storedScope($task->channel_scope));
            } catch (YabandException) {
                return Result::fail('雅本补件暂未开放', 503);
            }
            if ($task->submission_id === null) {
                $this->tasks->reserve($task, $hash);
            } elseif (! hash_equals($task->submission_hash, $hash)) {
                return Result::fail('上次提交结果未确认，请使用原回复和附件重试', 409);
            }

            $documents = $file === null ? [] : [
                ['doc_id' => $task->submission_id, 'media_type' => $media, 'attachment' => $encoded],
            ];
            try {
                $response = $channel->submitMaterials($task->submission_id, $task->question_id, $reply, $documents);
            } catch (YabandException $error) {
                $status = match ($error->upstreamCode) {
                    -1032 => '6003',
                    -1033 => '6002',
                    default => throw $error,
                };
                $this->tasks->saveStatus($task, $status, submissionConfirmed: false);

                return Result::fail($status === '6003' ? '雅本补件任务已过期' : '雅本补件任务已完成，请刷新查看', 409);
            }
            $status = $response['qno_status_code'] ?? null;
            if (($response['qno'] ?? null) !== $task->question_id || ! in_array($status, ['6002', '6003'], true)) {
                return Result::fail('补件结果待确认，请使用原资料重试', 502);
            }
            $this->tasks->saveStatus($task, $status, submissionConfirmed: $status === '6002');

            return $status === '6002' ? Result::success($this->present($task)) : Result::fail('雅本补件任务已过期', 409);
        } catch (YabandException $error) {
            return Result::fail(YabandFailureMessage::forException($error, '雅本补件结果未确认，请使用原资料重试'), 503);
        } catch (LockTimeoutException) {
            return Result::fail('雅本补件结果未确认，请使用原资料重试', 503);
        } finally {
            $lock->release();
        }
    }

    private function present(YabandMaterialRequest $task, bool $staff = false): array
    {
        $status = $task->status === '6001' && $task->deadline_at->lte(now()) ? '6003' : $task->status;
        $item = [
            'reference' => $task->reference,
            'order_reference' => $task->order_reference,
            'instruction' => $task->instruction,
            'deadline_at' => $task->deadline_at->toISOString(),
            'status' => $status,
            'can_submit' => $status === '6001',
            'max_attachment_bytes' => $this->attachmentLimit($task),
            'server_now' => now()->toISOString(),
        ];

        return $staff ? [...$item, 'question_id' => $task->question_id, 'member_id' => (string) $task->member_id] : $item;
    }

    private function attachmentLimit(YabandMaterialRequest $task): int
    {
        if (in_array($this->channels->storedScope($task->channel_scope), [RemittanceChannels::LOCAL, RemittanceChannels::TEST_SMS], true)) {
            return self::APP_ATTACHMENT_LIMIT;
        }

        // Each complete group of four Base64 bytes permits at most three original bytes.
        $encodedLimit = filter_var(config('yaband_remit.material_attachment_max_base64_bytes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 4]]);

        return min(self::APP_ATTACHMENT_LIMIT, 3 * intdiv($encodedLimit === false ? 100000 : $encodedLimit, 4));
    }
}
