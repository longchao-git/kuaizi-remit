// #ifdef APP-PLUS
import { authorize, canPay, complete } from '@/uni_modules/remit-apple-pay';
// #endif

export function isApplePayDevice(): boolean {
  // #ifdef APP-PLUS
  return uni.getSystemInfoSync().platform === 'ios';
  // #endif
  // #ifndef APP-PLUS
  return false;
  // #endif
}

export function canUseApplePay(): boolean {
  // #ifdef APP-PLUS
  return isApplePayDevice() && typeof canPay === 'function' && canPay();
  // #endif
  // #ifndef APP-PLUS
  return false;
  // #endif
}

export function requestApplePayToken(totalMinor: number): Promise<string | null> {
  if (!Number.isSafeInteger(totalMinor) || totalMinor <= 0) {
    return Promise.reject(new Error('无法确认付款金额，请重新报价'));
  }
  // #ifdef APP-PLUS
  if (isApplePayDevice()) {
    const amount = `${Math.trunc(totalMinor / 100)}.${String(totalMinor % 100).padStart(2, '0')}`;
    return new Promise((resolve, reject) => {
      authorize(amount, (token, status) => {
        if (status === 'cancelled') resolve(null);
        else if (status === 'authorized' && token) resolve(token);
        else reject(new Error('无法打开 Apple Pay，请检查钱包中的可用卡片或换一种付款方式'));
      });
    });
  }
  // #endif
  return Promise.reject(new Error('请在 iPhone App 中使用 Apple Pay，或换一种付款方式'));
}

export function completeApplePay(paid: boolean): void {
  // #ifdef APP-PLUS
  complete(paid);
  // #endif
}
