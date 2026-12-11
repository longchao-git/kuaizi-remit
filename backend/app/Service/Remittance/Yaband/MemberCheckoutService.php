<?php

namespace App\Service\Remittance\Yaband;

use App\Common\Result;
use App\Model\Remittance\RemittanceCoupon;
use App\Model\Remittance\RemittanceOrder;
use App\Model\System\User;
use App\Repository\Remittance\MemberClosureRepository;
use App\Repository\Remittance\RemittanceCouponRepository;
use App\Repository\Remittance\RemittanceOrderRepository;
use App\Repository\Remittance\RemittanceQuoteRecordRepository;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Service\Remittance\Contract\RemittanceChannel;
use App\Service\Remittance\MemberPayoutAccountDraftService;
use App\Service\Remittance\RemittanceChannels;
use App\Service\Remittance\RemittanceDeclaration;
use App\Service\Remittance\RemittanceOrderService;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

#[Singleton]
final class MemberCheckoutService
{
    /** 复用报价、会员资格同步和订单持久化，支付前不依赖旧认证快照。 */
    public function __construct(
        private RemittanceQuoteRecordRepository $quotes,
        private RemittanceOrderRepository $orders,
        private YabandRemitMemberRepository $members,
        private RemittanceChannels $channels,
        private RemittanceCouponRepository $coupons,
        private MemberClosureRepository $closures,
        private DatabaseManager $database,
        private MemberKycService $kyc,
        private YabandWhiteLabelPaymentRequest $whiteLabelPayment,
        private RemittanceOrderService $orderStatus,
        private MemberPayoutAccountDraftService $payoutDrafts,
    ) {}

    /** 查询结算适配器提供的本人账户，用于下单确认时选择。 */
    public function accounts(User $member, string $payoutMethod): Result
    {
        try {
            $scope = $this->channels->memberScope($member);
            $terms = $this->channels->checkoutTerms($scope);
            if ($terms === null) {
                return Result::fail('本人收款账户核验尚未开通', 503);
            }
            $rows = $terms->accounts($member, $payoutMethod);
            $fields = RemittanceChannels::isSimulated($scope) ? ['reference', 'label', 'relationship', 'revision'] : ['reference', 'label'];
            $safe = array_map(static fn (array $row): array => array_intersect_key($row, array_flip($fields)), $rows);

            return Result::success($safe);
        } catch (YabandException) {
            return Result::fail('暂无法读取本人收款账户', 503);
        }
    }

