<?php

namespace App\Service\Remittance;

use App\Common\PaginationPayload;
use App\Common\Result;
use App\Model\Remittance\RemittanceOrder;
use App\Model\Remittance\RemittanceOrderHistoryEntry;
use App\Model\System\User;
use App\Repository\Remittance\ReconciliationRepository;
use App\Repository\Remittance\RemittanceCouponRepository;
use App\Repository\Remittance\RemittanceOrderHistoryRepository;
use App\Repository\Remittance\RemittanceOrderRepository;
use App\Repository\Remittance\YabandMaterialRequestRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Service\Notification\MemberNotificationService;
use App\Service\Remittance\Yaband\MemberMaterialReminder;
use App\Service\Remittance\Yaband\YabandBankCheckout;
use App\Service\Remittance\Yaband\YabandException;
use App\Service\Remittance\Yaband\YabandFailureMessage;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

#[Singleton]
final class RemittanceOrderService
{
    /** 复用本地订单、供应商查询及通知，资金状态仅在核对后保存。 */
    public function __construct(
        private RemittanceOrderRepository $orders,
        private RemittanceChannels $channels,
        private MemberNotificationService $notices,
        private DatabaseManager $database,
        private RemittanceCouponRepository $coupons,
        private YabandRemitMemberRepository $members,
        private YabandMaterialRequestRepository $materials,
        private MemberMaterialReminder $materialReminder,
        private RemittanceOrderHistoryRepository $history,
        private ReconciliationRepository $reconciliation,
    ) {}

    /** 返回保存的订单。App 始终带当前会员编号作为归属条件。 */
    public function page(int $page, ?int $member, ?string $reference = null, bool $staff = false, array $filters = []): Result
    {
        $rows = $this->orders->page($page, $member, $reference, $filters);
        $items = array_map(fn (RemittanceOrder $order) => $this->format($order, $staff), $rows->items());
        $payload = PaginationPayload::from($items, $rows->total(), $page, $rows->perPage())->toArray();
        if ($staff) {
            $payload['summary'] = $this->orders->staffTotals($member, $reference, $filters);
        }

        return Result::success($payload);
    }

    /** 按西班牙本地自然月统计本人下单后已下发的本金，渠道额度尚无可展示数据。 */
    public function memberSummary(int $member, ?string $simulationScope = null): array
    {
        if ($simulationScope === null && $this->channels->usesInteractiveSimulation(RemittanceChannels::LOCAL)) {
            $simulationScope = RemittanceChannels::LOCAL;
        }
        $month = CarbonImmutable::now('Europe/Madrid')->startOfMonth();
        $sent = $this->orders->memberSentPrincipal($member, $month->utc(), $month->addMonth()->utc(), $simulationScope);
        if ($simulationScope !== null && RemittanceChannels::isSimulated($simulationScope)) {
            return ['monthly_sent_principal_minor' => $sent, 'remaining_limit_minor' => max(0, 500_000 - $sent), 'simulated' => true];
        }

        return [
            'monthly_sent_principal_minor' => $sent,
            'remaining_limit_minor' => null,
        ];
    }

    /** 读取本人订单、可用付款信息和最早到期的待提交补件。 */
    public function details(string $reference, int $member, ?string $simulationScope = null): Result
    {
        $order = $this->memberOrder($reference, $member, $simulationScope);
        if ($order === null) {
            return Result::fail('订单不存在', 404);
        }

        return Result::success([
            ...$this->format($order, paymentDetails: true),
            'material_reference' => $this->materials->pendingReferenceForOrder($order->reference, $member, $order->channel_scope),
        ]);
    }

    /** 按办单会员及同一订单的当前状态判断是否提供电子回单。 */
    public function receipt(string $reference, int $member, ?string $simulationScope = null): Result
    {
        $order = $this->memberOrder(strtolower($reference), $member, $simulationScope);
        if ($order === null) {
            return Result::fail('订单不存在', 404);
        }
        if (! RemittanceOrderReceipt::available($order)) {
            return Result::fail('当前订单状态暂不提供电子回单', 409);
        }

        return Result::success(RemittanceOrderReceipt::present($order));
    }

    /** 先校验会员归属再访问上游，刷新后重新生成会员视图，不能返回员工字段。 */
    public function refreshForMember(string $reference, int $member, ?string $simulationScope = null, ?string $step = null): Result
    {
        $reference = strtolower($reference);
        $order = $this->memberOrder($reference, $member, $simulationScope);
        if ($order === null) {
            return Result::fail('订单不存在', 404);
        }
        if ($simulationScope === RemittanceChannels::TEST_SMS || $this->channels->usesInteractiveSimulation($order->channel_scope)) {
            // 自动查询和下拉只读状态，模拟资金进度由测试用户主动选择。
            $result = $step === null ? Result::success() : $this->refreshOrder($reference, simulationMember: $member, step: $step);
        } elseif ($step !== null) {
            return Result::fail('本订单不支持模拟状态', 403);
        } else {
            $result = $this->refresh($reference);
        }

        return $result->isFail() ? $result : $this->details($reference, $member, $simulationScope);
    }

    /** 固定码模拟订单和普通订单分别按所属会员及渠道读取。 */
    private function memberOrder(string $reference, int $member, ?string $simulationScope): ?RemittanceOrder
    {
        $order = $this->orders->find($reference, $member);
        $isTestOrder = $order?->channel_scope === RemittanceChannels::TEST_SMS;

        return $isTestOrder === ($simulationScope === RemittanceChannels::TEST_SMS) ? $order : null;
    }

    /** 员工按订单查看持久化的快照，不返回用户付款链接。 */
    public function staffDetails(string $reference): Result
    {
        $order = $this->staffOrder($reference);

        return $order === null ? Result::fail('订单不存在', 404) : Result::success([
            ...$this->format($order, staff: true),
            'timeline' => $this->history->states($order->getKey())->map(static fn (RemittanceOrderHistoryEntry $entry) => [
                'id' => (string) $entry->getKey(), 'kind' => $entry->kind,
                'state_code' => $entry->state_code, 'confirmed_at' => $entry->created_at->toISOString(),
            ])->all(),
        ]);
    }

    public function staffNotes(string $reference, int $page): Result
    {
        $order = $this->staffOrder($reference);
        if ($order === null) {
            return Result::fail('订单不存在', 404);
        }
        $rows = $this->history->notes($order->getKey(), $page);
        $notes = array_map($this->formatNote(...), $rows->items());

        return Result::success(PaginationPayload::from($notes, $rows->total(), $page, $rows->perPage())->toArray());
    }

    /** 相同员工重试同一条备注时复用原记录。 */
    public function addStaffNote(string $reference, User $operator, string $requestId, string $note): Result
    {
        $order = $this->staffOrder($reference);
        if ($order === null) {
            return Result::fail('订单不存在', 404);
        }
        $entry = $this->history->storeNote($order->getKey(), $operator, strtolower($requestId), $note);
        if ($entry->operator_id !== $operator->getKey() || $entry->note !== $note) {
            return Result::fail('备注请求已使用，请刷新后重试', 409);
        }

        return Result::success($this->formatNote($entry));
    }

    private function formatNote(RemittanceOrderHistoryEntry $entry): array
    {
        return [
            'id' => (string) $entry->getKey(), 'note' => $entry->note,
            'operator_name' => $entry->operator_name, 'created_at' => $entry->created_at->toISOString(),
        ];
    }

    private function staffOrder(string $reference): ?RemittanceOrder
    {
        $order = $this->orders->find(strtolower($reference), null);

        return $order?->channel_scope === RemittanceChannels::TEST_SMS ? null : $order;
    }

    /** 先按本地绑定核对通知标识，资金状态以主动查询结果为准。 */
    public function refreshNotified(string $reference, string $trade): Result
    {
        if (! Str::isUuid($reference) || $trade === '' || strlen($trade) > 64) {
            return Result::fail('交易标识无效', 422);
        }
        $order = $this->orders->find(strtolower($reference), null);
        if ($order === null || $order->provider_trade_id !== $trade
            || $this->channels->storedScope($order->channel_scope) !== $this->channels->yabandScope()) {
            return Result::fail('交易尚未关联本地订单', 404);
        }

        return $this->refresh($order->reference);
    }

    /** 查询已有雅本交易，核对订单、交易及返回的会员归属后保存三条独立状态。 */
    public function refresh(string $reference): Result
    {
        return $this->refreshOrder($reference);
    }

    /** 补偿任务仅查询到期的未结清订单；锁内发现已更新或结清时返回 null。 */
    public function refreshIfDue(string $reference, DateTimeInterface $before): ?Result
    {
        return $this->refreshOrder($reference, $before);
    }