    /** 每份已锁定报价只产生一个订单，重试沿用原商户订单号和支付请求编号。 */
    public function submit(
        User $member, string $quoteReference, string $account, string $ip, ?array $declaration = null, ?string $recipientRevision = null,
        #[\SensitiveParameter] ?array $bankRecipient = null,
        #[\SensitiveParameter] ?array $fundingCard = null,
        #[\SensitiveParameter] ?string $applePayToken = null,
    ): Result {
        $quoteReference = strtolower($quoteReference);
        $quote = $this->quotes->findByReference($quoteReference);
        if ($quote === null || (int) $quote->member_id !== (int) $member->id) {
            return Result::fail('报价不存在', 404);
        }
        $snapshot = $quote->snapshot;
        if (($snapshot['mode'] ?? null) !== 'locked' || ($snapshot['can_submit'] ?? null) !== true) {
            return Result::fail('试算报价不能用于正式下单', 409);
        }
        $sandboxBank = ($snapshot['sandbox_bank_recipient'] ?? false) === true;
        $bankCheckout = $sandboxBank || ($snapshot['bank_recipient_at_checkout'] ?? false) === true;
        $method = $snapshot['payment_method'] ?? '';
        $cardPayment = $bankCheckout && $method === 'card';
        $applePay = $bankCheckout && $method === 'applePay';
        $sepaPayment = $bankCheckout && $method === 'sepa';
        $wechatPayout = $bankCheckout && ($snapshot['payout_method'] ?? 'bank') === 'wechat';
        // 常用收款人只保存银联卡；微信到账每次填写收款人与微信绑定手机号。
        $rememberNewBankRecipient = $bankCheckout && ! $wechatPayout && isset($bankRecipient['relationship']);
        try {
            $scope = $this->channels->storedScope($quote->channel_scope);
            if ($scope !== $this->channels->memberScope($member)) {
                return Result::fail('报价所属渠道已切换，请重新报价', 409);
            }
            $simulated = RemittanceChannels::isSimulated($scope);
            if (! $simulated && $recipientRevision !== null) {
                return Result::fail('模拟收款人不能用于正式下单', 422);
            }
            if ($bankCheckout && ! YabandBankCheckout::supports($scope, $method, $sandboxBank)) {
                return Result::fail('该付款方式暂不可用，请返回重新报价', 409);
            }
            if ($bankCheckout !== ($bankRecipient !== null)) {
                return Result::fail('请选择与报价一致的收款方式', 422);
            }
            if ($wechatPayout && $bankRecipient !== null) {
                if (isset($bankRecipient['reference'])) {
                    return Result::fail('微信到账请填写收款人姓名和微信绑定手机号', 422);
                }
                // 雅本要求微信到账的 payee.account 填收款人微信绑定的 +86 手机号。
                if (($bankRecipient['account'] ?? null) !== ($bankRecipient['phone'] ?? null)) {
                    return Result::fail('微信到账账号须为收款人微信绑定手机号', 422);
                }
            } elseif ($bankCheckout && ! isset($bankRecipient['reference'])
                && preg_match('/\A[0-9]{12,25}\z/', (string) ($bankRecipient['account'] ?? '')) !== 1) {
                return Result::fail('请填写正确的银联卡号', 422);
            }
            if (isset($bankRecipient['reference'])) {
                $saved = $this->payoutDrafts->bankCardForCheckout(
                    (int) $member->id, $bankRecipient['reference'], $bankRecipient['revision'],
                );
                if ($saved->isFail()) {
                    return $saved;
                }
                $bankRecipient = [...$saved->getData(), 'platform' => $bankRecipient['platform']];
            }
            if ($cardPayment !== ($fundingCard !== null) || $applePay !== ($applePayToken !== null)) {
                return Result::fail('请提供与报价一致的付款资料', 422);
            }
            if ($applePayToken !== null) {
                $applePayToken = YabandApplePayToken::forProvider($applePayToken);
                if ($applePayToken === null) {
                    return Result::fail('Apple Pay 授权资料无效或超出通道长度限制，请重新授权或更换付款方式', 422);
                }
            }
            $terms = $bankCheckout ? null : $this->channels->checkoutTerms($scope);
            if (! $bankCheckout && $terms === null) {
                return Result::fail('正式汇款通道尚未开通', 503);
            }
            $channel = $this->channels->resolve($scope);
        } catch (YabandException) {
            return Result::fail('正式汇款通道尚未开通', 503);
        }

        $lock = Cache::lock('remittance-checkout:'.$quoteReference, 75);
        if (! $lock->get()) {
            return Result::fail('订单正在提交，请稍后查询', 409);
        }
        try {
            $order = $this->orders->getForQuote((int) $member->id, $quoteReference);
            if ($order !== null && $this->channels->storedScope($order->channel_scope) !== $scope) {
                return Result::fail('现有订单属于原渠道，请查询原订单', 409);
            }
            if ($bankCheckout && $order !== null && $order->provider_trade_id === null) {
                if (in_array($order->income_code, ['05', '06'], true)) {
                    return Result::fail('该笔订单未提交成功，请重新报价', 409);
                }
            }
            if ($bankCheckout && $order?->checkoutAwaitingConfirmation()) {
                return Result::fail('该笔建单结果仍待核对，请在订单中查看', 409, ['reference' => $order->reference]);
            }
            $declaration = RemittanceDeclaration::validate($declaration ?? $order?->declaration ?? $quote->declaration ?? []);
            if ($order?->declaration !== null && $order->declaration !== $declaration) {
                return Result::fail('用途声明与原订单不一致，请先查询原订单', 409);
            }
            $previousRecipient = $simulated ? $order?->simulation_recipient : null;
            if ($previousRecipient !== null) {
                if ($previousRecipient['reference'] !== $account || $previousRecipient['revision'] !== $recipientRevision) {
                    return Result::fail('收款人与原订单不一致，请先查询原订单', 409);
                }
                if ($order->provider_trade_id !== null) {
                    return $this->success($order);
                }
            }
            if ($this->quoteExpired($snapshot)) {
                return $order?->provider_trade_id !== null
                    ? Result::success(['reference' => $order->reference, 'payment_url' => null])
                    : Result::fail('锁汇已过期，请重新报价', 409);
            }
            $link = $this->members->findFor((int) $member->id);
            if ($link?->uid === null || $this->channels->storedScope($link->channel_scope) !== $scope) {
                return Result::fail('请先完成身份认证并开通汇款', 409);
            }
            // 新支付及结果未知的重试须查询当前资格；已有交易的幂等读取不重新创建支付。
            $sepaTransfer = null;
            if ($order?->provider_trade_id === null) {
                $status = $this->kyc->status($member, includeSepaAccount: $sepaPayment);
                if ($status->isFail()) {
                    return $status;
                }
                $sepaAccount = $status->getData()['sepa_account'] ?? null;
                if ($sepaAccount !== null) {
                    $sepaTransfer = [...$sepaAccount, 'amount_minor' => $snapshot['total_payable_minor']];
                }
                $link = $this->members->findFor((int) $member->id);
            }
            if ($link?->uid === null || ! ($link->statuses['kyc_passed'] ?? false) || ! ($link->statuses['remittance_enabled'] ?? false)) {
                return Result::fail('请先完成身份认证并开通汇款', 409);
            }
            if ($sepaPayment && $order?->provider_trade_id === null && $sepaTransfer === null) {
                return Result::fail('暂未取得可用的 SEPA 转账账号，请稍后重试或更换付款方式', 409);
            }
            if ($this->quoteExpired($snapshot)) {
                return Result::fail('锁汇已过期，请重新报价', 409);
            }
            $prepared = $bankCheckout
                ? app(YabandBankCheckout::class)->prepare(
                    $snapshot, $bankRecipient, $declaration, $ip, $quoteReference, $fundingCard, $applePayToken,
                )
                : $terms->prepare($member, [
                    ...$snapshot, 'declaration' => $declaration,
                    ...($simulated ? ['simulation_recipient_revision' => $recipientRevision] : []),
                ], $account, $ip);
            if ($this->quoteExpired($snapshot)) {
                return Result::fail('锁汇已过期，请重新报价', 409);
            }
            if (! is_bool($prepared['white_label'] ?? null) || ! is_array($prepared['fields'] ?? null)) {
                throw new YabandException('雅本结算适配器未返回有效的支付参数。');
            }
            $fields = [...$prepared['fields'], 'uid' => $link->uid, 'currency' => 'EUR'];
            unset($fields['order_id'], $fields['request_id'], $fields['type'], $fields['pay_method']);
            $fields['amount'] = $this->decimal($snapshot['principal_minor']);
            // 协议错误必须在订单及优惠券预留之前拒绝，不能让错误参数占用结算资源。
            $fields = ! $simulated && $prepared['white_label']
                ? $this->whiteLabelPayment->prepareQuotedFields($fields, $snapshot)
                : $channel->preparePayment($fields, $prepared['white_label']);
            $payee = is_string($fields['payee'] ?? null) ? json_decode($fields['payee'], true, 16, JSON_THROW_ON_ERROR) : ($fields['payee'] ?? []);
            $allowedRelationships = $bankCheckout ? YabandBankCheckout::RECIPIENT_RELATIONSHIPS : ['01'];
            if (! $simulated && ! in_array($payee['relationship'] ?? null, $allowedRelationships, true)) {
                throw new YabandException('当前汇款通道不支持该收款关系。');
            }
            if (($payee['source_of_funds'] ?? null) !== $declaration['source_of_funds']
                || ($payee['purpose_and_explanation_of_the_transfer'] ?? null) !== $declaration['purpose']
                || ($payee['explanation'] ?? '') !== $declaration['explanation']) {
                throw new YabandException('支付适配器的用途声明与用户确认内容不一致。');
            }
            // 幂等指纹只核对交易条款，不保留付款卡号、安全码或钱包 Token 的摘要。
            $termsForHash = $cardPayment || $applePay
                ? array_diff_key($fields, array_flip(['cardinfo', 'payment_token_object', 'gettoken']))
                : $fields;
            $hash = hash_hmac('sha256', json_encode([$account, $prepared['white_label'], $termsForHash], JSON_THROW_ON_ERROR), (string) config('app.key'));
            $recipient = $simulated ? ($prepared['simulation_recipient'] ?? null) : null;
            $order ??= $this->reserve((int) $member->id, $quoteReference, $snapshot, $prepared['white_label'], $hash, $declaration, $scope, $recipient);
            if ($order instanceof Result) {
                return $order;
            }
            if ((int) $order->member_id !== (int) $member->id || $this->channels->storedScope($order->channel_scope) !== $scope
                || ! hash_equals($order->payment_request_hash ?? '', $hash)) {
                return Result::fail('支付请求与原订单不一致，请先查询处理结果', 409);
            }
            if ($order->provider_trade_id !== null) {
                return $this->success($order);
            }
            if (! $order->wasRecentlyCreated && ($prepared['replay_safe'] ?? false) !== true) {
                return Result::fail('原支付请求尚未确认，请联系客户服务查询该笔订单', 409);
            }
            // 等待数据库锁也可能跨越报价有效期，最后一道检查在实际出网前执行。
            if ($this->quoteExpired($snapshot)) {
                if ($bankCheckout && $order->wasRecentlyCreated) {
                    $this->database->transaction(function () use ($order): void {
                        $this->orders->markCheckoutExpired($order);
                        $this->coupons->syncOrder($order->reference, '05', '00');
                    });
                }

                return Result::fail('锁汇已过期，请重新报价', 409);
            }

            try {
                $redirect = $fields['redirect_url'] ?? '';
                if (! $simulated && parse_url($redirect, PHP_URL_PATH) === '/payment/return'
                    && parse_url($redirect, PHP_URL_QUERY) === null && parse_url($redirect, PHP_URL_FRAGMENT) === null) {
                    $fields['redirect_url'] = $redirect.'?order='.$order->reference;
                }
                $result = $channel->submitPayment([
                    ...$fields, 'order_id' => $order->reference, 'request_id' => $order->payment_request_id,
                ], $order->white_label);
            } catch (YabandException $error) {
                if ($bankCheckout && $error->explicitRejection && $error->upstreamPath === '/api/whitelable/transaction/payment'
                    && in_array($error->upstreamCode, [-1002, -1040, -1041, -5003], true)) {
                    $this->database->transaction(function () use ($order): void {
                        $this->orders->saveProviderState($order, '06', '01', '00');
                        $this->coupons->syncOrder($order->reference, '06', '00');
                    });

                    $reason = YabandFailureMessage::forException($error, '该笔订单未获受理');

                    return Result::fail($reason.'。请返回重新报价。', 422);
                }
                if ($bankCheckout) {
                    return $this->unconfirmedBankOrder($order, 503, $error);
                }
                throw $error;
            }
            $trade = $result['trade_id'] ?? null;
            $url = $result['url'] ?? null;
            try {
                $confirmed = $this->confirmPayment($result, $order, $link->uid, $channel, $bankCheckout);
            } catch (YabandException $error) {
                return $this->unconfirmedBankOrder($order, 502, $error);
            } catch (LockTimeoutException) {
                return $this->unconfirmedBankOrder($order, 502);
            }
            if ($confirmed === null) {
                if ($bankCheckout) {
                    return $this->unconfirmedBankOrder($order, 502);
                }

                return Result::fail('雅本支付响应与本地订单不匹配，请查询处理结果', 502);
            }
            $recipientToRemember = $rememberNewBankRecipient
                && $this->acceptedBankOrder($result) && $this->acceptedBankOrder($confirmed) ? $payee : null;
            if ($sepaPayment && $this->canPay($result) && $this->canPay($confirmed)) {
                $this->saveAcceptedPayment($order, $trade, null, $sepaTransfer, $recipientToRemember);

                return $this->success($order);
            }
            if ($sepaPayment || RemittanceChannels::isSimulated($scope)
                || ! is_string($url) || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)
                || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null) {
                $url = null;
            }
            $noPayableLink = $bankCheckout && ($url === null || ! $this->canPay($result) || ! $this->canPay($confirmed));
            if ($noPayableLink || $applePay) {
                // 已核对的交易编号可用于后续查单，未确认可支付时不保存付款链接。
                $unconfirmedTransfer = $sepaTransfer === null ? null : [...$sepaTransfer, 'requires_provider_confirmation' => true];
                $this->orders->savePayment($order, $trade, $noPayableLink ? null : $url, $unconfirmedTransfer);
                if ($cardPayment || $applePay || $sepaPayment) {
                    // 通过查单更新状态，单凭建单响应不能确认付款。
                    $status = $this->orderStatus->refresh($order->reference);
                    if ($status->isSuccess()) {
                        $order->refresh();
                        if ($rememberNewBankRecipient && $this->acceptedBankOrder([
                            'income_status_code' => $order->income_code,
                            'outgoing_status_code' => $order->outgoing_code,
                            'refund_status_code' => $order->refund_code,
                        ])) {
                            $this->payoutDrafts->rememberBankCard($order, $payee);
                        }

                        return $this->success($order);
                    }
                }

                return $this->unconfirmedBankOrder($order, 502);
            }
            $this->saveAcceptedPayment($order, $trade, $url, null, $recipientToRemember);

            return $this->success($order);
        } catch (YabandException $error) {
            return Result::fail(YabandFailureMessage::forException($error, '暂无法确认支付请求，请查询订单或使用原条件重试'), 503);
        } catch (LockTimeoutException|JsonException) {
            return Result::fail('暂无法确认支付请求，请查询订单或使用原条件重试', 503);
        } finally {
            $lock->release();
        }
    }

    private function saveAcceptedPayment(
        RemittanceOrder $order, string $trade, ?string $url, ?array $sepaTransfer,
        #[\SensitiveParameter] ?array $recipient,
    ): void {
        if ($recipient === null) {
            $this->orders->savePayment($order, $trade, $url, $sepaTransfer);

            return;
        }
        $this->database->transaction(function () use ($order, $trade, $url, $sepaTransfer, $recipient): void {
            $this->payoutDrafts->rememberBankCard($order, $recipient);
            $order->refresh();
            $this->orders->savePayment($order, $trade, $url, $sepaTransfer);
        }, attempts: 3);
    }

    /** 待付款、审核中或已入账的受理结果都可复用本次收款资料。 */
    private function acceptedBankOrder(array $result): bool
    {
        return in_array($result['income_status_code'] ?? null, ['00', '01', '02', '03', '04'], true)
            && in_array($result['outgoing_status_code'] ?? null, [null, '01', '02', '04', '05'], true)
            && ($result['refund_status_code'] ?? null) === '00';
    }

    /** 同一报价的有效期在外部查询、账户准备及出网前均需重新检查。 */
    private function quoteExpired(array $snapshot): bool
    {
        return ! is_int($snapshot['expires_at'] ?? null) || $snapshot['expires_at'] <= now()->timestamp;
    }

    /** 记录本地追踪编号及数值状态，供雅本排查未确认的建单。 */
    private function unconfirmedBankOrder(RemittanceOrder $order, int $status, ?YabandException $error = null): Result
    {
        Log::warning('雅本白标银行卡建单结果待核对。', [
            'order_reference' => $order->reference,
            'payment_request_id' => $order->payment_request_id,
            'upstream_http_status' => $error?->upstreamHttpStatus,
            'upstream_code' => $error?->upstreamCode,
        ]);

        return Result::fail('建单结果待核对，请在订单中查看', $status, ['reference' => $order->reference]);
    }

    /** 白标银行卡建单返回的订单号不同时，查单核对原编号和归属后才关联交易。 */
    private function confirmPayment(array $result, RemittanceOrder $order, string $uid, RemittanceChannel $channel, bool $bankCheckout): ?array
    {
        if (! $this->paymentIdentityMatches($result, $order, $uid, $bankCheckout)) {
            return null;
        }
        if (($result['order_id'] ?? null) === $order->reference) {
            return $result;
        }
        if (! $bankCheckout) {
            return null;
        }

        $reply = $channel->queryTransaction((string) Str::uuid(), $result['trade_id'], true);
        $transaction = $reply['transaction_info'] ?? null;
        if (! is_array($transaction) || ($transaction['order_id'] ?? null) !== $order->reference
            || ($transaction['trade_id'] ?? null) !== $result['trade_id']
            || ! $this->paymentIdentityMatches($transaction, $order, $uid, true)) {
            return null;
        }

        return $transaction;
    }

    /** 白标银行卡核对商户、会员及金额，旧适配器仍兼容可选响应字段。 */
    private function paymentIdentityMatches(array $result, RemittanceOrder $order, string $uid, bool $bankCheckout): bool
    {
        $trade = $result['trade_id'] ?? null;
        if (! is_string($trade) || trim($trade) === '' || strlen($trade) > 64) {
            return false;
        }
        if ($bankCheckout) {
            $mid = $result['mid'] ?? null;
            if ((! is_string($mid) && ! is_int($mid)) || (string) $mid !== (string) config('yaband_remit.mid')
                || ! isset($result['uid'], $result['amount'], $result['currency'])) {
                return false;
            }
        }
        if (array_key_exists('uid', $result)) {
            $responseUid = $result['uid'];
            if ((! is_string($responseUid) && ! is_int($responseUid)) || (string) $responseUid !== $uid) {
                return false;
            }
        }
        if (array_key_exists('amount', $result)
            && (! is_string($result['amount']) || $result['amount'] !== $this->decimal($order->principal_minor))) {
            return false;
        }

        return ! array_key_exists('currency', $result) || $result['currency'] === 'EUR';
    }

    /** 仅可付款且没有退款的订单能打开付款页，已付款提示也会阻止跳转。 */
    private function canPay(array $result): bool
    {
        $income = $result['income_status'] ?? null;

        return in_array($result['income_status_code'] ?? null, ['02', '03'], true)
            && ($result['refund_status_code'] ?? null) === '00'
            && (! is_string($income) || strcasecmp(trim($income), 'paid') !== 0);
    }

    /** 在会员事务锁内保留订单和优惠券，禁止注销通过后新建汇款。 */
    private function reserve(int $member, string $quote, array $snapshot, bool $whiteLabel, string $hash, array $declaration, string $scope, ?array $recipient): RemittanceOrder|Result
    {
        return $this->database->transaction(function () use ($member, $quote, $snapshot, $whiteLabel, $hash, $declaration, $scope, $recipient): RemittanceOrder|Result {
            $this->coupons->lockMember($member);
            $existing = $this->orders->getForQuote($member, $quote);
            if ($existing !== null) {
                return $existing;
            }
            if ($this->closures->approved($member)) {
                return Result::fail('账号正在注销，暂不能创建新汇款订单', 409);
            }
            if ($this->coupons->firstOrderHeld($member)) {
                return Result::fail('已有使用首单券的汇款订单，请先查看该订单', 409);
            }

            $couponId = $snapshot['coupon_id'] ?? null;
            if ($couponId !== null) {
                $coupon = $this->coupons->ownedActive($couponId, $member, lock: true);
                if ($coupon === null || ($coupon->payout_method !== null && $coupon->payout_method !== $snapshot['payout_method'])) {
                    return Result::fail('优惠券已不可用，请重新报价', 409);
                }
                if ($coupon->discount_bps === RemittanceCoupon::FIRST_ORDER_BPS && $this->orders->hasPaidOrPending($member)) {
                    return Result::fail('新人首单券仅适用于首笔汇款，请重新报价', 409);
                }
            } elseif (($snapshot['discount_minor'] ?? 0) > 0) {
                return Result::fail('优惠报价缺少关联券，请重新报价', 409);
            }

            $order = $this->orders->reserve($member, $quote, $snapshot, $whiteLabel, $hash, $declaration, $scope, $recipient);
            if ($couponId !== null && ! $this->coupons->hold($couponId, $member, $order->reference)) {
                throw new RuntimeException('无法锁定订单优惠券。');
            }

            return $order;
        }, attempts: 3);
    }

    /** 从最小货币单位生成两位小数字符串，避免浮点误差。 */
    private function decimal(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }

    /** 只有当前可付款状态才返回已保存的付款链接。 */
    private function success(RemittanceOrder $order): Result
    {
        $payable = ! RemittanceChannels::isSimulated($this->channels->storedScope($order->channel_scope))
            && in_array($order->income_code, ['02', '03'], true) && $order->refund_code === '00';

        return Result::success([
            'reference' => $order->reference,
            'payment_url' => $payable ? $order->payment_url : null,
            'income_code' => $order->income_code,
        ]);
    }
}