    /** 复用单订单锁，先记录尝试，再校验上游结果并同步资金状态。 */
    private function refreshOrder(string $reference, ?DateTimeInterface $before = null, ?int $simulationMember = null, ?string $step = null): ?Result
    {
        $reference = strtolower($reference);
        $lock = Cache::lock('remittance-order:'.$reference, 40);
        if (! $lock->get()) {
            return Result::fail('订单正在更新，请稍后重试', 409);
        }

        try {
            $order = $this->orders->find($reference, null);
            if ($order === null) {
                return Result::fail('订单不存在', 404);
            }
            if (($order->channel_scope === RemittanceChannels::TEST_SMS || $step !== null)
                && ($step === null || $order->member_id !== $simulationMember
                    || ! $this->channels->usesInteractiveSimulation($order->channel_scope))) {
                return Result::fail('订单不存在', 404);
            }
            if ($before !== null && ! $this->orders->isSyncDue($order, $before)) {
                return null;
            }
            if ($order->provider_trade_id === null || $order->provider_trade_id === '') {
                return Result::fail('订单尚未取得雅本交易编号', 409);
            }

            $this->orders->markSyncAttempt($order);
            $scope = $this->channels->storedScope($order->channel_scope);
            $channel = $this->channels->resolve($scope, $step);
            $reply = $channel->queryTransaction((string) Str::uuid(), $order->provider_trade_id, $order->white_label);
            $transaction = $reply['transaction_info'] ?? null;
            if (! is_array($transaction) || ($transaction['order_id'] ?? null) !== $order->reference
                || ($transaction['trade_id'] ?? null) !== $order->provider_trade_id) {
                return Result::fail('雅本返回的交易与订单不匹配', 502);
            }

            if (array_key_exists('uid', $transaction)) {
                $providerUid = $transaction['uid'];
                $link = $this->members->findFor((int) $order->member_id);
                if ((! is_string($providerUid) && ! is_int($providerUid)) || $link?->uid === null
                    || $this->channels->storedScope($link->channel_scope) !== $scope || (string) $providerUid !== $link->uid) {
                    return Result::fail('雅本返回的用户与订单不匹配', 502);
                }
            }
            if (! $this->matchesPaymentTerms($transaction, $order)) {
                return Result::fail('雅本返回的金额或币种与订单不匹配', 502);
            }

            $income = $transaction['income_status_code'] ?? null;
            $outgoing = $transaction['outgoing_status_code'] ?? null;
            $refund = $transaction['refund_status_code'] ?? null;
            if (! $this->supportedState($income, $outgoing, $refund)) {
                return Result::fail('无法识别雅本返回的订单状态，请查询核实', 502);
            }
            if ($this->contradictsVerifiedState($order, $income, $outgoing, $refund)) {
                return Result::fail('查询结果与已确认的资金进度冲突，需人工核对', 409);
            }
            $rates = $order->white_label && ! RemittanceChannels::isSimulated($scope) && $income === '00' && $outgoing === '05' && $refund === '00'
                ? $this->whiteLabelRates($transaction) : [];
            $this->saveState($order, $income, $outgoing, $refund, $step === 'materials', $rates);

            return Result::success($this->format($order, true));
        } catch (YabandException $error) {
            return Result::fail(YabandFailureMessage::forException($error, '暂无法查询雅本交易，请稍后重试'), 503);
        } catch (LockTimeoutException) {
            return Result::fail('暂无法查询雅本交易，请稍后重试', 503);
        } finally {
            $lock->release();
        }
    }

    /** 保留已核对成功交易中有明确定义的汇率，缺失或无效值不推算。 */
    private function whiteLabelRates(array $transaction): array
    {
        $payee = $transaction['payee'] ?? null;
        $rates = [
            'buy_exchange_rate' => $transaction['buy_exchange_rate'] ?? null,
            'payee_exchange_rate' => is_array($payee) && ($payee['currency'] ?? null) === 'CNY' ? ($payee['exchange_rate'] ?? null) : null,
        ];

        return array_filter($rates, static fn (mixed $rate): bool => is_string($rate)
            && preg_match('/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,18})?\z/', $rate)
            && trim($rate, '0.') !== '');
    }

    /** 核对实际上游返回的订单金额及币种，兼容未携带这些字段的历史响应。 */
    private function matchesPaymentTerms(array $transaction, RemittanceOrder $order): bool
    {
        $amount = sprintf('%d.%02d', intdiv($order->principal_minor, 100), $order->principal_minor % 100);
        if (array_key_exists('amount', $transaction)
            && (! is_string($transaction['amount']) || $transaction['amount'] !== $amount)) {
            return false;
        }

        return ! array_key_exists('currency', $transaction) || $transaction['currency'] === 'EUR';
    }

    /** 三类状态按各自已文档化的枚举核对，未知值不能触发核销或成功通知。 */
    private function supportedState(mixed $income, mixed $outgoing, mixed $refund): bool
    {
        return in_array($income, ['00', '01', '02', '03', '04', '05', '06', '07', '08'], true)
            && in_array($outgoing, ['01', '02', '03', '04', '05', '06', '07'], true)
            && in_array($refund, ['00', '01', '02', '03', '04', '05', '06', '07'], true);
    }

    /** 避免旧查询结果回退已确认事实；允许独立的退款进度继续推进。 */
    private function contradictsVerifiedState(RemittanceOrder $order, string $income, string $outgoing, string $refund): bool
    {
        return ($order->refund_code === '04' && $refund !== '04')
            || ($order->income_code === '00' && $income !== '00' && $refund === '00')
            || ($order->outgoing_code === '05' && $outgoing !== '05' && $refund === '00');
    }

    /** 同一事务同步订单及券，仅对核实后的关键状态变化发送一次消息。 */
    private function saveState(RemittanceOrder $order, string $income, string $outgoing, string $refund, bool $simulateMaterials = false, array $rates = []): void
    {
        $title = match (true) {
            $refund === '04' && $order->refund_code !== '04' => '汇款订单已退款',
            $outgoing === '05' && $order->outgoing_code !== '05' && $income === '00' && $refund === '00' => '汇款已下发',
            $income === '00' && $order->income_code !== '00' && $refund === '00' => '已确认收到汇款付款',
            default => null,
        };
        $this->database->transaction(function () use ($order, $income, $outgoing, $refund, $title, $simulateMaterials, $rates): void {
            $this->coupons->lockMember((int) $order->member_id);
            if (! RemittanceChannels::isSimulated($order->channel_scope ?? '')) {
                $this->history->recordStateChanges($order, $income, $outgoing, $refund);
            }
            $this->orders->saveProviderState($order, $income, $outgoing, $refund, $rates);
            $this->coupons->syncOrder($order->reference, $income, $refund);
            if ($simulateMaterials) {
                $task = $this->materials->register('simulation-'.$order->reference, [
                    'member_id' => (int) $order->member_id, 'order_reference' => $order->reference,
                    'channel_scope' => $order->channel_scope, 'deadline_at' => now()->addDay(),
                    'instruction' => '模拟补件。请使用演示说明或测试文件。',
                ]);
                if ($task->wasRecentlyCreated) {
                    $this->materialReminder->send($task, $order->channel_scope);
                }
            }
            if ($title !== null) {
                $simulated = RemittanceChannels::isSimulated($order->channel_scope ?? '');
                $notice = $this->notices->send((int) $order->member_id, null, [
                    'request_id' => (string) Str::uuid(),
                    'title' => $simulated ? '模拟 · '.$title : $title,
                    'body' => ($simulated ? '测试订单没有资金变动。' : '请在汇款订单查看详情。').'订单编号 '.$order->reference,
                    'order_reference' => $order->reference,
                ], broadcast: false);
                if ($notice->isFail()) {
                    throw new YabandException('订单状态通知未能保存。');
                }
            }
        });
        if ($title !== null || $simulateMaterials) {
            $this->notices->refreshInbox((int) $order->member_id);
        }
    }

    /** 按会员及员工视图返回业务字段，付款链接仅供本人在有效期内使用。 */
    private function format(RemittanceOrder $order, bool $staff = false, bool $paymentDetails = false): array
    {
        $simulated = RemittanceChannels::isSimulated($order->channel_scope ?? '');
        $result = [
            'reference' => $order->reference,
            ...($simulated ? ['simulated' => true] : []),
            'can_refresh' => is_string($order->provider_trade_id) && $order->provider_trade_id !== '',
            'declaration' => $order->declaration,
            'principal_minor' => (int) $order->principal_minor,
            'income_code' => $order->income_code,
            'outgoing_code' => $order->outgoing_code,
            'refund_code' => $order->refund_code,
            'status_label' => $this->statusLabel($order),
            'provider_checked_at' => $order->provider_checked_at?->toISOString(),
            'created_at' => $order->created_at->toISOString(),
            'payment_method' => $order->quote_snapshot['payment_method'] ?? null,
            'payout_method' => $order->quote_snapshot['payout_method'] ?? null,
        ];
        $interactiveSimulation = $this->channels->usesInteractiveSimulation($order->channel_scope);
        if ($paymentDetails && ! $staff) {
            $result['can_view_receipt'] = RemittanceOrderReceipt::available($order);
        }
        if ($paymentDetails && ($order->channel_scope === RemittanceChannels::TEST_SMS || $interactiveSimulation)) {
            $result['can_simulate'] = $interactiveSimulation;
        }
        if ($simulated && $paymentDetails && ! $staff && $order->simulation_recipient !== null) {
            $result['simulation_recipient_label'] = $order->simulation_recipient['label'];
        }
        if ($staff || $paymentDetails) {
            $rates = $order->provider_rates ?? [];
            if (! $staff) {
                unset($rates['buy_exchange_rate']);
            }
            if ($rates !== []) {
                $result['provider_rates'] = $rates;
            }
        }
        if ($order->quote_snapshot !== null) {
            $result['quote'] = array_intersect_key($order->quote_snapshot, array_flip([
                'payout_minor', 'rate_ten_thousandths', 'base_fee_minor', 'discount_minor',
                'channel_fee_minor', 'total_payable_minor', 'eta',
            ]));
            if ($paymentDetails) {
                // 白标支付超时从建单起算。SEPA 使用报价保存的单笔时限。
                $paymentExpiresAt = $order->usesBankRecipientAtCheckout()
                    ? $order->created_at->timestamp + ($order->quote_snapshot['sepa_payment_timeout_minutes'] ?? YabandBankCheckout::PAYMENT_TIMEOUT_MINUTES) * 60
                    : ($order->quote_snapshot['expires_at'] ?? 0);
                $payable = ! $simulated && in_array($order->income_code, ['02', '03'], true)
                    && $order->refund_code === '00' && $paymentExpiresAt > now()->timestamp;
                $result['payment_url'] = $payable ? $order->payment_url : null;
                if ($payable && ! $staff && $order->provider_trade_id !== null && $result['payment_method'] === 'sepa'
                    && $order->getRawOriginal('sepa_transfer') !== null) {
                    $result['sepa_transfer'] = $order->sepa_transfer;
                }
            }
        }

        if ($paymentDetails && ! $staff && ! $simulated && $order->refund_code === '04'
            && $order->provider_checked_at !== null && $order->provider_trade_id !== null) {
            $details = $this->reconciliation->refundDetails($order->reference, $order->provider_trade_id);
            if ($details !== null) {
                $result['refund_details'] = $details;
            }
        }

        return $staff ? [
            ...$result,
            'member_id' => (string) $order->member_id,
            'trade_id' => $order->provider_trade_id,
        ] : $result;
    }

    /** 状态含义分别呈现，退款取消和未识别状态不显示为资金完成。 */
    public function statusLabel(RemittanceOrder $order): string
    {
        if ($order->checkoutAwaitingConfirmation()) {
            return '建单结果待核对';
        }
        if (! $this->supportedState($order->income_code, $order->outgoing_code, $order->refund_code)) {
            return '等待核对状态';
        }

        return match (true) {
            $order->refund_code === '04' => '已退款',
            in_array($order->refund_code, ['01', '02', '03'], true) => '退款处理中',
            in_array($order->refund_code, ['05', '06'], true) => '退款异常',
            $order->refund_code === '07' => '退款已取消',
            $order->outgoing_code === '05' && $order->income_code === '00' => '已下发',
            in_array($order->outgoing_code, ['03', '06', '07'], true) && $order->income_code === '00' => '下发异常',
            $order->income_code === '00' => '已付款，汇款处理中',
            $order->income_code === '04' => '付款审核中',
            in_array($order->income_code, ['05', '06', '07', '08'], true) => '付款未完成',
            in_array($order->income_code, ['01', '02', '03'], true) => '待确认付款',
            default => '等待核对状态',
        };
    }
}
